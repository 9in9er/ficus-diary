<?php
declare(strict_types=1);
use Ficus\LocalFiles;
use Ficus\Next\{PhotoBackups,PhotoBackupFiles,PhotoBackupProtection,PhotoCleanup,PhotoCleanupPolicy,PhotoStorageAudit,PhotoLifecycleCursor,PhotoMaintenance,DomainMutations,PhotoTickets};
require __DIR__.'/photo-backup-fault-functions.php';
$bu='backup_owner';(new \Ficus\Next\UserRepository($pdo))->create($bu,'backup@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id=?",[$bu]);$db->defaults($bu,$config);$db->execute('UPDATE user_quotas SET upload_hourly=2000,upload_daily=2000,parallel_uploads=2000 WHERE user_id=?',[$bu]);$bs=$authSessions->issue($bu)['token'];
$br=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));$bd=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-backup-'.bin2hex(random_bytes(8));mkdir($br,0700);mkdir($bd,0700);$bf=new LocalFiles($br);$bfDestination=new PhotoBackupFiles($bd);$backup=new PhotoBackups($db,$bf,$bfDestination);$guard=PhotoBackupProtection::isolated($bf);$worker=new PhotoCleanup($db,$bf,new PhotoCleanupPolicy(),$guard);$bk=fn()=>bin2hex(random_bytes(16));
$image=imagecreatetruecolor(64,32);imagefilledrectangle($image,0,0,31,31,imagecolorallocate($image,80,150,30));ob_start();imagewebp($image,null,80);$bbytes=ob_get_clean();imagedestroy($image);
$tickets=new PhotoTickets($db,$authSessions,new DomainMutations($db,$authSessions),str_repeat('x',32),'https://localhost');
$bphoto=function(string $plant)use($repo,$bu,$tickets,$bs,$bk,$bf,$bbytes):array{
    $r=(int)$repo->photoParent($bu,$plant)['revision'];$t=$tickets->issue($bs,$bk(),$plant,['size'=>strlen($bbytes)],$r)['data'];$tickets->upload($bs,substr($t['url'],strpos($t['url'],'token=')+6),$bbytes,$bf);$tickets->prepare($bs,$plant,$t['uploadId'],$bf);$tickets->commit($bs,$bk(),$plant,$t['uploadId'],$r,$bf);return $repo->photoParent($bu,$plant);
};
$bage=function()use($db,$bu):void{$db->execute("UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY,next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE user_id=? AND state='pending'",[$bu]);$db->execute("UPDATE photo_uploads SET cleanup_safe_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE user_id=? AND state IN ('committed','failed')",[$bu]);};
foreach(['active','wishlist','hidden','sold','trash'] as $state){$id='backup_'.$state;$repo->create($bu,$id,'Synthetic '.$state);$bphoto($id);$set=match($state){'wishlist'=>'is_wishlisted=1','hidden'=>'hidden=1','sold'=>"sold_at='2026-01-01'",'trash'=>'deleted_at=UTC_TIMESTAMP(6)',default=>'pinned=1'};$db->execute("UPDATE plants SET $set WHERE id=?",[$id]);}
$repo->create($bu,'backup_external','Synthetic external');$db->execute("UPDATE plants SET external_photo_url='https://example.invalid/photo.webp' WHERE id='backup_external'");
$a=LocalFiles::uuid();$before=$db->execute('SELECT COUNT(*) FROM photo_backups')->fetchColumn();$dry=$backup->capture($a);
check($dry['items']===10&&$db->execute('SELECT COUNT(*) FROM photo_backups')->fetchColumn()===$before&&scandir($bd)===['.','..'],'backup dry capture is complete and changes no SQL or destination files');
$sqlSnapshot=[];$capture=$backup->capture($a,true,1000,30,function(PDO $view,string $id,string $hash)use(&$sqlSnapshot){$sqlSnapshot=$view->query("SELECT user_id,id,photo_key,photo_thumb_key,photo_generation,is_wishlisted,hidden,sold_at,deleted_at FROM plants WHERE publication_state='published' ORDER BY id")->fetchAll();$q=$view->prepare('SELECT state,manifest_sha256 FROM photo_backups WHERE id=?');$q->execute([$id]);$row=$q->fetch();check($row['state']==='ready'&&$row['manifest_sha256']===$hash&&$view->inTransaction(),'backup SQL exporter sees sealed manifest inside same consistent transaction');});
$manifest=$backup->manifest($a);check($capture['items']===10&&count($manifest['items'])===10&&count($sqlSnapshot)===6,'backup manifest covers both variants in all published states and excludes external bytes');
$variants=array_count_values(array_column($manifest['items'],'variant'));check(count(array_unique(array_column($manifest['items'],'plant_id')))===5&&($variants['original']??0)===5&&($variants['thumbnail']??0)===5,'backup original and thumbnail completeness');
check($backup->capture($a,true)['items']===10&&$backup->manifest($a)['json']===$manifest['json'],'backup sealed capture replay never rewrites its manifest');
$item=$manifest['items'][0];$db->execute("UPDATE photo_backup_items SET sha256=REPEAT('0',64),generation=999 WHERE backup_id=?",[$a]);
check($backup->manifest($a)['json']===$manifest['json'],'backup SQL manifest identity hash and generation are immutable');
rejects(fn()=>$db->execute('DELETE FROM photo_backup_items WHERE backup_id=?',[$a]),'backup manifest rows are retained without TTL');
$b=LocalFiles::uuid();$backup->capture($b,true);$old=$repo->photoParent($bu,'backup_active');
// A job exists before backup/replacement; real mutation restarts grace without losing pins.
PhotoCleanupPolicy::enqueue($db,$bu,'backup_active',$old['photo_key'],'superseded');$replacement=$bphoto('backup_active');$bage();
$r=$worker->run($bu,true,100);check($r['protected_backup']===2&&is_file($bf->path($old['photo_key']))&&is_file($bf->path($old['photo_thumb_key'])),'backup pins protect superseded pair including pre-existing cleanup job');
check((int)$db->execute('SELECT attempts FROM photo_file_jobs WHERE storage_key=?',[$old['photo_key']])->fetchColumn()===0,'backup protection does not consume cleanup failure budget');
$db->execute('UPDATE photo_backups SET created_at=UTC_TIMESTAMP(6)-INTERVAL 365 DAY WHERE id=?',[$a]);$bage();$worker->run($bu,true,100);check(is_file($bf->path($old['photo_key'])),'backup unfinished pins have no automatic age expiry');
$cursor='';$pages=0;$copied=0;do{$r=$backup->copy($a,true,3,30,$cursor);$copied+=$r['bytes_copied'];$cursor=$r['after']??'';$pages++;}while(!$r['complete']);
check($pages===4&&$copied>0&&is_file($bfDestination->generation($a)->root.DIRECTORY_SEPARATOR.'manifest.json'),'backup bounded streaming copy publishes immutable manifest and exact generation');
$r=$backup->copy($a,true,500);check($r['bytes_copied']===0&&$r['checked']===10,'backup repeat rehashes existing destination without rewriting verified files');
$verified=$backup->verify($a,true);check($verified['verified']===10&&!$verified['released'],'backup verification alone retains pins');
$backup->verify($a,true,2000,30,true);$bage();$worker->run($bu,true,100);check(is_file($bf->path($old['photo_key'])),'backup release does not release another operations pins');
$backup->cancel($b,true);$bage();$worker->run($bu,true,100);check(!file_exists($bf->path($old['photo_key']))&&is_file($bf->path($replacement['photo_key'])),'backup explicit cancellation releases only its pins after other copy is safe');
$detachBackup=LocalFiles::uuid();$backup->capture($detachBackup,true);$hiddenOld=$repo->photoParent($bu,'backup_hidden');$detachMutations=new DomainMutations($db,$authSessions);$detachDomain=new \Ficus\Next\PlantDomainService($db,$repo,$detachMutations,$config,new \Ficus\Next\DomainConfig());
(new \Ficus\Next\PhotoReferences($db,$detachMutations,$detachDomain,$repo))->detach($bs,$bk(),'backup_hidden',(int)$hiddenOld['revision'],(int)$hiddenOld['photo_generation']);$bage();$worker->run($bu,true,100);
check(is_file($bf->path($hiddenOld['photo_key']))&&is_file($bf->path($hiddenOld['photo_thumb_key'])),'backup protects logically detached pair after manifest capture');
$backup->copy($detachBackup,true,500);$backup->verify($detachBackup,true,2000,30,true);$bage();$worker->run($bu,true,100);check(!file_exists($bf->path($hiddenOld['photo_key'])),'backup detached bytes are collected only after verified release');$bphoto('backup_hidden');
require __DIR__.'/photo-backup-restore.php';

