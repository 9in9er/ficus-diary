<?php
declare(strict_types=1);
use Ficus\Next\{HttpError,PhotoReads,PhotoReferences};

$active=$signedRead('read_probe');$activeToken=$tokenOf($active);$rp=$rget('read_probe');$signedKey=hash_hmac('sha256','sql-photo-v1',str_repeat('x',32),true);
$mint=function(array $overrides=[],?Closure $clock=null)use($signedKey,$rs,$rp):string{
    $claims=['uid'=>'read_owner','plantId'=>'read_probe','key'=>$rp['photo_key'],'variant'=>'original','photoGeneration'=>(int)$rp['photo_generation'],'session'=>hash('sha256',$rs)];
    $url=(new \Ficus\SignedLinks($signedKey,'https://localhost',$clock))->issue('read',array_replace($claims,$overrides),600);return substr($url,strpos($url,'token=')+6);
};
rejects(fn()=>$readService->open($rs,$activeToken.'x',$readFiles),'tampered read signature rejected',403);
rejects(fn()=>$readService->open($rs,$mint([],fn()=>time()-601),$readFiles),'expired read capability rejected',403);
rejects(fn()=>$readService->open($rs,$mint(['photoGeneration'=>0]),$readFiles),'stale generation in signed read denied',404);
rejects(fn()=>$readService->open($rs,$mint(['key'=>$rp['photo_thumb_key']]),$readFiles),'signed original cannot substitute thumbnail key',404);
rejects(fn()=>$readService->open($rs,$mint(['variant'=>'thumbnail']),$readFiles),'signed thumbnail cannot substitute original key',404);
rejects(fn()=>$readService->open($rs,$mint(['variant'=>'anything']),$readFiles),'signed invalid variant rejected',403);
rejects(fn()=>$readService->open($rs,$mint(['key'=>'../../outside.webp']),$readFiles),'signed traversal key rejected',403);
$staging=$db->execute('SELECT upload_key FROM photo_uploads WHERE id=?',[$readTicket['uploadId']])->fetchColumn();
rejects(fn()=>$readFiles->openRead($staging),'private stream helper also refuses staging namespace');
rejects(fn()=>$readService->open($rs,$mint(['key'=>$staging]),$readFiles),'read capability cannot access staging',403);
$draftKey=$db->execute('SELECT prepared_key FROM photo_uploads WHERE id=?',[$draftPrepared['uploadId']])->fetchColumn();
rejects(fn()=>$readService->open($rs,$mint(['plantId'=>$draftForRead,'key'=>$draftKey,'photoGeneration'=>0]),$readFiles),'signed prepared unpublished file cannot be opened',404);
$production=(new \Ficus\SignedLinks(str_repeat('x',32),'https://localhost'))->issue('read',['uid'=>'read_owner','plantId'=>'read_probe','key'=>$rp['photo_key']],600);
rejects(fn()=>$readService->open($rs,substr($production,strpos($production,'token=')+6),$readFiles),'Firebase capability cannot cross SQL signature domain',403);
rejects(fn()=>$readService->open($rs,$readTicket['token'],$readFiles),'upload capability cannot become read capability',403);
rejects(fn()=>$readService->open($otherSession['token'],$activeToken,$readFiles),'foreign session cannot use another owner read capability',403);
$anotherReadSession=$authSessions->issue('read_owner');
rejects(fn()=>$readService->open($anotherReadSession['token'],$activeToken,$readFiles),'read capability is tied to exact issuing session',403);
$filePath=$readFiles->path($rp['photo_key']);$held=$filePath.'.synthetic-hold';rename($filePath,$held);
try{
    $missing=$signedRead('read_probe');
    rejects(fn()=>$readService->open($rs,$tokenOf($missing),$readFiles),'missing file returns controlled error',404);
    try{$readService->open($rs,$tokenOf($missing),$readFiles);}catch(HttpError $e){check($e->errorCode==='photo_file_unavailable'&&$e->getPrevious()===null,'file error excludes internal exception and absolute path');}
}finally{rename($held,$filePath);}
$bytes=file_get_contents($filePath);file_put_contents($filePath,'invalid synthetic header');
try{rejects(fn()=>$readService->open($rs,$activeToken,$readFiles),'invalid stored file header rejected without decoding',404);}finally{file_put_contents($filePath,$bytes);}

require __DIR__.'/photo-read-symlinks.php';

