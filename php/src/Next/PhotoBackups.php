<?php
declare(strict_types=1);
namespace Ficus\Next;
use Ficus\LocalFiles;

/** File backup only. A stage-10 SQL exporter may use the SAME read transaction callback. */
final class PhotoBackups
{
    public function __construct(private AuthRepository $db,private LocalFiles $source,private PhotoBackupFiles $destination)
    {
        $a=$source->root;$b=$destination->root;if(PHP_OS_FAMILY==='Windows'){$a=strtolower($a);$b=strtolower($b);}
        if($a===$b||str_starts_with($a,$b.DIRECTORY_SEPARATOR)||str_starts_with($b,$a.DIRECTORY_SEPARATOR))throw new \InvalidArgumentException('Backup roots must be separate');
    }
    private function locked(string $id,callable $work):mixed
    {
        PhotoBackupFiles::id($id);if($this->db->pdo->inTransaction())throw new \LogicException('Backup requires its own transaction');
        $name='ficus_backup_'.hash('sha256',(string)$this->db->pdo->query('SELECT DATABASE()')->fetchColumn().$id);$name=substr($name,0,64);
        if((int)$this->db->execute('SELECT GET_LOCK(?,0)',[$name])->fetchColumn()!==1)throw new \RuntimeException('backup_busy');
        try{return $work();}finally{$this->db->execute('SELECT RELEASE_LOCK(?)',[$name]);}
    }
    public function capture(string $id,bool $apply=false,int $maxPlants=1000,int $seconds=30,?callable $snapshotExporter=null):array
    {
        if($maxPlants<1||$maxPlants>5000||$seconds<1||$seconds>300)throw new \InvalidArgumentException('Invalid backup bounds');$deadline=microtime(true)+$seconds;
        if($snapshotExporter!==null&&!$apply)throw new \InvalidArgumentException('SQL export requires apply');
        return $this->locked($id,function()use($id,$apply,$maxPlants,$deadline,$snapshotExporter){
            $existing=$this->db->execute('SELECT * FROM photo_backups WHERE id=?',[$id])->fetch();
            if($existing&&$existing['state']!=='capturing')return ['backupId'=>$id,'items'=>(int)$existing['item_count'],'state'=>$existing['state'],'dry_run'=>!$apply];
            if($apply&&!$existing)$this->db->execute("INSERT INTO photo_backups(id,state) VALUES (?,'capturing')",[$id]);
            $start=hrtime(true);
            try{return PhotoBackupProtection::fence($this->db,function()use($id,$apply,$maxPlants,$deadline,$snapshotExporter,$start){
                $this->db->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                return Connection::transaction($this->db->pdo,function()use($id,$apply,$maxPlants,$deadline,$snapshotExporter,$start){
                    // This first consistent read fixes the SQL view. No owner/parent row locks.
                    $rows=$this->db->execute("SELECT p.user_id,p.id,p.photo_generation,p.photo_key,p.photo_thumb_key,p.external_photo_url FROM plants p JOIN users u ON u.id=p.user_id WHERE p.publication_state='published' AND u.status<>'deleting' ORDER BY p.id LIMIT ".($maxPlants+1))->fetchAll();
                    if(count($rows)>$maxPlants)throw new \RuntimeException('backup_capture_limit');$items=[];
                    foreach($rows as $p){
                        if(microtime(true)>=$deadline)throw new \RuntimeException('backup_deadline');
                        if($p['photo_key']===null&&$p['photo_thumb_key']===null)continue;
                        if($p['external_photo_url']!==null||!LocalFiles::owns($p['user_id'],$p['id'],$p['photo_key'])||!LocalFiles::owns($p['user_id'],$p['id'],$p['photo_thumb_key'])||$p['photo_key']===$p['photo_thumb_key'])throw new \RuntimeException('backup_reference_conflict');
                        foreach(['original'=>'photo_key','thumbnail'=>'photo_thumb_key'] as $variant=>$column){
                            $item=['user_id'=>$p['user_id'],'plant_id'=>$p['id'],'generation'=>(string)$p['photo_generation'],'variant'=>$variant,'storage_key'=>$p[$column]]+PhotoBackupFiles::digest($this->source,$p[$column],$deadline);$items[]=$item;
                            if($apply)$this->db->execute('INSERT INTO photo_backup_items(backup_id,user_id,plant_id,generation,variant,storage_key,byte_size,sha256) VALUES (?,?,?,?,?,?,?,?)',[$id,...array_values($item)]);
                        }
                    }
                    usort($items,fn($a,$b)=>strcmp($a['storage_key'],$b['storage_key']));$json=self::json($id,$items);$hash=hash('sha256',$json);
                    // Future DB dump must read through this PDO, use consistent reads only,
                    // never commit, acquire owner locks, run DDL, or send messages.
                    if($apply)$this->db->execute("UPDATE photo_backups SET state='ready',manifest_sha256=?,item_count=?,sealed_at=UTC_TIMESTAMP(6),last_error=NULL WHERE id=?",[$hash,count($items),$id]);
                    // Export sees the sealed header/items as this transaction's own
                    // writes, together with the same consistent application-data view.
                    if($snapshotExporter){$snapshotExporter($this->db->pdo,$id,$hash);if(!$this->db->pdo->inTransaction())throw new \RuntimeException('snapshot_contract_violation');}
                    return ['backupId'=>$id,'items'=>count($items),'state'=>$apply?'ready':'planned','dry_run'=>!$apply,'fenceMs'=>round((hrtime(true)-$start)/1e6,3)];
                });
            });}catch(\Throwable){if($apply)$this->db->execute("UPDATE photo_backups SET last_error='capture_failed' WHERE id=? AND state='capturing'",[$id]);throw new \RuntimeException('backup_capture_failed');}
        });
    }
    private static function json(string $id,array $items):string
    {return json_encode(['format'=>'ficus-photo-manifest-v1','backupId'=>$id,'items'=>$items],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    public function manifest(string $id,int $maxItems=10000):array
    {
        PhotoBackupFiles::id($id);if($maxItems<1||$maxItems>10000)throw new \InvalidArgumentException('Invalid manifest bound');
        $header=$this->db->execute('SELECT * FROM photo_backups WHERE id=?',[$id])->fetch();if(!$header||$header['state']==='capturing')throw new \RuntimeException('backup_unsealed');
        $items=$this->db->execute('SELECT user_id,plant_id,generation,variant,storage_key,byte_size,sha256 FROM photo_backup_items WHERE backup_id=? ORDER BY storage_key LIMIT '.($maxItems+1),[$id])->fetchAll();
        if(count($items)>$maxItems||count($items)!==(int)$header['item_count'])throw new \RuntimeException('backup_manifest_mismatch');
        foreach($items as &$item){$item['generation']=(string)$item['generation'];$item['byte_size']=(int)$item['byte_size'];if(!LocalFiles::owns($item['user_id'],$item['plant_id'],$item['storage_key']))throw new \RuntimeException('backup_manifest_mismatch');}unset($item);
        $json=self::json($id,$items);if(!hash_equals($header['manifest_sha256'],hash('sha256',$json)))throw new \RuntimeException('backup_manifest_mismatch');
        return ['header'=>$header,'items'=>$items,'json'=>$json];
    }
    public function copy(string $id,bool $apply=false,int $batch=100,int $seconds=30,string $after=''):array
    {
        if($batch<1||$batch>500||$seconds<1||$seconds>300||strlen($after)>255)throw new \InvalidArgumentException('Invalid copy bounds');$deadline=microtime(true)+$seconds;
        return $this->locked($id,function()use($id,$apply,$batch,$deadline,$after){
            $manifest=$this->manifest($id);if(!in_array($manifest['header']['state'],['ready','verified'],true))throw new \RuntimeException('backup_not_copyable');
            $out=['backupId'=>$id,'checked'=>0,'bytes_copied'=>0,'complete'=>false,'after'=>null,'dry_run'=>!$apply];$last=$after;
            try{
                foreach($manifest['items'] as $item){if(strcmp($item['storage_key'],$after)<=0)continue;if($out['checked']>=$batch||microtime(true)>=$deadline)break;
                    if($apply){$out['bytes_copied']+=$this->destination->copy($id,$this->source,$item,$deadline);$this->db->execute('UPDATE photo_backup_items SET copied_at=UTC_TIMESTAMP(6) WHERE backup_id=? AND storage_key=?',[$id,$item['storage_key']]);}
                    else PhotoBackupFiles::verify($this->source,$item,$deadline);
                    $out['checked']++;$last=$item['storage_key'];
                }
                $remaining=array_filter($manifest['items'],fn($i)=>strcmp($i['storage_key'],$last)>0);$out['complete']=!$remaining;
                if($remaining)$out['after']=$last;
                if($apply&&$out['complete']){$this->destination->manifest($id,$manifest['json'],true);$this->db->execute("UPDATE photo_backups SET last_error=NULL WHERE id=?",[$id]);}
                return $out;
            }catch(\Throwable){if($apply)$this->db->execute("UPDATE photo_backups SET state='ready',verified_at=NULL,last_error='copy_failed' WHERE id=?",[$id]);throw new \RuntimeException('backup_copy_failed');}
        });
    }
    /** Recheck every required destination before allowing release; no count-only success. */
    public function verify(string $id,bool $apply=false,int $maxItems=2000,int $seconds=30,bool $release=false):array
    {
        if($seconds<1||$seconds>300)throw new \InvalidArgumentException('Invalid verify bounds');$deadline=microtime(true)+$seconds;
        return $this->locked($id,function()use($id,$apply,$maxItems,$deadline,$release){
            $manifest=$this->manifest($id,$maxItems);if(!in_array($manifest['header']['state'],['ready','verified'],true))throw new \RuntimeException('backup_not_verifiable');
            try{
                $destination=$this->destination->generation($id);if(!$destination)throw new \RuntimeException('backup_destination_missing');
                $this->destination->manifest($id,$manifest['json'],false);
                if(!is_file($destination->root.DIRECTORY_SEPARATOR.'manifest.json'))throw new \RuntimeException('backup_manifest_missing');
                foreach($manifest['items'] as $item)PhotoBackupFiles::verify($destination,$item,$deadline);
                if($apply)PhotoBackupProtection::fence($this->db,function()use($id,$release){$this->db->execute("UPDATE photo_backups SET state=?,verified_at=UTC_TIMESTAMP(6),finished_at=IF(?=1,UTC_TIMESTAMP(6),NULL),last_error=NULL WHERE id=?",[$release?'released':'verified',(int)$release,$id]);});
                return ['backupId'=>$id,'verified'=>count($manifest['items']),'released'=>$apply&&$release,'dry_run'=>!$apply];
            }catch(\Throwable){if($apply)$this->db->execute("UPDATE photo_backups SET state='ready',verified_at=NULL,last_error='verification_failed' WHERE id=?",[$id]);throw new \RuntimeException('backup_verification_failed');}
        });
    }
    public function cancel(string $id,bool $apply=false):array
    {
        return $this->locked($id,function()use($id,$apply){$row=$this->db->execute('SELECT state FROM photo_backups WHERE id=?',[$id])->fetchColumn();if($row===false||$row==='released')throw new \RuntimeException('backup_not_cancellable');
            if($apply)PhotoBackupProtection::fence($this->db,fn()=>$this->db->execute("UPDATE photo_backups SET state='cancelled',finished_at=UTC_TIMESTAMP(6),last_error='explicitly_cancelled' WHERE id=?",[$id]));
            return ['backupId'=>$id,'cancelled'=>$apply,'dry_run'=>!$apply];});
    }
    public static function status(AuthRepository $db,int $batch=100,string $after=''):array
    {
        if($batch<1||$batch>500)throw new \InvalidArgumentException('Invalid status bounds');if($after!=='')PhotoBackupFiles::id($after);
        $rows=$db->execute('SELECT id,state,last_error,TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP(6)) age_seconds FROM photo_backups WHERE id>? ORDER BY id LIMIT '.$batch,[$after])->fetchAll();
        $out=array_fill_keys(['capturing','ready','verified','released','cancelled','stale_active','errors'],0);$out['oldest_active_seconds']=0;
        $threshold=getenv('FICUS_PHOTO_BACKUP_STALE_SECONDS');$threshold=$threshold===false?86400:$threshold;if(!ctype_digit((string)$threshold)||(int)$threshold<60||(int)$threshold>31536000)throw new \InvalidArgumentException('Invalid backup diagnostic age');
        foreach($rows as $row){$out[$row['state']]++;if($row['last_error']!==null)$out['errors']++;if(in_array($row['state'],['capturing','ready','verified'],true)){$out['oldest_active_seconds']=max($out['oldest_active_seconds'],(int)$row['age_seconds']);if((int)$row['age_seconds']>=(int)$threshold)$out['stale_active']++;}}
        return $out+['checked'=>count($rows),'after'=>count($rows)===$batch?$rows[array_key_last($rows)]['id']:null,'read_only'=>true];
    }
}
