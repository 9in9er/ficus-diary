<?php
declare(strict_types=1);
namespace Ficus\Next;
use Ficus\LocalFiles;

/** Metadata collectors and draft finalization; physical unlink belongs to PhotoCleanup. */
final class PhotoLifecycle
{
    private PhotoFileInventory $inventory;
    private float $deadline=0;
    public function __construct(private AuthRepository $db,private LocalFiles $files,private PhotoCleanupPolicy $policy,private PhotoBackupProtection $backup,private PhotoLifecycleCursor $cursors)
    {$this->inventory=new PhotoFileInventory($files,$cursors);}

    public function run(string $operation,?string $owner=null,bool $apply=false,int $batch=100,int $seconds=30,?string $cursor=null,int $fileLimit=500):array
    {
        if(!in_array($operation,['tickets','drafts','files','finalize'],true)||$batch<1||$batch>500||$seconds<1||$seconds>300||$fileLimit<1||$fileLimit>500||$this->db->pdo->inTransaction())throw new \InvalidArgumentException('Invalid lifecycle limits');
        if($owner!==null)Validation::id($owner);$deadline=microtime(true)+$seconds;$this->deadline=$deadline;
        $out=array_fill_keys(['tickets_checked','expired_stale','terminal','retirable','drafts_checked','expired_cancelled','jobs_registered','jobs_to_register','jobs_existing','grace','protected_operations','waiting_cleanup','finalized','finalizable','reservations_released','unknown','contradictions','diagnostic','current','staging','prepared','registered','terminal_leftovers','unsafe','visited'],0);
        $out+=['dry_run'=>!$apply,'cursor'=>null,'complete'=>false];
        if($operation==='files'){
            $scan=$this->inventory->scan($owner,min($batch,$fileLimit),$deadline,$cursor);$out['unsafe']=$scan['unsafe'];$out['diagnostic']=$scan['unsafe'];$out['visited']=$scan['visited'];$out['cursor']=$scan['cursor'];$out['complete']=$scan['cursor']===null;
            $timeout=(int)$this->db->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();$this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
            try{foreach($scan['entries'] as $key){if(microtime(true)>=$deadline){$out['complete']=false;break;}$this->inspectFile($key,$owner,$apply,$out);}}
            finally{$this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout='.$timeout);}
            // Scanner's cursor must never skip entries not classified before deadline.
            // Classification is bounded SQL work for at most batch entries; a timed-out
            // page can safely be replayed using its input cursor (enqueue is idempotent).
            if(microtime(true)>=$deadline){$out['complete']=false;$out['cursor']=$cursor??$this->cursors->encode($this->inventory->scope($owner),['frames'=>[['path'=>$owner===null?'plants':'plants/'.hash('sha256',$owner),'offset'=>0]]]);}
            $out['diagnostic']+=$out['contradictions'];return $out;
        }
        $scope=hash('sha256',$this->files->root.'|'.$operation.'|'.($owner??'*'));
        $position=$this->cursors->decode($scope,$cursor);$after=$position['after']??'';if($after!=='')Validation::id($after);
        $args=[$after];$where='id>?';if($owner!==null){$where.=' AND user_id=?';$args[]=$owner;}
        $table=$operation==='tickets'?'photo_uploads':'plants';
        if($table==='plants')$where.=" AND publication_state IN ('draft','cancelled') AND draft_finalized_at IS NULL";
        $columns=$table==='plants'?'id,user_id':'id,user_id,plant_id';
        $rows=$this->db->execute("SELECT $columns FROM $table WHERE $where ORDER BY id LIMIT $batch",$args);
        $rows=$rows->fetchAll();$last=$after;$processed=0;
        $timeout=(int)$this->db->pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();$this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
        try{foreach($rows as $candidate){
            if(microtime(true)>=$deadline)break;
            $delta=$out;foreach($delta as $k=>$v)if(is_int($v))$delta[$k]=0;
            try{Connection::transaction($this->db->pdo,function()use($candidate,$operation,$apply,$fileLimit,$deadline,&$delta){
                $owner=$candidate['user_id'];$plant=$operation==='tickets'?$candidate['plant_id']:$candidate['id'];
                $user=$this->db->user($owner,true);
                if(!$user){$delta['contradictions']++;return;}
                if($user['status']==='deleting'&&$operation!=='tickets')return;
                if($apply&&$user['status']==='deleting')AccountDeletion::requireApproval($owner);
                $parent=(new PlantRepository($this->db->pdo))->photoParent($owner,$plant,true);
                if(!$parent){$delta['contradictions']++;return;}
                if($operation==='tickets'){
                    $ticket=$this->db->execute('SELECT *,expires_at<=UTC_TIMESTAMP(6) expired FROM photo_uploads WHERE user_id=? AND plant_id=? AND id=? FOR UPDATE',[$owner,$plant,$candidate['id']])->fetch();
                    if($ticket)$this->ticket($ticket,$parent,$apply,$delta,$user['status']==='deleting');
                }else{
                    $delta['drafts_checked']++;
                    if($parent['draft_finalized_at']!==null||$parent['publication_state']==='published')return;
                    if($parent['publication_state']==='draft'&&(bool)$parent['draft_valid']){$delta['protected_operations']++;return;}
                    $delta['expired_cancelled']++;
                    $tickets=$this->db->execute('SELECT * FROM photo_uploads WHERE user_id=? AND plant_id=? ORDER BY id LIMIT 1001 FOR UPDATE',[$owner,$plant])->fetchAll();
                    if(count($tickets)>1000||$this->anomalous($parent,$tickets)){$delta['contradictions']++;return;}
                    if($operation==='drafts'){
                        if($apply)$this->db->execute("UPDATE plants SET revision=revision+IF(publication_state='draft',1,0),publication_state='cancelled',draft_cleanup_safe_at=COALESCE(draft_cleanup_safe_at,UTC_TIMESTAMP(6)) WHERE user_id=? AND id=?",[$owner,$plant]);
                        foreach($tickets as $ticket){$this->withinBudget();$this->retireAndRegister($ticket,$apply,$delta);}
                    }else $this->finalize($parent,$tickets,$apply,$fileLimit,$deadline,$delta);
                }
            });foreach($delta as $k=>$v)if(is_int($v))$out[$k]+=$v;
            }catch(\PDOException){$out['diagnostic']++;if(microtime(true)>=$deadline)break;}catch(\RuntimeException $e){if($e->getMessage()==='lifecycle_deadline')break;$out['contradictions']++;}
            $last=$candidate['id'];$processed++;
        }}finally{$this->db->pdo->exec('SET SESSION innodb_lock_wait_timeout='.$timeout);}
        $out['diagnostic']+=$out['contradictions'];$out['complete']=$processed===count($rows)&&count($rows)<$batch;
        if(!$out['complete'])$out['cursor']=$this->cursors->encode($scope,['after'=>$last]);
        return $out;
    }

    private function ticket(array $t,array $parent,bool $apply,array &$out,bool $deleting):void
    {
        $out['tickets_checked']++;
        foreach(PhotoTickets::cleanupKeys($t) as $key)if(!LocalFiles::owns($t['user_id'],$t['plant_id'],$key)&&!LocalFiles::owns($t['user_id'],$t['plant_id'],$key,'uploads')){$out['contradictions']++;return;}
        $active=in_array($t['state'],['issued','uploaded','prepared'],true);
        $stale=$deleting||(bool)$t['expired']||(int)$parent['revision']!==(int)$t['expected_revision']||(int)$parent['photo_generation']!==(int)$t['expected_generation']||$parent['publication_state']==='cancelled'||($parent['publication_state']==='draft'&&!(bool)$parent['draft_valid'])||$parent['deleted_at']!==null;
        if($active&&!$stale){$out['protected_operations']++;return;}
        if($active)$out['expired_stale']++;
        $this->retireAndRegister($t,$apply,$out,$deleting);
    }
    private function retireAndRegister(array $t,bool $apply,array &$out,bool $deleting=false):void
    {
        $this->withinBudget();
        $active=in_array($t['state'],['issued','uploaded','prepared'],true);
        $keys=$t['state']==='committed'&&!$deleting?[$t['upload_key']]:PhotoTickets::cleanupKeys($t);$known=[];
        if($active&&$apply)foreach($keys as $key)$known[$key]=$this->db->execute('SELECT id FROM photo_file_jobs WHERE storage_key=? FOR UPDATE',[$key])->fetchColumn()!==false;
        if($active){$out[$apply?'terminal':'retirable']++;if($apply)PhotoTickets::retire($this->db,$t,$deleting);}
        elseif($apply&&$t['cleanup_safe_at']===null)$this->db->execute('UPDATE photo_uploads SET cleanup_safe_at=UTC_TIMESTAMP(6) WHERE id=?',[$t['id']]);
        foreach($keys as $key)$this->register($t,$key,$apply,$out,$active&&$apply&&!$known[$key]);
    }
    private function register(array $t,string $key,bool $apply,array &$out,bool $justCreated=false):void
    {
        $this->withinBudget();
        $existing=$this->db->execute('SELECT * FROM photo_file_jobs WHERE storage_key=? FOR UPDATE',[$key])->fetch();
        if($existing){
            if($existing['user_id']!==$t['user_id']||$existing['plant_id']!==$t['plant_id']){$out['contradictions']++;return;}
            $out[$justCreated?'jobs_registered':'jobs_existing']++;
            if($apply&&$existing['reason']==='uncommitted'&&$existing['source_upload_id']===null)$this->db->execute('UPDATE photo_file_jobs SET source_upload_id=? WHERE id=?',[$t['id'],$existing['id']]);
            return;
        }
        $out[$apply?'jobs_registered':'jobs_to_register']++;
        if($apply)PhotoCleanupPolicy::enqueue($this->db,$t['user_id'],$t['plant_id'],$key,'uncommitted',$t['id']);
    }
    private function anomalous(array $p,array $tickets):bool
    {
        if($p['photo_key']!==null||$p['photo_thumb_key']!==null||$p['external_photo_url']!==null||(int)$p['photo_generation']!==0||(int)$p['care_history_revision']!==0||$p['watering_check_override']!==null||$p['sold_at']!==null||$p['deleted_at']!==null||$p['hidden'])return true;
        foreach(json_decode($p['care_state'],true,32,JSON_THROW_ON_ERROR) as $value)if($value!==[]&&$value!==null)return true;
        if(json_decode($p['source_data'],true,32,JSON_THROW_ON_ERROR)!==[])return true;
        foreach(['care_events','care_retired_events','notes'] as $table)if($this->db->execute("SELECT 1 FROM $table WHERE user_id=? AND plant_id=? LIMIT 1",[$p['user_id'],$p['id']])->fetchColumn()!==false)return true;
        foreach($tickets as $t){$this->withinBudget();if($t['state']==='committed')return true;foreach(PhotoTickets::cleanupKeys($t) as $key)if(!LocalFiles::owns($p['user_id'],$p['id'],$key)&&!LocalFiles::owns($p['user_id'],$p['id'],$key,'uploads'))return true;}
        return false;
    }
    private function finalize(array $p,array $tickets,bool $apply,int $fileLimit,float $deadline,array &$out):void
    {
        if($p['publication_state']!=='cancelled'||$p['draft_cleanup_safe_at']===null){$out['waiting_cleanup']++;return;}
        foreach($tickets as $t){$this->withinBudget();if($t['state']!=='failed'||$t['cleanup_safe_at']===null){$out['protected_operations']++;return;}
            foreach(PhotoTickets::cleanupKeys($t) as $key){$j=$this->db->execute('SELECT state,user_id,plant_id FROM photo_file_jobs WHERE storage_key=? FOR UPDATE',[$key])->fetch();if(!$j||$j['state']!=='done'||$j['user_id']!==$p['user_id']||$j['plant_id']!==$p['id']){$out['waiting_cleanup']++;return;}}}
        if($this->db->execute("SELECT 1 FROM photo_file_jobs WHERE user_id=? AND plant_id=? AND state<>'done' LIMIT 1 FOR UPDATE",[$p['user_id'],$p['id']])->fetchColumn()!==false){$out['waiting_cleanup']++;return;}
        if(!(bool)$this->db->execute('SELECT UTC_TIMESTAMP(6)>=CAST(? AS DATETIME(6))+INTERVAL ? SECOND',[$p['draft_cleanup_safe_at'],$this->policy->uncommitted])->fetchColumn()){$out['grace']++;return;}
        $operation=function()use($p,$apply,$fileLimit,$deadline,&$out){
            PhotoBackupProtection::fence($this->db,function()use($p,$apply,$fileLimit,$deadline,&$out){
            if($this->backup->protected($this->db,null,$p['user_id'],$p['id'])){$out['waiting_cleanup']++;return;}
            if(!$this->inventory->emptyPlant($p['user_id'],$p['id'],$fileLimit,$deadline)){$out['waiting_cleanup']++;return;}
            if($apply)$this->db->execute("UPDATE plants SET name='',description=NULL,links='[]',price=NULL,price_raw=NULL,sale_price=NULL,acquired_at=NULL,created_at=NULL,watering_settings=NULL,watering_check_override=NULL,care_state='{}',source_data='{}',is_wishlisted=0,pinned=0,replanted=0,draft_finalized_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE user_id=? AND id=? AND draft_finalized_at IS NULL",[$p['user_id'],$p['id']]);
            if($apply){$out['finalized']++;$out['reservations_released']++;}else $out['finalizable']++;
            },function()use(&$out){$out['waiting_cleanup']++;});
        };
        if($apply)$this->files->locked($p['user_id'],$p['id'],$operation,$deadline);else $operation();
    }
    private function inspectFile(string $key,?string $scopeOwner,bool $apply,array &$totals):void
    {
        $out=[];foreach($totals as $k=>$v)if(is_int($v))$out[$k]=0;
        $base=preg_replace('/\.[a-f0-9]{24}\.part$/D','',$key);$parts=explode('/',$base);
        try{Connection::transaction($this->db->pdo,function()use($key,$base,$parts,$scopeOwner,$apply,&$out){
            $candidate=$this->db->execute('SELECT user_id FROM plants WHERE id=?',[$parts[2]])->fetchColumn();
            if($candidate===false&&$scopeOwner!==null&&$key===$base&&hash('sha256',$scopeOwner)===$parts[1]){
                $user=$this->db->user($scopeOwner,true);
                if(($user['status']??null)==='deleting'&&AccountDeletion::heldReference($this->db,$scopeOwner,$parts[2],$key)){
                    $job=$this->db->execute("SELECT state FROM photo_file_jobs WHERE user_id=? AND plant_id=? AND storage_key=? FOR UPDATE",[$scopeOwner,$parts[2],$key])->fetchColumn();
                    if($job!==false&&$job!=='done'){$out['registered']++;return;}
                }
            }
            if($candidate===false||($scopeOwner!==null&&$candidate!==$scopeOwner)||hash('sha256',$candidate)!==$parts[1]){$out['unknown']++;return;}
            $this->db->user($candidate,true);$parent=(new PlantRepository($this->db->pdo))->photoParent($candidate,$parts[2],true);
            if(!$parent){$out['unknown']++;return;}
            if($this->files->cleanupFile($key,false)['missing'])return;
            $tickets=$this->db->execute('SELECT * FROM photo_uploads WHERE user_id=? AND plant_id=? ORDER BY id LIMIT 1001 FOR UPDATE',[$candidate,$parts[2]])->fetchAll();
            if(count($tickets)>1000){$out['diagnostic']++;return;}
            $references=$this->db->execute('SELECT user_id,id FROM plants WHERE photo_key=? UNION ALL SELECT user_id,id FROM plants WHERE photo_thumb_key=?',[$key,$key])->fetchAll();
            foreach($references as $reference)if($reference['user_id']!==$candidate||$reference['id']!==$parts[2]){$out['contradictions']++;return;}
            if(in_array($key,[$parent['photo_key'],$parent['photo_thumb_key']],true)){$out['current']++;return;}
            $matched=null;foreach($tickets as $t){$this->withinBudget();if(in_array($base,PhotoTickets::cleanupKeys($t),true)){
                if(in_array($t['state'],['issued','uploaded','prepared'],true)){$out['protected_operations']++;return;}$matched=$t;
            }}
            $job=$this->db->execute('SELECT * FROM photo_file_jobs WHERE storage_key=? FOR UPDATE',[$key])->fetch();
            if($job){$out['registered']++;if($job['state']==='done'||$job['user_id']!==$candidate||$job['plant_id']!==$parts[2])$out['contradictions']++;return;}
            if(!$matched){$out['unknown']++;return;}
            $out['terminal_leftovers']++;$out[$parts[3]==='uploads'?'staging':'prepared']++;
            if($matched['cleanup_safe_at']===null){$out['diagnostic']++;return;}
            $this->register($matched,$key,$apply,$out);
        });foreach($out as $k=>$v)$totals[$k]+=$v;}catch(\Throwable){$totals['diagnostic']++;}
    }
    private function withinBudget():void
    {if(microtime(true)>=$this->deadline)throw new \RuntimeException('lifecycle_deadline');}
}
