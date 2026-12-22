<?php
declare(strict_types=1);
use Ficus\LocalFiles;
$cchild=function(int $batch=1,?string $owner='cleanup_owner',?int $marker=null,int $seconds=10)use($database,$cr):array{
    $child=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/photo-cleanup-worker.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($child)) throw new RuntimeException('Cleanup subprocess unavailable');
    fwrite($pipes[0],json_encode(['database'=>$database,'root'=>$cr,'owner'=>$owner,'batch'=>$batch,'seconds'=>$seconds]+($marker===null?[]:['marker'=>$marker]),JSON_THROW_ON_ERROR));fclose($pipes[0]);return [$child,$pipes];
};
$cresult=function(array $child,bool $expectSuccess=true):array{
    [$process,$pipes]=$child;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    $code=proc_close($process);if (($expectSuccess&&$code!==0)||$err!=='') throw new RuntimeException('Cleanup child failed');
    return json_decode($out,true,32,JSON_THROW_ON_ERROR);
};
$ckill=function(array $child):void{proc_terminate($child[0]);foreach([1,2] as $i)fclose($child[1][$i]);proc_close($child[0]);};
$cwait=function(callable $condition):void{$end=microtime(true)+8;do{clearstatcache();if($condition())return;usleep(20000);}while(microtime(true)<$end);throw new RuntimeException('Cleanup barrier not reached');};
// Freeze previous protected jobs out of the runnable queue without altering receipts.
$db->execute("UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE user_id=? AND state='pending'",[$cu]);
$repo->create($cu,'cleanup_fault','Synthetic interruptions');
$due=function(string $key)use($cjob,$db):int{$id=$cjob('cleanup_fault',$key);$db->execute('UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY,next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$id]);return $id;};
$key=$cfile('cleanup_fault');$j=$due($key);
$children=[$cchild(),$cchild()];$results=array_map($cresult,$children);
check(array_sum(array_column($results,'deleted'))===1&&$cstate($j)['state']==='done','concurrent cleanup workers delete and acknowledge once');
// SQL acknowledgement fails after real unlink. Retry must classify missing safely.
$key=$cfile('cleanup_fault');$j=$due($key);
$db->execute("CREATE TRIGGER cleanup_ack_fail BEFORE UPDATE ON photo_file_jobs FOR EACH ROW BEGIN IF NEW.state='done' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic acknowledgement failure'; END IF; END");
try {$r=$cleanup->run($cu,true,1);} finally {$db->execute('DROP TRIGGER cleanup_ack_fail');}
check($r['retry']===1&&!file_exists($cf->path($key))&&$cstate($j)['state']==='pending'&&$cstate($j)['last_error']==='sql_unavailable','cleanup SQL rollback after unlink leaves a bounded retry');
$db->execute('UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);
check($cleanup->run($cu,true,1)['missing']===1&&$cstate($j)['state']==='done','cleanup safely acknowledges missing file after SQL rollback');
// Kill before unlink, while blocked on the filesystem lock (claim already committed).
$key=$cfile('cleanup_fault');$j=$due($key);$child=null;
$cf->locked($cu,'cleanup_fault',function()use(&$child,$cchild,$cwait,$cstate,$j,$ckill){
    $child=$cchild();$cwait(fn()=>$cstate($j)['state']==='leased');$ckill($child);
});
check(is_file($cf->path($key))&&$cstate($j)['state']==='leased','cleanup process killed before unlink leaves file and recoverable lease');
$db->execute('UPDATE photo_file_jobs SET lease_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);
check($cleanup->run($cu,true,1)['deleted']===1&&$cstate($j)['state']==='done','cleanup reclaims expired lease after process interruption');
// Kill after unlink but before acknowledgement, held by a real MySQL trigger barrier.
$key=$cfile('cleanup_fault');$j=$due($key);
$db->execute("CREATE TRIGGER cleanup_ack_pause BEFORE UPDATE ON photo_file_jobs FOR EACH ROW BEGIN IF NEW.state='done' THEN DO SLEEP(4); END IF; END");
$child=$cchild();
try {$cwait(fn()=>!file_exists($cf->path($key)));$ckill($child);} finally {$db->execute('DROP TRIGGER cleanup_ack_pause');}
check($cstate($j)['state']==='leased'&&!file_exists($cf->path($key)),'cleanup process killed after unlink rolls SQL acknowledgement back');
$db->execute('UPDATE photo_file_jobs SET lease_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);
check($cleanup->run($cu,true,1)['missing']===1&&$cstate($j)['state']==='done','cleanup replays missing unlink after crash without changing references');
// Real connection loss on both sides of unlink; no server or shared connection is stopped.
$db->execute('CREATE TABLE cleanup_test_connections(id INT PRIMARY KEY,connection_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
foreach(['before','after'] as $point){
    $key=$cfile('cleanup_fault');$j=$due($key);$marker=$point==='before'?1:2;$child=null;
    $connection=fn()=>$db->execute('SELECT connection_id FROM cleanup_test_connections WHERE id=?',[$marker])->fetchColumn();
    if($point==='before'){
        $cf->locked($cu,'cleanup_fault',function()use(&$child,$cchild,$cwait,$cstate,$j,$connection,$second,$marker){
            $child=$cchild(1,'cleanup_owner',$marker);$cwait(fn()=>$cstate($j)['state']==='leased'&&$connection()!==false);$second->exec('KILL CONNECTION '.(int)$connection());
        });
    }else{
        $db->execute("CREATE TRIGGER cleanup_disconnect_pause BEFORE UPDATE ON photo_file_jobs FOR EACH ROW BEGIN IF NEW.state='done' THEN DO SLEEP(4); END IF; END");
        try{$child=$cchild(1,'cleanup_owner',$marker);$cwait(fn()=>!file_exists($cf->path($key)));$second->exec('KILL CONNECTION '.(int)$connection());}
        finally{$db->execute('DROP TRIGGER cleanup_disconnect_pause');}
    }
    $r=$cresult($child,false);check(isset($r['error'])&&$cstate($j)['state']==='leased'&&is_file($cf->path($key))===($point==='before'),'cleanup actual SQL disconnect '.$point.' unlink leaves recoverable lease and correct bytes');
    $db->execute('UPDATE photo_file_jobs SET lease_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);
    check($cleanup->run($cu,true,1)[$point==='before'?'deleted':'missing']===1,'cleanup resumes after actual SQL disconnect '.$point.' unlink');
}
// SQL owner fence failure occurs before unlink and never retains the claim lock.
$key=$cfile('cleanup_fault');$j=$due($key);
$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$cu]);
try {$r=$cresult($cchild());}finally{$second->rollBack();}
check($r['retry']===1&&is_file($cf->path($key))&&$cstate($j)['state']==='pending','cleanup SQL lock timeout before unlink retains bytes');
// Exhaustion is bounded, including crashes on the last allowed attempt.
$db->execute('UPDATE photo_file_jobs SET state=\'leased\',attempts=5,lease_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);
check($cleanup->run($cu,true,1)['diagnostic']===1&&$cstate($j)['last_error']==='attempts_exhausted'&&is_file($cf->path($key)),'cleanup exhausted lease recovery becomes manual diagnostic');
// Regular-file type checks; no recursive removal, neighbouring bytes survive.
$key=$cfile('cleanup_fault');$path=$cf->path($key);unlink($path);mkdir($path,0700);$j=$due($key);
check($cleanup->run($cu,true,1)['diagnostic']===1&&is_dir($path),'cleanup rejects directory object without recursion');rmdir($path);
// Transient filesystem failure retries with backoff; no bytes are acknowledged.
$key=$cfile('cleanup_fault');$j=$due($key);$path=$cf->path($key);
if(PHP_OS_FAMILY==='Windows'){
    $command='$f=[IO.File]::Open(\''.str_replace("'","''",$path)."',[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::None); [Console]::WriteLine('ready'); [Threading.Thread]::Sleep(15000); ".'$f.Dispose()';
    $p=proc_open(['powershell','-NoProfile','-NonInteractive','-Command',$command],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('File sharing fixture unavailable');fclose($pipes[0]);
    try {if(trim(fgets($pipes[1]))!=='ready')throw new RuntimeException('File sharing barrier unavailable');$r=$cleanup->run($cu,true,1);}
    finally{proc_terminate($p);fclose($pipes[1]);fclose($pipes[2]);proc_close($p);}
}else{
    chmod(dirname($path),0500);try{$r=$cleanup->run($cu,true,1);}finally{chmod(dirname($path),0700);}
}
check($r['retry']===1&&$cstate($j)['state']==='pending'&&is_file($path),'cleanup unavailable file retries with backoff and preserves bytes');
$db->execute('UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);
check($cleanup->run($cu,true,1)['deleted']===1,'cleanup unavailable file succeeds after access returns');
$key=$cfile('cleanup_fault');$j=$due($key);$start=microtime(true);$r=null;
$cf->locked($cu,'cleanup_fault',function()use(&$r,$cchild,$cresult){$r=$cresult($cchild(1,'cleanup_owner',null,1));});
check($r['retry']===1&&microtime(true)-$start<3&&is_file($cf->path($key)),'cleanup run deadline bounds filesystem lock wait');
$db->execute('UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$j]);$cleanup->run($cu,true,1);
// Partial files are exact registered keys, not a directory scan.
$base=$cfile('cleanup_fault');$part=$base.'.'.bin2hex(random_bytes(12)).'.part';file_put_contents($cf->path($base).substr($part,strlen($base)),'synthetic partial');$j=$due($part);
check($cleanup->run($cu,true,1)['deleted']===1&&is_file($cf->path($base)),'cleanup exact registered partial leaves base and neighbours intact');
// File link and directory junction/symlink fixtures target only a synthetic sibling.
$key=$cfile('cleanup_fault');$path=$cf->path($key);$held=$path.'.hold';rename($path,$held);$linked=@symlink($held,$path);
if ($linked) {
    $j=$due($key);check($cleanup->run($cu,true,1)['diagnostic']===1&&is_file($held),'cleanup file symlink rejected without following target');unlink($path);
} elseif (PHP_OS_FAMILY!=='Windows') throw new RuntimeException('Required cleanup file symlink fixture unavailable');
else echo "CLEANUP_SYMLINK file symlink unavailable on Windows; mandatory Linux gate remains\n";
rename($held,$path);
$directory=dirname($path);$hold=$directory.'.hold';rename($directory,$hold);$outside=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-outside-'.bin2hex(random_bytes(8));mkdir($outside,0700);file_put_contents($outside.DIRECTORY_SEPARATOR.basename($path),'synthetic outside');
$linked=false;
try {
    if (PHP_OS_FAMILY==='Windows') {
        $command="New-Item -ItemType Junction -Path '".str_replace("'","''",$directory)."' -Target '".str_replace("'","''",$outside)."' -ErrorAction Stop | Out-Null";
        $p=proc_open(['powershell','-NoProfile','-NonInteractive','-Command',$command],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Cleanup junction unavailable');fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$linked=proc_close($p)===0;
    }else $linked=symlink($outside,$directory);
    if (!$linked)throw new RuntimeException('Required cleanup directory link unavailable');
    $probe=LocalFiles::prefix($cu,'cleanup_fault').'photos/'.LocalFiles::uuid().'.webp';$j=$due($probe);
    check($cleanup->run($cu,true,1)['diagnostic']===1&&file_get_contents($outside.DIRECTORY_SEPARATOR.basename($path))==='synthetic outside','cleanup rejects directory junction or symlink escape');
} finally {if($linked){if(PHP_OS_FAMILY==='Windows')rmdir($directory);else unlink($directory);}rename($hold,$directory);}