foreach(['trash'=>"deleted_at='2026-01-01'",'wishlist'=>'is_wishlisted=1','sold'=>"sold_at='2026-01-01'"] as $state=>$assignment){
    $db->execute('UPDATE plants SET '.$assignment.' WHERE user_id=? AND id=?',['read_owner','read_probe']);
    $link=$signedRead('read_probe');$stream=$readService->open($rs,$tokenOf($link),$readFiles);check(is_resource($stream['stream']),'published '.$state.' retains access to current local photo');fclose($stream['stream']);
    $db->execute('UPDATE plants SET deleted_at=NULL,is_wishlisted=0,sold_at=NULL WHERE user_id=? AND id=?',['read_owner','read_probe']);
}
// Published migration fixtures can be served without ticket manifests or reprocessing.
$probeBytes=file_get_contents($readFiles->path($rp['photo_key']));$probeThumb=file_get_contents($readFiles->path($rp['photo_thumb_key']));$bench=[];
for($i=0;$i<30;$i++){
    $id='batch_photo_'.$i;$plainRead($id);$prefix=\Ficus\LocalFiles::prefix('read_owner',$id).'photos/';$original=$prefix.\Ficus\LocalFiles::uuid().'.webp';$thumb=$prefix.\Ficus\LocalFiles::uuid().'.webp';
    $readFiles->accept($original,$probeBytes,strlen($probeBytes));$readFiles->accept($thumb,$probeThumb,strlen($probeThumb));
    $db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,photo_generation=1 WHERE user_id=? AND id=?',[$original,$thumb,'read_owner',$id]);$bench[]=['plantId'=>$id,'variant'=>$i%2?'thumbnail':'original','photoGeneration'=>1];
}
foreach([1,10,30] as $n){
    $before=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];$start=microtime(true);$batch=$readService->batch($rs,array_slice($bench,0,$n))['data'];$ms=round((microtime(true)-$start)*1000,3);
    $after=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    check(count($batch['items'])===$n&&array_unique(array_column($batch['items'],'state'))===['local']&&$after-$before===2,'batch '.$n.' uses two fixed SQL selects without N+1');
    echo 'PHOTO_BATCH_BENCH '.json_encode(['items'=>$n,'selects'=>$after-$before,'ms'=>$ms])."\n";
}
$mixed=$readService->batch($rs,[$bench[0],$bench[0],['plantId'=>'reference_probe','variant'=>'original','photoGeneration'=>(int)$rget('reference_probe')['photo_generation']],['plantId'=>$externalId,'variant'=>'thumbnail','photoGeneration'=>1],['plantId'=>'missing_photo','variant'=>'original','photoGeneration'=>0],['plantId'=>'photo_probe','variant'=>'original','photoGeneration'=>0],['plantId'=>$draftForRead,'variant'=>'original','photoGeneration'=>0],['plantId'=>'read_probe','variant'=>'original','photoGeneration'=>0]])['data'];
check(array_column($mixed['items'],'state')===['local','local','none','external','unavailable','unavailable','unavailable','stale_generation'],'batch preserves valid results with duplicate none external foreign missing draft and stale items');
check($mixed['owner']==='read_owner'&&$mixed['items'][0]['key']===$mixed['items'][1]['key']&&$mixed['items'][0]['photoGeneration']===1,'batch cache identity includes owner key variant and generation');
rejects(fn()=>$readService->batch($rs,array_fill(0,31,$bench[0])),'batch maximum is thirty input items including duplicates',422);
rejects(fn()=>$readService->batch($rs,[]),'empty batch rejected',422);
rejects(fn()=>$readService->batch($rs,[['plantId'=>'read_probe','variant'=>'original','photoGeneration'=>1,'key'=>$rp['photo_key']]]),'read request cannot choose arbitrary file key',422);
rejects(fn()=>$readService->signed($rs,'read_probe','thumbnail',0),'single read detects stale requested generation',409);
rejects(fn()=>$readService->signed($otherSession['token'],'read_probe','original',1),'single signed read foreign owner isolated',404);
$legacy='http://legacy.example.invalid/unchanged';$db->execute('UPDATE plants SET external_photo_url=? WHERE id=?',[$legacy,$externalId]);
check($readService->signed($rs,$externalId,'original',1)['data']['photo']===$legacy&&$rget($externalId)['external_photo_url']===$legacy,'legacy nonconforming external reference is not rewritten or deleted');
rejects(fn()=>PhotoReferences::externalUrl($legacy),'same legacy URL is rejected for a new mutation',422);

// Parallel replacement and detach contend on the existing owner/parent fences.
$plainRead('reference_race');$rt=$localRead('reference_race');$commitRead('reference_race',$rt);$savedRoot=$root;$root=$readRoot;
$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute(['read_owner']);$children=[];
try{
    foreach(['external','detach'] as $action)$children[]=photoChild(['action'=>$action,'sid'=>$rs,'plant'=>'reference_race','requestKey'=>$rk(),'revision'=>2,'generation'=>1,'url'=>'https://example.invalid/synthetic.webp']);
    usleep(300000);
}finally{$second->commit();}
$results=array_map('photoResult',$children);$statuses=array_column($results,'status');sort($statuses);$root=$savedRoot;
check($statuses===[200,409]&&$rget('reference_race')['photo_generation']===2,'concurrent external replacement and detach publish one generation');
check((int)$db->execute("SELECT COUNT(*) FROM photo_file_jobs WHERE user_id='read_owner' AND plant_id='reference_race'")->fetchColumn()===3,'concurrent mutation records exactly staging plus old original and thumbnail jobs');
$db->execute("UPDATE users SET status='blocked' WHERE id='read_owner'");
rejects(fn()=>$readService->open($rs,$activeToken,$readFiles),'blocked account revokes issued read capability',401);
rejects(fn()=>$references->detach($rs,$rk(),'read_probe',2,1),'blocked account cannot change photo references',401);
$db->execute("UPDATE users SET status='active' WHERE id='read_owner'");$authSessions->revoke($rs);
rejects(fn()=>$readService->open($rs,$activeToken,$readFiles),'revoked session revokes issued read capability',401);
rejects(fn()=>$readService->batch($rs,[$bench[0]]),'revoked session cannot obtain new batch links',401);
