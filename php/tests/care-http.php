<?php
declare(strict_types=1);
use Ficus\Next\Tokens;
$repo->create('domain_owner','http_care','Synthetic HTTP care');$carePath='/api/v1/plants/http_care/care';
$careKey=bin2hex(random_bytes(16));$careHeaders=['Idempotency-Key: '.$careKey,'If-Match: 1'];$body=['kind'=>'water','at'=>'2026-01-01T12:00:00.000Z'];
$reply=httpAuth($port,'POST',$carePath,$body,$sid,$csrf,$config->origin,$careHeaders);check($reply['status']===200,'HTTP care watering succeeds');
$replay=httpAuth($port,'POST',$carePath,$body,$sid,$csrf,$config->origin,$careHeaders);check($replay['body']['data']==$reply['body']['data'],'HTTP care lost-response replay');
check(httpAuth($port,'POST',$carePath,[...$body,'at'=>'2026-01-02T12:00:00.000Z'],$sid,$csrf,$config->origin,$careHeaders)['status']===409,'HTTP care changed body under same key');
foreach([['','','https://localhost',401],[Tokens::generate(),$csrf,$config->origin,401],[$sid,'',$config->origin,403],[$sid,$csrf,'https://foreign.invalid',403],[$otherSession['token'],$otherSession['csrf'],$config->origin,404]]as [$cookie,$token,$origin,$expected]){
 check(httpAuth($port,'POST',$carePath,$body,$cookie,$token,$origin,['Idempotency-Key: '.bin2hex(random_bytes(16)),'If-Match: 2'])['status']===$expected,'HTTP care authentication/owner boundary '.$expected);
}
$db->execute("UPDATE users SET status='blocked' WHERE id='domain_owner'");check(httpAuth($port,'POST',$carePath,$body,$sid,$csrf,$config->origin,$careHeaders)['status']===401,'HTTP care blocked session rejected');$db->execute("UPDATE users SET status='active' WHERE id='domain_owner'");
foreach([['kind'=>'invalid'],['kind'=>'water','at'=>'2026-02-30'],['kind'=>'water','at'=>[]],['kind'=>'water','owner'=>'foreign'],['kind'=>'delete','eventId'=>'missing','eventRevision'=>1],['kind'=>'postpone','wateringAt'=>null,'days'=>2]]as $i=>$bad){
 $r=httpAuth($port,'POST',$carePath,$bad,$sid,$csrf,$config->origin,['Idempotency-Key: '.bin2hex(random_bytes(16)),'If-Match: 2']);check($r['status']===($i===4?404:($i===5?409:422)),'HTTP care invalid fields/date/type/cycle '.$i);
}
check(httpAuth($port,'POST',$carePath,['kind'=>'fertilize'],$sid,$csrf,$config->origin,['Idempotency-Key: '.bin2hex(random_bytes(16)),'If-Match: 1'])['status']===409,'HTTP care stale revision');
foreach(['{"kind":','[]','null']as $raw){
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",['Content-Type: application/json','Origin: '.$config->origin,'Cookie: '.\Ficus\Next\SessionRepository::COOKIE.'='.$sid,'X-CSRF-Token: '.$csrf]),'content'=>$raw,'ignore_errors'=>true,'timeout'=>15]]);
    $response=json_decode(file_get_contents('http://127.0.0.1:'.$port.$carePath,false,$context),true);check(($response['error']['code']??null)==='invalid_json','HTTP care malformed/non-object JSON rejected');
}
$revision=2;foreach([
 ['kind'=>'fertilize','at'=>'2026-01-02'],
 ['kind'=>'postpone','at'=>'2026-01-03T12:00:00.000Z','wateringAt'=>$body['at'],'days'=>3],
 ['kind'=>'check','at'=>'2026-01-04T12:00:00.000Z','wateringAt'=>$body['at'],'condition'=>'ready','water'=>true],
 ['kind'=>'delete','eventId'=>'fertilizing_20260102','eventRevision'=>1]
]as $command){$r=httpAuth($port,'POST',$carePath,$command,$sid,$csrf,$config->origin,['Idempotency-Key: '.bin2hex(random_bytes(16)),'If-Match: '.$revision]);check($r['status']===200,'HTTP care '.$command['kind']);$revision++;}
$dashboard=httpAuth($port,'GET','/api/v1/care?mode=all&search=Synthetic%20HTTP',[],$sid);check($dashboard['status']===200&&$dashboard['body']['data']['total']===1,'HTTP care dashboard global search');
$item=$dashboard['body']['data']['items'][0];check(!array_intersect(['description','notes','source_data','user_id'],array_keys($item))&&isset($item['revision'],$item['forecast'],$item['actions']),'HTTP dashboard compact DTO whitelist');
$b=['operationId'=>bin2hex(random_bytes(16)),'ids'=>['http_care'],'kind'=>'water','at'=>'2026-01-05T12:00:00.000Z'];check(httpAuth($port,'POST','/api/v1/care/bulk',$b,$sid,$csrf,$config->origin)['body']['data']['complete']===true,'HTTP bulk completes through shared auth');
require_once __DIR__.'/http-rate-limit.php';
$limited=httpWriteRateFixture($db,$security,'domain_owner',fn()=>httpAuth($port,'POST',$carePath,['kind'=>'invalid'],$sid,$csrf,$config->origin,['Idempotency-Key: '.bin2hex(random_bytes(16)),'If-Match: '.$revision]));
check($limited['status']===429&&$limited['retry']>0,'HTTP care enforces write rate limit');$db->execute('DELETE FROM rate_buckets');
$logs=file_get_contents($log);check(!str_contains($logs,$sid)&&!str_contains($logs,$csrf)&&!str_contains($logs,'Synthetic HTTP care'),'HTTP care logs omit session CSRF and plant text');
