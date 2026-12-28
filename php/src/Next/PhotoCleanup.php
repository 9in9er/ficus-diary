<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** Execute only registered keys. Never discover files, retire tickets or change references. */
final class PhotoCleanup
{
    private const MAX_ATTEMPTS=5;
    public function __construct(private AuthRepository $db,private LocalFiles $files,private PhotoCleanupPolicy $policy,private PhotoBackupProtection $backup) {}

    public function run(?string $owner=null,bool $apply=false,int $batch=100,int $seconds=30): array
    {
        if ($owner!==null) Validation::id($owner);
        if ($batch<1 || $batch>500 || $seconds<1 || $seconds>300 || $this->db->pdo->inTransaction()) throw new \InvalidArgumentException('Invalid cleanup bounds');
        $deadline=microtime(true)+$seconds;
        $out=array_fill_keys(['found','ready','grace','protected_references','protected_operations','protected_backup','deleted','missing','retry','diagnostic','bytes_freed'],0);
        $out['dry_run']=!$apply;
        $scope=$owner===null?'':' AND user_id=?'; $args=$owner===null?[]:[$owner];
        // Separate expiry query uses the lease index; neither query scans storage.
        $due="state='pending' AND eligible_at<=UTC_TIMESTAMP(6) AND next_attempt_at<=UTC_TIMESTAMP(6)";
        if (!$apply) $due="state='pending'";
        $rows=$this->db->execute("SELECT * FROM photo_file_jobs WHERE $due$scope ORDER BY eligible_at,id LIMIT $batch",$args)->fetchAll();
        $remaining=$batch-count($rows);
        if ($remaining>0) $rows=[...$rows,...$this->db->execute("SELECT * FROM photo_file_jobs WHERE state='leased' AND lease_until<=UTC_TIMESTAMP(6)$scope ORDER BY lease_until,id LIMIT $remaining",$args)->fetchAll()];
        $timeout=(int)$this->db->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
        try {
            foreach ($rows as $job) {
                if (microtime(true)>=$deadline) break;
                $out['found']++;
                $token=null;
                if ($apply) {
                    // Autocommit claim: never carry this job lock while waiting for owner.
                    $token=bin2hex(random_bytes(16));
                    $claimed=$this->db->execute("UPDATE photo_file_jobs SET state='leased',lease_token=?,lease_until=UTC_TIMESTAMP(6)+INTERVAL 30 SECOND,attempts=attempts+1 WHERE id=? AND ((state='pending' AND eligible_at<=UTC_TIMESTAMP(6) AND next_attempt_at<=UTC_TIMESTAMP(6)) OR (state='leased' AND lease_until<=UTC_TIMESTAMP(6)))",[$token,$job['id']])->rowCount();
                    if ($claimed!==1) continue;
                }
                try {
                    $result=Connection::transaction($this->db->pdo,fn()=>$this->process($job,$token,$apply,$deadline));
                    $out[$result['kind']]++;
                    if (isset($result['ready'])) $out['ready']++;
                    if ($apply) $out['bytes_freed']+=$result['bytes']??0;
                } catch (\Throwable $e) {
                    // Do not print exception text, SQL, keys, paths or identities.
                    if (!$apply) { $out['diagnostic']++; continue; }
                    $code=$e instanceof \PDOException?'sql_unavailable':'file_unavailable';
                    try {
                        $this->db->execute("UPDATE photo_file_jobs SET state=IF(attempts>=5,'diagnostic','pending'),last_error=?,next_attempt_at=UTC_TIMESTAMP(6)+INTERVAL LEAST(3600,30*POW(2,LEAST(attempts,7))) SECOND,lease_token=NULL,lease_until=NULL WHERE id=? AND state='leased' AND lease_token=?",[$code,$job['id'],$token]);
                        $state=$this->db->execute('SELECT state FROM photo_file_jobs WHERE id=?',[$job['id']])->fetchColumn();
                        $out[$state==='diagnostic'?'diagnostic':'retry']++;
                    } catch (\Throwable) { throw new \RuntimeException('cleanup_sql_unavailable'); }
                }
            }
        } finally { $this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout='.$timeout); }
        return $out;
    }

    private function process(array $candidate,?string $token,bool $apply,float $deadline): array
    {
        $owner=$candidate['user_id']; $plant=$candidate['plant_id'];
        if (!\Ficus\Rules::id($owner)||!\Ficus\Rules::id($plant)) {
            // Invalid identities cannot be used to acquire a filesystem namespace.
            $job=$this->db->execute('SELECT * FROM photo_file_jobs WHERE id=? FOR UPDATE',[$candidate['id']])->fetch();
            if (!$job || ($apply&&$job['lease_token']!==$token)) return ['kind'=>'retry'];
            return $this->finish($job,'diagnostic','identity_conflict',$apply);
        }
        // These are current locking reads, before any consistent snapshot is made.
        $user=$this->db->user($owner,true);
        if($apply&&($user['status']??null)==='deleting')AccountDeletion::requireApproval($owner);
        $parent=(new PlantRepository($this->db->pdo))->photoParent($owner,$plant,true);
        $candidateBase=preg_replace('/\.[a-f0-9]{24}\.part$/D','',$candidate['storage_key']);
        $tickets=$this->db->execute("SELECT * FROM photo_uploads WHERE user_id=? AND plant_id=? AND (state IN ('issued','uploaded','prepared') OR id=? OR upload_key=? OR prepared_key=? OR prepared_thumb_key=?) ORDER BY id FOR UPDATE",[$owner,$plant,$candidate['source_upload_id'],$candidateBase,$candidateBase,$candidateBase])->fetchAll();
        $job=$this->db->execute('SELECT * FROM photo_file_jobs WHERE id=? FOR UPDATE',[$candidate['id']])->fetch();
        if (!$job || ($apply && ($job['state']!=='leased' || $job['lease_token']!==$token))) return ['kind'=>'retry'];
        foreach (['user_id','plant_id','storage_key','reason','source_upload_id'] as $field) if ($job[$field]!==$candidate[$field]) return $this->finish($job,'diagnostic','job_identity_changed',$apply);
        if ($apply && (int)$job['attempts']>self::MAX_ATTEMPTS) return $this->finish($job,'diagnostic','attempts_exhausted',$apply);
        $base=preg_replace('/\.[a-f0-9]{24}\.part$/D','',$job['storage_key']);
        $held=!$parent&&$user&&$user['status']==='deleting'&&$job['reason']==='detached'
            && AccountDeletion::heldReference($this->db,$owner,$plant,$job['storage_key']);
        if (!$user || (!$parent&&!$held) || !LocalFiles::validKey($base)
            || (!LocalFiles::owns($owner,$plant,$base) && !LocalFiles::owns($owner,$plant,$base,'uploads'))
            || ($job['reason']!=='uncommitted' && !LocalFiles::owns($owner,$plant,$base))) return $this->finish($job,'diagnostic','identity_conflict',$apply);
        // Global indexed lookups also catch corrupted cross-owner references.
        $refs=$this->db->execute('SELECT user_id,id FROM plants WHERE photo_key=? UNION ALL SELECT user_id,id FROM plants WHERE photo_thumb_key=?',[$job['storage_key'],$job['storage_key']])->fetchAll();
        foreach ($refs as $ref) if ($ref['user_id']!==$owner || $ref['id']!==$plant) return $this->finish($job,'diagnostic','reference_conflict',$apply);
        if ($refs) return $this->finish($job,'protected_references','current_reference',$apply);
        $foreign=$this->db->execute('SELECT user_id,plant_id FROM photo_uploads WHERE upload_key=? UNION ALL SELECT user_id,plant_id FROM photo_uploads WHERE prepared_key=? UNION ALL SELECT user_id,plant_id FROM photo_uploads WHERE prepared_thumb_key=?',[$base,$base,$base])->fetchAll();
        foreach ($foreign as $ref) if ($ref['user_id']!==$owner || $ref['plant_id']!==$plant) return $this->finish($job,'diagnostic','ticket_identity_conflict',$apply);
        $safe=$job['created_at']; $proven=$job['reason']!=='uncommitted';
        foreach ($tickets as $ticket) {
            $keys=[$ticket['upload_key'],$ticket['prepared_key'],$ticket['prepared_thumb_key'],...array_values(PhotoTickets::preparedKeys($owner,$plant,$ticket['id']))];
            if (!in_array($base,$keys,true)) continue;
            // Expiry alone is not collection authorization (6B.2 owns retirement).
            if (!in_array($ticket['state'],['committed','failed'],true)) return $this->finish($job,'protected_operations','active_operation',$apply);
            if ($job['reason']==='uncommitted') {
                if ($ticket['cleanup_safe_at']===null) return $this->finish($job,'diagnostic','unknown_safe_time',$apply);
                $safe=max($safe,$ticket['cleanup_safe_at']); $proven=true;
            }
        }
        if (!$proven) return $this->finish($job,'diagnostic','unproven_operation',$apply);
        $retention=$this->policy->seconds($job['reason']);
        $grace=$this->db->execute('SELECT UTC_TIMESTAMP(6)>=GREATEST(?,CAST(? AS DATETIME(6))+INTERVAL ? SECOND)',[$job['eligible_at'],$safe,$retention])->fetchColumn();
        if (!(bool)$grace) return $this->finish($job,'grace','grace_period',$apply);
        $operation=function()use($job,$apply,$deadline){
            return PhotoBackupProtection::fence($this->db,function()use($job,$apply,$deadline){
            if($this->backup->protected($this->db,$job['storage_key']))return $this->finish($job,'protected_backup','backup_protected',$apply);
            // Renew and verify the SQL fence only after all blocking locks. The job row
            // remains locked through unlink and acknowledgement; expiry cannot steal it.
            if (microtime(true)>=$deadline) return $this->finish($job,'retry','run_deadline',$apply);
            if ($apply) $this->db->execute('UPDATE photo_file_jobs SET lease_until=UTC_TIMESTAMP(6)+INTERVAL 30 SECOND WHERE id=? AND lease_token=?',[$job['id'],$job['lease_token']]);
            try { $file=$this->files->cleanupFile($job['storage_key'],$apply); }
            catch (\RuntimeException $e) {
                if ($e->getMessage()==='unsafe_file') return $this->finish($job,'diagnostic','unsafe_file',$apply);
                throw $e;
            }
            if (!$apply) return ['kind'=>'ready','bytes'=>0];
            $result=$this->finish($job,$file['missing']?'missing':'deleted',null,true);
            return $result+['ready'=>true,'bytes'=>$file['bytes']];
            },fn()=>$this->finish($job,'protected_backup','backup_fence_busy',$apply));
        };
        return $apply?$this->files->locked($owner,$plant,$operation,$deadline):$operation();
    }

    private function finish(array $job,string $kind,?string $code,bool $apply): array
    {
        if ($apply) {
            $done=in_array($kind,['deleted','missing'],true); $state=$done?'done':($kind==='diagnostic'?'diagnostic':'pending');
            $this->db->execute("UPDATE photo_file_jobs SET state=?,last_error=?,completed_at=IF(?=1,UTC_TIMESTAMP(6),NULL),lease_token=NULL,lease_until=NULL,next_attempt_at=GREATEST(eligible_at,UTC_TIMESTAMP(6)+INTERVAL 60 SECOND),attempts=IF(?=1,attempts,GREATEST(0,attempts-1)) WHERE id=? AND lease_token=?",[$state,$code,(int)$done,(int)($done||$kind==='diagnostic'),$job['id'],$job['lease_token']]);
        }
        return ['kind'=>$kind];
    }
}