$c=LocalFiles::uuid();$backup->capture($c,true);$m=$backup->manifest($c);$target=$m['items'][0];$path=$bf->path($target['storage_key']);$original=file_get_contents($path);
file_put_contents($path,substr($original,0,-1).chr(ord(substr($original,-1))^1));
try{rejects(fn()=>$backup->copy($c,true,500),'backup source SHA mismatch leaves operation pinned and unfinished');}finally{file_put_contents($path,$original);}
check($db->execute('SELECT state FROM photo_backups WHERE id=?',[$c])->fetchColumn()==='ready','backup copy failure never releases pins');
$GLOBALS['ficus_backup_test_write_failure']=true;try{rejects(fn()=>$backup->copy($c,true,500),'backup ENOSPC-style short write never publishes destination file');}finally{$GLOBALS['ficus_backup_test_write_failure']=false;}
$backup->copy($c,true,500);$dest=$bfDestination->generation($c);$targetPath=$dest->path($target['storage_key']);$saved=file_get_contents($targetPath);file_put_contents($targetPath,substr($saved,0,-1).chr(ord(substr($saved,-1))^1));
rejects(fn()=>$backup->verify($c,true,2000,30,true),'backup corrupted destination cannot release pins');
rejects(fn()=>$backup->copy($c,true,500),'backup existing corrupt destination is not silently overwritten');
check(file_get_contents($path)===$original,'backup source immutable bytes remain unchanged');unlink($targetPath);$backup->copy($c,true,500);$backup->verify($c,true,2000,30,true);check(true,'backup resumes and releases after verified repair in isolated destination');
$missing=LocalFiles::uuid();$held=$path.'.synthetic-hold';rename($path,$held);try{rejects(fn()=>$backup->capture($missing,true),'backup missing required source cannot seal manifest');}finally{rename($held,$path);}
check($db->execute('SELECT state FROM photo_backups WHERE id=?',[$missing])->fetchColumn()==='capturing'&&$db->execute('SELECT last_error FROM photo_backups WHERE id=?',[$missing])->fetchColumn()==='capture_failed','backup failed capture is diagnosable and never successful');$backup->cancel($missing,true);
$rollback=LocalFiles::uuid();$db->execute("CREATE TRIGGER backup_capture_rollback BEFORE INSERT ON photo_backup_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
try{rejects(fn()=>$backup->capture($rollback,true),'backup SQL rollback never partially registers manifest');}finally{$db->execute('DROP TRIGGER backup_capture_rollback');}
check((int)$db->execute('SELECT COUNT(*) FROM photo_backup_items WHERE backup_id=?',[$rollback])->fetchColumn()===0,'backup rollback leaves no partial manifest or pins');$backup->capture($rollback,true);$backup->cancel($rollback,true);check(true,'backup interrupted capture resumes safely before seal');
$audit=new PhotoStorageAudit($db,$bf,new PhotoLifecycleCursor($security->key));$r=$audit->run('references',$bu);check($r['missing_current']===0&&$r['incomplete_pairs']===0,'audit SQL to files verifies complete current pairs');
$current=$repo->photoParent($bu,'backup_active');$path=$bf->path($current['photo_thumb_key']);$held=$path.'.synthetic-hold';rename($path,$held);try{$r=$audit->run('references',$bu);check($r['missing_current']===1&&$r['incomplete_pairs']===1,'audit detects missing current thumbnail and incomplete pair');}finally{rename($held,$path);}
$orphan=LocalFiles::prefix($bu,'backup_active').'photos/'.LocalFiles::uuid().'.webp';$bf->accept($orphan,$bbytes,strlen($bbytes));$r=$audit->run('files',$bu,500,30,null,true);check($r['unknown']===1&&is_file($bf->path($orphan))&&(int)$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key=?',[$orphan])->fetchColumn()===0,'audit files to SQL retains unknown orphan without job or move');
$snapshot=$db->execute('SELECT * FROM photo_file_jobs ORDER BY id')->fetchAll();$maintenance=new PhotoMaintenance($db,$bf,$guard,new PhotoLifecycleCursor($security->key));$maintenance->run($bu,false,10,5);check($snapshot===$db->execute('SELECT * FROM photo_file_jobs ORDER BY id')->fetchAll(),'maintenance dry orchestration changes no queue or leases');
check(PhotoMaintenance::schedule()===['lifecycle_seconds'=>3600,'inventory_seconds'=>604800,'installed'=>false,'database_backup_scheduler'=>false],'maintenance schedule recommends hourly lifecycle and weekly audit without installation');
check(PhotoBackupProtection::environment()->protected($db,$current['photo_key']),'production deletion remains blocked by default after pinning implementation');
rejects(fn()=>$bfDestination->generation('../escape',true),'backup generation rejects path traversal');
require __DIR__.'/photo-backup-concurrency.php';
