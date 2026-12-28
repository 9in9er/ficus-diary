<?php
declare(strict_types=1);
use Ficus\Next\{AuthAdmin,MailQueue};

$exportPath='/api/v1/account/export';
check(photoHttp($photoPort,'POST',$exportPath,['format'=>'json'])['status']===401,'HTTP export requires session');
check(photoHttp($photoPort,'POST',$exportPath,['format'=>'json'],$psid)['status']===403,'HTTP export requires CSRF and same origin');
check($call('POST',$exportPath.'?ownerId=domain_other',['format'=>'json'])['status']===422
    &&$call('POST',$exportPath,['format'=>'json','ownerId'=>'domain_other'])['status']===422,'HTTP export rejects caller-selected owner');
check($call('GET',$exportPath)['status']===405,'HTTP export requires POST');
$jsonExport=$call('POST',$exportPath,['format'=>'json']);
check($jsonExport['status']===200&&($jsonExport['headers']['content-disposition']??'')==='attachment; filename="ficus-data.json"'
    &&($jsonExport['headers']['cache-control']??'')==='no-store'&&$jsonExport['body']['formatVersion']===1
    &&array_column($jsonExport['body']['plants'],'id')===array_values(array_unique(array_column($jsonExport['body']['plants'],'id')))
    &&count($jsonExport['body']['plants'])===2,'HTTP JSON attachment is private and owner scoped');
$zipExport=$call('POST',$exportPath,['format'=>'zip']);
check($zipExport['status']===200&&($zipExport['headers']['content-type']??'')==='application/zip'
    &&($zipExport['headers']['content-disposition']??'')==='attachment; filename="ficus-data.zip"'
    &&(int)$zipExport['headers']['content-length']===strlen($zipExport['bytes'])
    &&str_starts_with($zipExport['bytes'],"PK\x03\x04"),'HTTP ZIP streams a complete bounded attachment');
$exportPeer='http_export_other';
(new \Ficus\Next\UserRepository($pdo))->create($exportPeer,'http-export-other@example.invalid');
$db->defaults($exportPeer,$config);
$db->execute("UPDATE users SET status='active',password_hash=? WHERE id=?",[(new \Ficus\Next\Passwords())->hash('synthetic export peer phrase'),$exportPeer]);
$separate=$authSessions->issue($exportPeer);
$foreignExport=photoHttp($photoPort,'POST',$exportPath,['format'=>'json'],$separate['token'],$separate['csrf']);
check($foreignExport['status']===200&&!in_array($pid,array_column($foreignExport['body']['plants'],'id'),true)
    &&!in_array($wid,array_column($foreignExport['body']['plants'],'id'),true),'HTTP second account cannot export first account data');
$exportAdmin=new AuthAdmin($db,new MailQueue($db,$config,$security),$config,$security);
$exportAdmin->block($exportPeer,true);
try {
    check(photoHttp($photoPort,'POST',$exportPath,['format'=>'json'],$separate['token'],$separate['csrf'])['status']===401,'HTTP blocked account cannot export');
} finally {$exportAdmin->block($exportPeer,false);}
$revoked=$authSessions->issue($exportPeer);
$exportAdmin->revokeSessions($exportPeer);
check(photoHttp($photoPort,'POST',$exportPath,['format'=>'json'],$revoked['token'],$revoked['csrf'])['status']===401,'HTTP revoked session cannot export');
for($i=0;$i<2;$i++)check($call('POST',$exportPath,['format'=>'json'])['status']===200,'HTTP owner export within allowance');
$rateExport=$call('POST',$exportPath,['format'=>'json']);
check($rateExport['status']===429&&isset($rateExport['headers']['retry-after']),'HTTP account export enforces rate budget');
