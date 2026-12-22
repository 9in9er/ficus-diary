<?php
declare(strict_types=1);
$repo->create($cu,'cleanup_race','Synthetic concurrent photo operations');
$raceFirst=$cphoto('cleanup_race');$raceOld=$cget('cleanup_race');
$r=$ct->issue($cs,$ck(),'cleanup_race',['size'=>strlen($cbytes)],(int)$raceOld['revision'])['data'];
$ct->upload($cs,substr($r['url'],strpos($r['url'],'token=')+6),$cbytes,$cf);$ct->prepare($cs,'cleanup_race',$r['uploadId'],$cf);
// Wrong old jobs cannot bypass a fresh replacement deadline.
$wrong=$cjob('cleanup_race',$raceOld['photo_key']);$cage();
$ct->commit($cs,$ck(),'cleanup_race',$r['uploadId'],(int)$raceOld['revision'],$cf);
check($cstate($wrong)['created_at']>$raceOld['created_at']&&$cleanup->run($cu)['grace']>=2&&is_file($cf->path($raceOld['photo_key'])),'cleanup duplicate erroneous job restarts grace at actual replacement');
$raceNow=$cget('cleanup_race');$next=$ct->issue($cs,$ck(),'cleanup_race',['size'=>strlen($cbytes)],(int)$raceNow['revision'])['data'];
$ct->upload($cs,substr($next['url'],strpos($next['url'],'token=')+6),$cbytes,$cf);$ct->prepare($cs,'cleanup_race',$next['uploadId'],$cf);$cage();
$cactor=function(array $job)use($database,$security,$cr):array{
    $job+=['database'=>$database,'key'=>base64_encode($security->key),'root'=>$cr];
    $process=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/photo-worker.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Photo concurrency child unavailable');fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);return [$process,$pipes];
};
$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$cu]);
try{
    $reader=$cactor(['action'=>'read','sid'=>$cs,'plant'=>'cleanup_race','generation'=>(int)$raceNow['photo_generation']]);
    $writer=$cactor(['action'=>'commit','sid'=>$cs,'plant'=>'cleanup_race','uploadId'=>$next['uploadId'],'revision'=>(int)$raceNow['revision'],'requestKey'=>$ck()]);
    $collector=$cchild(30);usleep(150000);
}finally{$second->commit();}
$readResult=$cresult($reader);$writeResult=$cresult($writer);$collectResult=$cresult($collector);
check(in_array($readResult['status'],[200,404,409],true)&&$writeResult['status']===200&&$collectResult['deleted']>=2,'cleanup runs concurrently with real photo read and commit without deadlock');
$latest=$cget('cleanup_race');check($latest['photo_generation']===(int)$raceNow['photo_generation']+1&&is_file($cf->path($latest['photo_key']))&&is_file($cf->path($latest['photo_thumb_key'])),'cleanup concurrent operations retain the newly committed current pair');
