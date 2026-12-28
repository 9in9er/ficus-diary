<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** Bounded pages. Only PhotoCleanup can unlink a registered file. */
final readonly class AccountDeletionWorker
{
    private PhotoCleanup $cleanup;
    private PhotoLifecycle $lifecycle;
    private PhotoFileInventory $inventory;

    public function __construct(private AuthRepository $db,LocalFiles $files,private PhotoCleanupPolicy $policy,PhotoBackupProtection $backup,PhotoLifecycleCursor $cursors)
    {
        $this->cleanup=new PhotoCleanup($db,$files,$policy,$backup);
        $this->lifecycle=new PhotoLifecycle($db,$files,$policy,$backup,$cursors);
        $this->inventory=new PhotoFileInventory($files,$cursors);
    }

    public function status(?string $owner): array
    {
        if($owner!==null)Validation::id($owner);
        $where=$owner===null?'':' WHERE owner_digest=?';
        return $this->db->execute("SELECT phase,last_error,COUNT(*) AS operations FROM account_deletions$where GROUP BY phase,last_error",
            $owner===null?[]:[AccountDeletion::digest($owner)])->fetchAll();
    }

    public function run(?string $owner,int $batch=100,int $seconds=30,bool $retryFiles=false): array
    {
        if($batch<1||$batch>500||$seconds<1||$seconds>300||($retryFiles&&$owner===null))throw new \InvalidArgumentException('Invalid deletion bounds');
        if($owner!==null)Validation::id($owner);
        $owner??=$this->db->execute("SELECT user_id FROM account_deletions WHERE user_id IS NOT NULL ORDER BY checked_at,requested_at LIMIT 1")->fetchColumn()?:null;
        if($owner===null)return ['phase'=>'idle'];
        AccountDeletion::requireApproval($owner);
        $lock='ficus_delete_'.substr(hash('sha256',$this->db->execute('SELECT DATABASE()')->fetchColumn().'|'.$owner),0,48);
        if(!(int)$this->db->execute('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn())return ['phase'=>'busy'];
        $timeout=(int)$this->db->execute('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        try {
            $this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
            $op=$this->db->execute('SELECT * FROM account_deletions WHERE owner_digest=?',[AccountDeletion::digest($owner)])->fetch();
            if(!$op||$op['phase']==='done')return ['phase'=>$op?'done':'idle'];
            $this->db->execute('UPDATE account_deletions SET checked_at=UTC_TIMESTAMP(6) WHERE user_id=?',[$owner]);
            if(($this->db->user($owner)['status']??null)!=='deleting')return $this->record($op,'owner_state_conflict');
            if($retryFiles){
                if($op['phase']==='purge')return $this->record($op,'retry_unavailable');
                $rows=$this->db->execute("UPDATE photo_file_jobs SET state='pending',attempts=0,next_attempt_at=UTC_TIMESTAMP(6),last_error=NULL
                    WHERE user_id=? AND state='diagnostic' LIMIT $batch",[$owner])->rowCount();
                return ['phase'=>$op['phase'],'requeued'=>$rows];
            }
            try {
                return match($op['phase']){
                    'tickets','inventory'=>$this->discover($op,$batch,$seconds),
                    'cleanup'=>$this->collect($op,$batch,$seconds),
                    'verify'=>$this->verify($op,$batch,$seconds),
                    default=>$this->lockedPage($op,$batch,microtime(true)+$seconds),
                };
            } catch (\RuntimeException|\JsonException $e) {
                $code=$e->getMessage();
                $known=['file_identity_conflict','backup_fence_busy','owner_state_conflict'];
                return $this->record($op,in_array($code,$known,true)?$code:'worker_retry');
            }
        } finally {
            $this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout='.$timeout);
            $this->db->execute('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }

    private function record(array $op,?string $error=null,?string $phase=null,?string $cursor=null): array
    {
        $this->db->execute('UPDATE account_deletions SET phase=?,position_token=?,last_error=? WHERE user_id=?',
            [$phase??$op['phase'],$phase===null?$op['position_token']:$cursor,$error,$op['user_id']]);
        return ['phase'=>$phase??$op['phase'],'error'=>$error];
    }

    private function lockedPage(array $op,int $batch,float $deadline): array
    {
        return Connection::transaction($this->db->pdo,function()use($op,$batch,$deadline){
            $owner=$op['user_id'];
            $user=$this->db->user($owner,true);
            if(($user['status']??null)!=='deleting')throw new \RuntimeException('owner_state_conflict');
            if($op['phase']==='purge')return $this->purge($op,$user,$batch);
            if($op['phase']==='detach'){
                $rows=$this->db->execute("SELECT id,photo_key,photo_thumb_key FROM plants WHERE user_id=? AND id>? ORDER BY id LIMIT $batch FOR UPDATE",[$owner,$op['position_token']??''])->fetchAll();
                $next='intents';
            } else {
                $rows=$this->db->execute("SELECT id,plant_id,reference_snapshot FROM file_cleanup_intents WHERE owner_id=? AND id>? ORDER BY id LIMIT $batch FOR UPDATE",[$owner,$op['position_token']??'0'])->fetchAll();
                $next='tickets';
            }
            $cursor=$op['position_token'];
            foreach($rows as $row){
                if(microtime(true)>=$deadline)return $this->record($op,null,$op['phase'],$cursor);
                $cursor=(string)$row['id'];
                if($op['phase']==='detach'){
                    foreach(array_unique([$row['photo_key'],$row['photo_thumb_key']]) as $key)$this->detach($owner,$row['id'],$key,true);
                    $this->db->execute('UPDATE plants SET photo_key=NULL,photo_thumb_key=NULL,external_photo_url=NULL WHERE user_id=? AND id=?',[$owner,$row['id']]);
                }else{
                    $snapshot=json_decode($row['reference_snapshot'],true,32,JSON_THROW_ON_ERROR);
                    foreach(['photoKey','photoThumbKey'] as $field)$this->detach($owner,$row['plant_id'],$snapshot[$field]??null,false);
                }
            }
            return count($rows)<$batch?$this->record($op,null,$next):$this->record($op,null,$op['phase'],$cursor);
        });
    }

    private function detach(string $owner,string $plant,mixed $key,bool $current): void
    {
        if($key===null)return;
        if(!LocalFiles::owns($owner,$plant,$key))throw new \RuntimeException('file_identity_conflict');
        $job=$this->db->execute('SELECT id,user_id,plant_id,state FROM photo_file_jobs WHERE storage_key=? FOR UPDATE',[$key])->fetch();
        if($job&&($job['user_id']!==$owner||$job['plant_id']!==$plant))throw new \RuntimeException('file_identity_conflict');
        if(!$job||($current&&$job['state']==='done')){
            PhotoCleanupPolicy::enqueue($this->db,$owner,$plant,$key,'detached');
        }elseif($current){
            // A collector can have claimed the job before taking the owner lock.
            $this->db->execute('UPDATE photo_file_jobs SET eligible_at=GREATEST(eligible_at,UTC_TIMESTAMP(6)+INTERVAL ? SECOND) WHERE id=?',[$this->policy->detached,$job['id']]);
        }
    }

    private function discover(array $op,int $batch,int $seconds): array
    {
        $kind=$op['phase']==='tickets'?'tickets':'files';
        $result=$this->lifecycle->run($kind,$op['user_id'],true,$batch,$seconds,$op['position_token'],$batch);
        if($result['unknown']||$result['unsafe'])return $this->record($op,'unaccounted_files');
        if($result['diagnostic']||$result['protected_operations'])return $this->record($op,'inventory_requires_review');
        $next=$op['phase']==='tickets'?'inventory':'cleanup';
        return $this->record($op,null,$result['complete']?$next:$op['phase'],$result['cursor']);
    }

    private function collect(array $op,int $batch,int $seconds): array
    {
        $result=$this->cleanup->run($op['user_id'],true,$batch,$seconds);
        $jobs=$this->db->execute("SELECT state,last_error,COUNT(*) AS jobs FROM photo_file_jobs WHERE user_id=? AND state<>'done' GROUP BY state,last_error",[$op['user_id']])->fetchAll();
        if(!$jobs)return $this->record($op,null,'verify');
        $error='waiting_for_file_jobs';
        foreach($jobs as $group){
            if($group['state']==='diagnostic'){$error='file_job_requires_review';break;}
            if($group['last_error']==='backup_protected')$error='waiting_for_pins';
        }
        return $this->record($op,$error)+['cleanup'=>$result,'jobs'=>$jobs];
    }

    private function verify(array $op,int $batch,int $seconds): array
    {
        $owner=$op['user_id'];
        $result=$this->inventory->scan($owner,$batch,microtime(true)+$seconds,$op['position_token']);
        if($result['unsafe']||$result['entries'])return $this->record($op,'unaccounted_files','inventory');
        if($result['cursor']!==null)return $this->record($op,null,'verify',$result['cursor']);
        return Connection::transaction($this->db->pdo,function()use($op,$owner){
            if(($this->db->user($owner,true)['status']??null)!=='deleting')throw new \RuntimeException('owner_state_conflict');
            return PhotoBackupProtection::fence($this->db,function()use($op,$owner){
                if($this->db->execute("SELECT 1 FROM photo_file_jobs WHERE user_id=? AND state<>'done' LIMIT 1",[$owner])->fetchColumn()!==false)return $this->record($op,null,'cleanup');
                $export=$this->db->execute('SELECT 1 FROM account_export_pins WHERE user_id=? AND expires_at>UTC_TIMESTAMP(6) LIMIT 1 FOR SHARE',[$owner])->fetchColumn();
                $backup=$this->db->execute("SELECT 1 FROM photo_backup_items i JOIN photo_backups b ON b.id=i.backup_id
                    WHERE i.user_id=? AND b.state IN ('ready','verified') LIMIT 1 FOR SHARE",[$owner])->fetchColumn();
                return $export||$backup?$this->record($op,'waiting_for_pins'):$this->record($op,null,'purge');
            });
        });
    }

    private function purge(array $op,array $user,int $batch): array
    {
        $owner=$user['id'];
        // Drain children explicitly to keep FK cascades bounded even for one large plant.
        $tables=array_fill_keys(['mail_outbox','auth_tokens','sessions','domain_operations','notes','care_events','care_retired_events',
            'photo_uploads','account_export_pins','photo_file_jobs','plants','user_settings','user_quotas','admin_actions'],['user_id',$owner]);
        $tables['file_cleanup_intents']=['owner_id',$owner];
        $tables['invitations']=['email_normalized',$user['email_normalized']];
        foreach($tables as $table=>[$column,$value]){
            $deleted=$this->db->execute("DELETE FROM $table WHERE $column=? LIMIT $batch",[$value])->rowCount();
            if($deleted>0)return $this->record($op)+['rows'=>$deleted];
        }
        $this->db->execute('DELETE FROM users WHERE id=?',[$owner]);
        $this->db->execute("UPDATE account_deletions SET user_id=NULL,phase='done',position_token=NULL,last_error=NULL,completed_at=UTC_TIMESTAMP(6),checked_at=NULL WHERE user_id=?",[$owner]);
        return ['phase'=>'done'];
    }
}
