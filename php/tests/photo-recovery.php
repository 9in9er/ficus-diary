<?php
declare(strict_types=1);
function photoChild(array $job):array{
    global $database,$security,$root;
    $job+=['database'=>$database,'key'=>base64_encode($security->key),'root'=>$root];
    $cmd=[PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/photo-worker.php'];
    $child=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($child))throw new RuntimeException('Photo worker unavailable');
    fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);return [$child,$pipes];
}
function photoResult(array $child):array{
    [$process,$pipes]=$child;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($process)!==0||$err!=='')throw new RuntimeException('Photo worker failed');
    return json_decode($out,true,32,JSON_THROW_ON_ERROR);
}
// Two real PHP/MySQL connections wait behind the same owner fence.
$repo->create('photo_commit','race_probe','Synthetic concurrent replace');$a=$make('race_probe');$b=$make('race_probe');
$job=['action'=>'prepare','sid'=>$commitSid,'plant'=>'race_probe','uploadId'=>$a];
$children=[photoChild($job),photoChild($job)];$results=array_map('photoResult',$children);
check(array_column($results,'status')===[200,200]&&$row($a)['state']==='prepared','concurrent prepare of one ticket reuses a single version pair');
$prepare('race_probe',$b);
$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute(['photo_commit']);
$children=[];
try{
    foreach([$a,$b] as $ticket)$children[]=photoChild(['action'=>'commit','sid'=>$commitSid,'plant'=>'race_probe','uploadId'=>$ticket,'revision'=>1,'requestKey'=>$key()]);
    usleep(300000);
}finally{$second->commit();}
$results=array_map('photoResult',$children);$statuses=array_column($results,'status');sort($statuses);
check($statuses===[200,409]&&$repo->get('photo_commit','race_probe')['photo_generation']===1,'concurrent tickets publish exactly one generation');
$winner=$row($a)['state']==='committed'?$a:$b;$loser=$winner===$a?$b:$a;
$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$loser]);
$job=['action'=>'commit','sid'=>$commitSid,'plant'=>'race_probe','uploadId'=>$winner,'revision'=>1,'requestKey'=>$key()];
$children=[photoChild($job),photoChild($job)];$results=array_map('photoResult',$children);
check(array_column($results,'status')===[200,200]&&$results[0]['data']===$results[1]['data']&&$repo->get('photo_commit','race_probe')['revision']===2,'concurrent same-ticket replay returns receipt without republishing');
// Kill the process while its transaction sleeps after both immutable writes.
$repo->create('photo_commit','crash_probe','Synthetic interrupted preparation');$crash=$make('crash_probe');$ck=$stableKeys('crash_probe',$crash);
$db->execute("CREATE TRIGGER photo_crash_pause BEFORE UPDATE ON photo_uploads FOR EACH ROW DO SLEEP(4)");
$child=photoChild(['action'=>'prepare','sid'=>$commitSid,'plant'=>'crash_probe','uploadId'=>$crash]);
try{
    $deadline=microtime(true)+8;$ready=false;
    do{clearstatcache();$ready=is_file($files->path($ck['photoKey']))&&is_file($files->path($ck['photoThumbKey']));if(!$ready)usleep(30000);}while(!$ready&&microtime(true)<$deadline);
    if(!$ready)throw new RuntimeException('Crash injection point not reached');
    proc_terminate($child[0]);foreach([1,2] as $pipe)fclose($child[1][$pipe]);proc_close($child[0]);
}finally{$db->execute('DROP TRIGGER photo_crash_pause');}
check($row($crash)['state']==='uploaded'&&$repo->get('photo_commit','crash_probe')['photo_key']===null,'process interruption rolls back SQL while retaining private files');
$ch=hash_file('sha256',$files->path($ck['photoKey']));
check(photoResult(photoChild(['action'=>'prepare','sid'=>$commitSid,'plant'=>'crash_probe','uploadId'=>$crash]))['status']===200,'new PHP process prepares interrupted ticket');
$commit('crash_probe',$crash,1,$key());
check(hash_file('sha256',$files->path($ck['photoKey']))===$ch&&$repo->get('photo_commit','crash_probe')['photo_key']===$ck['photoKey'],'fresh process resumes interrupted prepare and commits same immutable files');
