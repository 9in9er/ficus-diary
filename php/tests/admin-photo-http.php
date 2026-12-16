<?php
declare(strict_types=1);

require_once __DIR__.'/auth-cli.php';
$managed='http_photo_owner';
$db->execute('DELETE FROM rate_buckets WHERE bucket_hash=?',[$security->bucket('domain-write:'.$managed)]);
$managedTicket=$call('POST','/api/v1/plants/'.$incompleteId.'/photo-uploads',['size'=>strlen($source)],
    ['Idempotency-Key: '.$photoKey(),'If-Match: '.$done['body']['data']['plant']['revision']]);
check($managedTicket['status']===200,'HTTP management fixture has active reservation');
$managedUrl=$managedTicket['body']['data']['url'];
$result=cliAuth(['account-usage','--uid='.$managed],$photoEnv);
$managedUsage=json_decode($result['out'],true,32,JSON_THROW_ON_ERROR);
check($result['exit']===0&&$managedUsage['usage']['wishlist']>=1&&$managedUsage['usage']['plants']>=1
    &&$managedUsage['usage']['original_bytes']>0&&$managedUsage['usage']['thumbnail_bytes']>0
    &&$managedUsage['usage']['reserved_upload_bytes']>=strlen($source)&&$managedUsage['photo_cleanup']['total']>0,
    'CLI aggregates published collection, actual photos, active reservations and cleanup jobs');
$otherUsage=cliAuth(['account-usage','--uid=domain_other'],$photoEnv);
$otherCounters=json_decode($otherUsage['out'],true,32,JSON_THROW_ON_ERROR)['usage'];
check($otherUsage['exit']===0&&$otherCounters['photo_bytes']!==$managedUsage['usage']['photo_bytes']&&$otherCounters['reserved_upload_bytes']===0,
    'CLI usage is scoped to the selected owner');

$second->beginTransaction();
try {
    $lock=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
    $lock->execute([$managed]);
    $plantUpdate=startAuthCli(['set-quotas','--uid='.$managed,'--plant-limit=1'],$photoEnv);
    $uploadUpdate=startAuthCli(['set-quotas','--uid='.$managed,'--upload-hourly=1'],$photoEnv);
    usleep(150000);
}finally{$second->commit();}
check(finishAuthCli($plantUpdate)['exit']===0&&finishAuthCli($uploadUpdate)['exit']===0,'concurrent CLI quota patches serialize on owner');
$afterQuota=json_decode(cliAuth(['account-usage','--uid='.$managed],$photoEnv)['out'],true,32,JSON_THROW_ON_ERROR);
check($afterQuota['quotas']['plant_limit']===1&&$afterQuota['quotas']['upload_hourly']===1&&$afterQuota['usage']===$managedUsage['usage'],
    'concurrent quota patches survive and preserve existing resource counters');
check($call('POST','/api/v1/plants',['name'=>'Over quota'],['Idempotency-Key: '.$photoKey()])['status']===429,
    'HTTP creation enforces lowered administrative plant quota');
check($call('POST','/api/v1/plants/'.$incompleteId.'/photo-uploads',['size'=>strlen($source)],
    ['Idempotency-Key: '.$photoKey(),'If-Match: '.$done['body']['data']['plant']['revision']])['status']===429,
    'HTTP new ticket enforces lowered administrative upload quota');

check(cliAuth(['block','--uid='.$managed],$photoEnv)['exit']===0,'CLI blocks account');
check($call('GET',$abortUrl)['status']===401&&$call('PUT',$managedUrl,$source,[],true)['status']===401,
    'HTTP block invalidates existing signed read and upload URLs');
$blockedVersion=$db->user($managed)['auth_version'];
check(cliAuth(['block','--uid='.$managed],$photoEnv)['exit']===0&&$db->user($managed)['auth_version']===$blockedVersion,
    'repeat CLI block preserves existing session fence');
check(cliAuth(['unblock','--uid='.$managed],$photoEnv)['exit']===0&&$call('GET',$abortUrl)['status']===401,
    'CLI unblock does not restore revoked session or link');
$newSid=$authSessions->issue($managed)['token'];
$newLink=photoHttp($photoPort,'GET','/api/v1/plants/'.$incompleteId.'/photo?variant=original&photoGeneration=1',null,$newSid)['body']['data']['url'];
check(photoHttp($photoPort,'GET',$newLink,null,$newSid)['status']===200,'unblocked account can read preserved photo with new session');
check(cliAuth(['revoke-sessions','--uid='.$managed],$photoEnv)['exit']===0
    &&photoHttp($photoPort,'GET',$newLink,null,$newSid)['status']===401,'CLI session revocation invalidates freshly signed link');
$audit=$db->execute('SELECT action FROM admin_actions WHERE user_id=? ORDER BY id',[$managed])->fetchAll(PDO::FETCH_COLUMN);
check($audit===['set-quotas','set-quotas','block','unblock','revoke-sessions'],'audit records committed changes once without collection content');
