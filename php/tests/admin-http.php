<?php
declare(strict_types=1);

use Ficus\Next\Tokens;

// Included inside the isolated HTTP fixture. Never print links, cookies or proof values.
$sid=$authSessions->issue($raceUser['id'])['token'];
$csrf=$security->csrf($sid);
$adminPath='/api/v1/admin';
$ownerSession=$authSessions->issue($adminRow['id']);
$ownerToken=$ownerSession['token'];
$adminPost=static fn(array $payload)=>httpAuth($port,'POST',$adminPath,$payload,$ownerToken,$ownerSession['csrf']);
$adminGet=static fn()=>httpAuth($port,'GET',$adminPath,[],$ownerToken);
check(httpAuth($port,'GET',$adminPath)['status']===401,'admin requires a session');
check(httpAuth($port,'GET',$adminPath,[],$sid)['status']===403,'member denied admin read');
$enroll=['action'=>'registration','state'=>'closed','limit'=>'19'];
check(httpAuth($port,'POST',$adminPath,$enroll,$sid,$csrf)['status']===403,'member denied admin write');
check(httpAuth($port,'POST',$adminPath,$enroll,$ownerToken)['status']===403,'admin CSRF required');
check($adminPost(['action'=>'promote','id'=>$raceUser['id']])['status']===422,'no public role change');
check($adminPost(['action'=>'block','id'=>$adminRow['id']])['status']===409,'admin cannot block self');
$overview=$adminGet();
check($overview['status']===200&&!str_contains(json_encode($overview),'password_hash')&&array_keys($overview['body']['data']['users'][0])===
    ['id','email','status','role','created_at','plant_limit','upload_hourly','upload_daily','parallel_uploads','plants','used','verified'],'admin sees only account metadata');
$prior=$overview['body']['data'];
check($adminPost($enroll)['status']===200&&!$adminGet()['body']['data']['open'],'gate closes');
check($adminPost(['action'=>'registration','state'=>$prior['open']?'open':'closed','limit'=>(string)$prior['limit']])['status']===200,'restore synthetic policy');
$priorMail=(int)$db->execute('SELECT COUNT(*) FROM mail_outbox')->fetchColumn();
$manual=$adminPost(['action'=>'invite','email'=>'manual@example.invalid','hours'=>'1']);
$link=$manual['body']['data']['link']??'';
check($manual['status']===200&&str_starts_with($link,$config->origin.'/auth/action#purpose=invitation&token='),'manual invitation uses fragment');
$secret=substr($link,-64);
$handle=bin2hex(Tokens::digest($secret));
check(!str_contains(json_encode($adminGet()),$secret)&&!str_contains(file_get_contents($httpLog),$secret),'secret absent from overview and logs');
$renew=['action'=>'reissue','handle'=>$handle,'hours'=>'2'];
$replacement=$adminPost($renew);
check($replacement['status']===200&&$operator->invitations($handle)[0]['status']==='revoked'&&$adminPost($renew)['status']===409,'manual reissue is single use');
$handle=bin2hex(Tokens::digest(substr($replacement['body']['data']['link'],-64)));
check($adminPost(['action'=>'revoke','handle'=>$handle])['status']===200&&$operator->invitations($handle)[0]['status']==='revoked','manual revoke');
check((int)$db->execute('SELECT COUNT(*) FROM mail_outbox')->fetchColumn()===$priorMail,'manual delivery does not queue mail');
$subject=$raceUser['id'];
$stats=$adminPost(['action'=>'usage','id'=>$subject]);
check($stats['status']===200&&$stats['body']['data']===['bytes'=>0,'missing'=>0],'photo usage returns counters only');
$quotaInput=['action'=>'quotas','id'=>$subject,'plant-limit'=>'33','upload-hourly'=>'5','upload-daily'=>'25','parallel-uploads'=>'1'];
check($adminPost(['plant-limit'=>'0']+$quotaInput)['status']===422,'invalid quota refused');
check($adminPost($quotaInput)['status']===200&&(int)$db->user($subject)['plant_limit_override']===33,'admin quota saved');
check($adminPost(array_fill_keys(['plant-limit','upload-hourly','upload-daily','parallel-uploads'],'')+$quotaInput)['status']===200,'quota reset');
$fixtureSession=$authSessions->issue($subject);
check($adminPost(['action'=>'sessions','id'=>$subject])['status']===200,'admin ends sessions');
rejects(fn()=>$authSessions->resolve($fixtureSession['token']),'revoked session refused',401);
$fixtureSession=$authSessions->issue($subject);
check($adminPost(['action'=>'block','id'=>$subject])['status']===200,'member blocked');
rejects(fn()=>$authSessions->resolve($fixtureSession['token']),'block invalidates session',401);
check($adminPost(['action'=>'unblock','id'=>$subject])['status']===200,'member unblocked');
$db->execute("UPDATE users SET role='member' WHERE id=?",[$adminRow['id']]);
check($adminGet()['status']===403&&$adminPost($enroll)['status']===403,'existing session loses admin privileges immediately');
$db->execute("UPDATE users SET role='admin' WHERE id=?",[$adminRow['id']]);
$authSessions->revoke($ownerToken);
check($adminGet()['status']===401,'revoked admin denied');
