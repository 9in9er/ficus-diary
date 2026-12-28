<?php
declare(strict_types=1);
$bchild=function(array $job,string $script='photo-backup-worker.php')use($database,$security,$br,$bd,$bu):array{
    $job+=['database'=>$database,'key'=>base64_encode($security->key),'root'=>$br,'destination'=>$bd,'owner'=>$bu];$p=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/'.$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('Backup child unavailable');fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);return [$p,$pipes];
};
$bresult=function(array $child):array{[$p,$pipes]=$child;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||$err!=='')throw new RuntimeException('Backup child failed');return json_decode($out,true,32,JSON_THROW_ON_ERROR);};
$bkill=function(array $child):void{proc_terminate($child[0]);foreach([1,2] as $i)fclose($child[1][$i]);proc_close($child[0]);};
$bwait=function(callable $condition):void{$end=microtime(true)+8;do{clearstatcache();if($condition())return;usleep(10000);}while(microtime(true)<$end);throw new RuntimeException('Backup barrier not reached');};
// Capture fixes its SQL view, then a real commit changes refs before pins commit.
// Worker obtains an older RR view while waiting for the fence; FOR SHARE must see pins.
$concurrent=\Ficus\LocalFiles::uuid();$gate='backup_gate_'.$database;$ready='backup_ready_'.$database;$db->execute('SELECT GET_LOCK(?,0)',[$gate]);
$captureChild=$bchild(['action'=>'capture','id'=>$concurrent,'gate'=>$gate,'ready'=>$ready]);
try{
    $bwait(fn()=>$db->execute('SELECT IS_USED_LOCK(?)',[$ready])->fetchColumn()!==null);
    $concurrentOld=$repo->photoParent($bu,'backup_active');$concurrentNew=$bphoto('backup_active');$bage();
    $db->execute("UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE user_id=? AND storage_key<>? AND state='pending'",[$bu,$concurrentOld['photo_key']]);
    $readviewMarker='backup_readview_'.$database;$collector=$bchild(['batch'=>100,'readview_marker'=>$readviewMarker],'photo-cleanup-worker.php');
    $bwait(fn()=>$db->execute('SELECT IS_USED_LOCK(?)',[$readviewMarker])->fetchColumn()!==null);
}finally{$db->execute('SELECT RELEASE_LOCK(?)',[$gate]);}
$captureResult=$bresult($captureChild);$cleanupResult=$bresult($collector);$concurrentManifest=$backup->manifest($concurrent);
check(in_array($concurrentOld['photo_key'],array_column($concurrentManifest['items'],'storage_key'),true)&&!in_array($concurrentNew['photo_key'],array_column($concurrentManifest['items'],'storage_key'),true),'backup snapshot and generation remain consistent with concurrent real commit');
check(is_file($bf->path($concurrentOld['photo_key']))&&$cleanupResult['protected_backup']>=1,'backup pins are visible to cleanup older RR view after capture fence releases');
$backup->copy($concurrent,true,500);$backup->verify($concurrent,true,2000,30,true);$bage();$worker->run($bu,true,100);check(!file_exists($bf->path($concurrentOld['photo_key'])),'cleanup proceeds after safe release without shortening grace');
// A worker lease predates capture; no job lock survives its owner wait.
$leaseOld=$repo->photoParent($bu,'backup_active');\Ficus\Next\PhotoCleanupPolicy::enqueue($db,$bu,'backup_active',$leaseOld['photo_key'],'superseded');$bage();
$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$bu]);$leaseBackup=\Ficus\LocalFiles::uuid();
try{$child=$bchild(['batch'=>100],'photo-cleanup-worker.php');$bwait(fn()=>$db->execute('SELECT state FROM photo_file_jobs WHERE storage_key=?',[$leaseOld['photo_key']])->fetchColumn()==='leased');$backup->capture($leaseBackup,true);}finally{$second->commit();}
$bresult($child);$bphoto('backup_active');$bage();$worker->run($bu,true,100);check(is_file($bf->path($leaseOld['photo_key'])),'backup protects file even when worker obtained lease before backup began');$backup->cancel($leaseBackup,true);
// Independent operations serialize short capture, retain independent pins.
$parallelIds=[\Ficus\LocalFiles::uuid(),\Ficus\LocalFiles::uuid()];$results=array_map($bresult,[$bchild(['action'=>'capture','id'=>$parallelIds[0]]),$bchild(['action'=>'capture','id'=>$parallelIds[1]])]);
check(array_column($results,'items')===[10,10],'backup concurrent operations retain two complete independent manifests');foreach($parallelIds as $id)$backup->cancel($id,true);
// Kill after immutable destination publish, before copied_at acknowledgement.
$copyCrash=\Ficus\LocalFiles::uuid();$backup->capture($copyCrash,true);$copyItems=$backup->manifest($copyCrash)['items'];$copyBarrier='backup_copy_'.$database;
$db->execute("CREATE TRIGGER backup_copy_pause BEFORE UPDATE ON photo_backup_items FOR EACH ROW BEGIN DO GET_LOCK('$copyBarrier',0); DO SLEEP(4); END");$child=$bchild(['action'=>'copy','id'=>$copyCrash]);
try{$bwait(fn()=>$db->execute('SELECT IS_USED_LOCK(?)',[$copyBarrier])->fetchColumn()!==null);$bkill($child);}finally{$db->execute('DROP TRIGGER backup_copy_pause');}
check(is_file($bfDestination->generation($copyCrash)->path($copyItems[0]['storage_key']))&&$db->execute('SELECT state FROM photo_backups WHERE id=?',[$copyCrash])->fetchColumn()==='ready','backup copy crash leaves immutable bytes and active pins');
$backup->copy($copyCrash,true,500);$backup->verify($copyCrash,true,2000,30,true);check(true,'backup copy resumes by rechecking bytes after crash before SQL acknowledgement');
// Manifest/pins rollback after capture process dies before seal.
$captureCrash=\Ficus\LocalFiles::uuid();$captureBarrier='backup_capture_'.$database;
$db->execute("CREATE TRIGGER backup_seal_pause BEFORE UPDATE ON photo_backups FOR EACH ROW BEGIN IF NEW.state='ready' THEN DO GET_LOCK('$captureBarrier',0); DO SLEEP(4); END IF; END");$child=$bchild(['action'=>'capture','id'=>$captureCrash]);
try{$bwait(fn()=>$db->execute('SELECT IS_USED_LOCK(?)',[$captureBarrier])->fetchColumn()!==null);$bkill($child);}finally{$db->execute('DROP TRIGGER backup_seal_pause');}
check((int)$db->execute('SELECT COUNT(*) FROM photo_backup_items WHERE backup_id=?',[$captureCrash])->fetchColumn()===0&&$db->execute('SELECT state FROM photo_backups WHERE id=?',[$captureCrash])->fetchColumn()==='capturing','backup capture crash rolls SQL snapshot manifest and all pins back together');$backup->capture($captureCrash,true);$backup->cancel($captureCrash,true);
// Finalization and capture use the same short fence, with no inverse owner locks.
$domain=new \Ficus\Next\PlantDomainService($db,$repo,new \Ficus\Next\DomainMutations($db,$authSessions),$config,new \Ficus\Next\DomainConfig());$drafts=new \Ficus\Next\PhotoDrafts($db,$authSessions,new \Ficus\Next\DomainMutations($db,$authSessions),$domain,$tickets);
$finalDraft=$drafts->create($bs,$bk(),['name'=>'Synthetic backup finalizer race'])['data']['plant']['id'];$drafts->cancel($bs,$bk(),$finalDraft);$db->execute('UPDATE plants SET draft_cleanup_safe_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE id=?',[$finalDraft]);$finalBackup=\Ficus\LocalFiles::uuid();
\Ficus\Next\PhotoBackupProtection::fence($db,function()use(&$captureChild,&$finalChild,$bchild,$finalBackup){$captureChild=$bchild(['action'=>'capture','id'=>$finalBackup]);$finalChild=$bchild(['operation'=>'finalize'],'photo-lifecycle-worker.php');usleep(100000);});
$bresult($captureChild);$bresult($finalChild);check($repo->photoParent($bu,$finalDraft)['draft_finalized_at']!==null&&$backup->manifest($finalBackup)['header']['state']==='ready','backup and draft finalization complete concurrently without inverse locks');$backup->cancel($finalBackup,true);
require __DIR__.'/photo-backup-inventory.php';
require __DIR__.'/photo-backup-performance.php';
