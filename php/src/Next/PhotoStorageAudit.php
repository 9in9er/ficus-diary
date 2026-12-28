<?php
declare(strict_types=1);
namespace Ficus\Next;
use Ficus\LocalFiles;

/** Read-only bidirectional reconciliation. Filesystem traversal is the existing inventory. */
final readonly class PhotoStorageAudit
{
    public function __construct(private AuthRepository $db,private LocalFiles $files,private PhotoLifecycleCursor $cursors) {}
    public function run(string $direction,?string $owner=null,int $batch=100,int $seconds=30,?string $cursor=null,bool $hashes=false):array
    {
        if(!in_array($direction,['references','files'],true)||$batch<1||$batch>500||$seconds<1||$seconds>300)throw new \InvalidArgumentException('Invalid audit bounds');if($owner!==null)Validation::id($owner);
        $deadline=microtime(true)+$seconds;$out=array_fill_keys(['rows','visited','current_original','current_thumbnail','missing_current','incomplete_pairs','staging','prepared','partial','active_operations','terminal_files','pending_jobs','diagnostic_jobs','done_jobs','backup_protected','unknown','unsafe','contradictions','hash_mismatch','hash_checked','hash_deferred'],0);$out+=['cursor'=>null,'complete'=>false,'read_only'=>true];
        if($direction==='references'){
            $scope=hash('sha256',$this->files->root.'|audit-references|'.($owner??'*'));$after=$this->cursors->decode($scope,$cursor)['after']??'';if($after!=='')Validation::id($after);
            $where="publication_state='published' AND id>?";$args=[$after];if($owner!==null){$where.=' AND user_id=?';$args[]=$owner;}
            $rows=$this->db->execute("SELECT user_id,id,photo_key,photo_thumb_key,external_photo_url FROM plants WHERE $where ORDER BY id LIMIT $batch",$args)->fetchAll();$last=$after;
            foreach($rows as $p){if(microtime(true)>=$deadline)break;$out['rows']++;$present=[];
                if($p['external_photo_url']!==null&&($p['photo_key']!==null||$p['photo_thumb_key']!==null))$out['contradictions']++;
                foreach(['original'=>'photo_key','thumbnail'=>'photo_thumb_key'] as $variant=>$column){
                    $key=$p[$column];if($key===null){$present[$variant]=false;continue;}
                    if(!LocalFiles::owns($p['user_id'],$p['id'],$key)){$out['contradictions']++;$present[$variant]=false;continue;}
                    try{$opened=$this->files->openRead($key);fclose($opened['stream']);$present[$variant]=true;$out['current_'.$variant]++;if($hashes)$this->hash($key,$deadline,$out);}
                    catch(\Throwable){$out['missing_current']++;$present[$variant]=false;}
                }
                if(($p['photo_key']!==null||$p['photo_thumb_key']!==null)&&(!($present['original']??false)||!($present['thumbnail']??false)))$out['incomplete_pairs']++;
                $last=$p['id'];
            }
            $out['complete']=$out['rows']===count($rows)&&count($rows)<$batch;if(!$out['complete'])$out['cursor']=$this->cursors->encode($scope,['after'=>$last]);if($out['hash_deferred']>0){$out['complete']=false;$out['cursor']=$this->cursors->encode($scope,['after'=>$after]);}return $out;
        }
        $scan=(new PhotoFileInventory($this->files,$this->cursors))->scan($owner,$batch,$deadline,$cursor);$out['visited']=$scan['visited'];$out['unsafe']=$scan['unsafe'];$out['cursor']=$scan['cursor'];$out['complete']=$scan['cursor']===null;
        $out['file_bytes']=0;
        foreach($scan['entries'] as $key){
            if(microtime(true)>=$deadline){$out['complete']=false;$out['cursor']=$cursor??$this->cursors->encode((new PhotoFileInventory($this->files,$this->cursors))->scope($owner),['frames'=>[['path'=>$owner===null?'plants':'plants/'.hash('sha256',$owner),'offset'=>0]]]);break;}
            $base=preg_replace('/\.[a-f0-9]{24}\.part$/D','',$key);$parts=explode('/',$base);$known=false;if($base!==$key)$out['partial']++;
            try {
                $out['file_bytes']+=$this->files->cleanupFile($key,false)['bytes'];
            } catch (\RuntimeException) {
                $out['unsafe']++;
                continue;
            }
            $parent=$this->db->execute('SELECT user_id,id,photo_key,photo_thumb_key FROM plants WHERE id=?',[$parts[2]])->fetch();
            if($parent&&hash('sha256',$parent['user_id'])!==$parts[1]){$out['contradictions']++;continue;}
            if($parent){
                foreach(['original'=>'photo_key','thumbnail'=>'photo_thumb_key'] as $v=>$col)if($parent[$col]===$key){$out['current_'.$v]++;$known=true;}
                $tickets=$this->db->execute('SELECT * FROM photo_uploads WHERE user_id=? AND plant_id=? ORDER BY id LIMIT 1001',[$parent['user_id'],$parent['id']])->fetchAll();
                if(count($tickets)>1000){$out['contradictions']++;continue;}
                foreach($tickets as $t)if(in_array($base,PhotoTickets::cleanupKeys($t),true)){
                    $known=true;$out[$parts[3]==='uploads'?'staging':'prepared']++;
                    $out[in_array($t['state'],['issued','uploaded','prepared'],true)?'active_operations':'terminal_files']++;
                }
            }
            $job=$this->db->execute('SELECT user_id,plant_id,state FROM photo_file_jobs WHERE storage_key=?',[$key])->fetch();
            if($job){$known=true;$out[$job['state']==='diagnostic'?'diagnostic_jobs':($job['state']==='done'?'done_jobs':'pending_jobs')]++;if(!LocalFiles::owns($job['user_id'],$job['plant_id'],$base)&&!LocalFiles::owns($job['user_id'],$job['plant_id'],$base,'uploads'))$out['contradictions']++;}
            $pin=$this->db->execute("SELECT i.backup_id FROM photo_backup_items i JOIN photo_backups b ON b.id=i.backup_id WHERE i.storage_key=? AND b.state IN ('ready','verified') LIMIT 1",[$key])->fetchColumn();
            if($pin!==false){$known=true;$out['backup_protected']++;}
            if(!$known)$out['unknown']++;if($hashes)$this->hash($key,$deadline,$out);
        }
        if($out['hash_deferred']>0){$out['complete']=false;$out['cursor']=$cursor??$this->cursors->encode((new PhotoFileInventory($this->files,$this->cursors))->scope($owner),['frames'=>[['path'=>$owner===null?'plants':'plants/'.hash('sha256',$owner),'offset'=>0]]]);}
        return $out;
    }
    private function hash(string $key,float $deadline,array &$out):void
    {
        $expected=$this->db->execute('SELECT DISTINCT sha256,byte_size FROM photo_backup_items WHERE storage_key=? LIMIT 2',[$key])->fetchAll();
        if(count($expected)>1){$out['contradictions']++;return;}
        if(!$expected){
            $tickets=$this->db->execute('SELECT upload_key,byte_size,upload_sha256,prepared_metadata FROM photo_uploads WHERE upload_key=? OR prepared_key=? OR prepared_thumb_key=? LIMIT 2',[$key,$key,$key])->fetchAll();
            foreach($tickets as $t){if($t['upload_key']===$key&&$t['upload_sha256']!==null)$expected[]=['sha256'=>$t['upload_sha256'],'byte_size'=>$t['byte_size']];
                foreach(json_decode($t['prepared_metadata']??'{}',true,32,JSON_THROW_ON_ERROR) as $entry)if(($entry['key']??null)===$key)$expected[]=['sha256'=>$entry['sha256'],'byte_size'=>$entry['size']];}
        }
        if(!$expected)return;
        try{
            $probe=$this->files->cleanupFile($key,false);if($probe['missing']||$probe['bytes']>LocalFiles::MAX_BYTES)throw new \RuntimeException('audit_missing');
            $stream=fopen($this->files->path($key),'rb');if(!$stream)throw new \RuntimeException('audit_unavailable');$hash=hash_init('sha256');$bytes=0;
            try{while(!feof($stream)){if(microtime(true)>=$deadline)throw new \RuntimeException('audit_deadline');$chunk=fread($stream,65536);if($chunk===false)throw new \RuntimeException('audit_read_failed');$bytes+=strlen($chunk);hash_update($hash,$chunk);}}finally{fclose($stream);}
            $digest=hash_final($hash);foreach($expected as $entry)if($bytes!==(int)$entry['byte_size']||!hash_equals($entry['sha256'],$digest))throw new \RuntimeException('audit_hash_mismatch');
            $out['hash_checked']++;
        }catch(\Throwable $e){if($e->getMessage()==='audit_deadline')$out['hash_deferred']++;else $out['hash_mismatch']++;}
    }
}
