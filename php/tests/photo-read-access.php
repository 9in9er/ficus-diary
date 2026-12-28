<?php
declare(strict_types=1);
use Ficus\Next\{HttpError,PhotoReads,PhotoReferences};

$rp=$rget('read_probe');
$active=$readDescriptor('read_probe');
$readCurrent=fn(string $sid,string $etag='')=>$readService->open($sid,...[...$active,$readFiles,null,$etag]);
$opened=$readCurrent($rs);$etag=$opened['headers']['ETag'];fclose($opened['stream']);
check($readCurrent($rs,$etag)['status']===304,'authorized matching validator returns 304');
check($readCurrent($rs,'W/'.$etag)['status']===304,'weak validator revalidates');
check($readCurrent($rs,'*')['status']===304,'wildcard revalidates an existing authorized photo');
$changed=$readCurrent($rs,'"different"');check($changed['status']===200,'different validator returns 200');fclose($changed['stream']);
rejects(fn()=>$readService->open($rs,'read_probe','original',0,$readFiles),'stale generation denied',404);
rejects(fn()=>$readService->open($rs,'read_probe','invalid',1,$readFiles),'invalid variant denied',422);
rejects(fn()=>$readService->open($rs,'../outside','original',1,$readFiles),'traversal rejected',422);
$staging=$db->execute('SELECT upload_key FROM photo_uploads WHERE id=?',[$readTicket['uploadId']])->fetchColumn();
rejects(fn()=>$readFiles->openRead($staging),'private stream helper refuses staging namespace');
rejects(fn()=>$readService->open($rs,$draftForRead,'original',0,$readFiles),'unpublished draft cannot be read',404);
rejects(fn()=>$readCurrent($otherSession['token'],$etag),'foreign session cannot receive 304',404);
$another=$authSessions->issue('read_owner');
check($readCurrent($another['token'],$etag)['status']===304,'current same-owner session can revalidate stable identity');
$db->execute('UPDATE sessions SET auth_version=auth_version+1 WHERE token_hash=?',[\Ficus\Next\Tokens::digest($another['token'])]);
rejects(fn()=>$readCurrent($another['token'],$etag),'changed auth version cannot revalidate',401);
$filePath=$readFiles->path($rp['photo_key']);$held=$filePath.'.synthetic-hold';rename($filePath,$held);
try{
    rejects(fn()=>$readCurrent($rs,$etag),'matching validator cannot hide missing file',404);
    try{$readCurrent($rs);}catch(HttpError $e){check($e->errorCode==='photo_file_unavailable'&&$e->getPrevious()===null,'file error excludes internal exception and absolute path');}
}finally{rename($held,$filePath);}
$bytes=file_get_contents($filePath);file_put_contents($filePath,'invalid synthetic header');
try{rejects(fn()=>$readCurrent($rs,$etag),'matching validator cannot hide invalid stored file',404);}finally{file_put_contents($filePath,$bytes);}
require __DIR__.'/photo-read-symlinks.php';
foreach(['trash'=>"deleted_at='2026-01-01'",'wishlist'=>'is_wishlisted=1','sold'=>"sold_at='2026-01-01'"] as $state=>$assignment){
    $db->execute('UPDATE plants SET '.$assignment.' WHERE user_id=? AND id=?',['read_owner','read_probe']);
    $stream=$readCurrent($rs);check(is_resource($stream['stream']),'published '.$state.' retains access to current local photo');fclose($stream['stream']);
    $db->execute('UPDATE plants SET deleted_at=NULL,is_wishlisted=0,sold_at=NULL WHERE user_id=? AND id=?',['read_owner','read_probe']);
}
$legacy='http://legacy.example.invalid/unchanged';$db->execute('UPDATE plants SET external_photo_url=? WHERE id=?',[$legacy,$externalId]);
check($rget($externalId)['external_photo_url']===$legacy,'legacy external reference remains unchanged');
rejects(fn()=>$readService->open($rs,$externalId,'original',1,$readFiles),'external reference cannot be streamed locally',404);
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
rejects(fn()=>$readCurrent($rs,$etag),'blocked account cannot revalidate',401);
rejects(fn()=>$references->detach($rs,$rk(),'read_probe',2,1),'blocked account cannot change photo references',401);
$db->execute("UPDATE users SET status='active' WHERE id='read_owner'");$authSessions->revoke($rs);
rejects(fn()=>$readCurrent($rs,$etag),'revoked session cannot revalidate',401);
