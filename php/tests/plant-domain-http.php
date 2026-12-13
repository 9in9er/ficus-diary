<?php
declare(strict_types=1);
use Ficus\Next\Tokens;
$socket=stream_socket_server('tcp://127.0.0.1:0',$errCode,$errString);if(!$socket)throw new RuntimeException('No HTTP test port');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
$log=tempnam(sys_get_temp_dir(),'ficus-domain-http-');$cmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');array_push($cmd,'-S','127.0.0.1:'.$port,__DIR__.'/../dev/next-router.php');
$env=array_replace($environment,['FICUS_PERMANENT_DELETE_ENABLED'=>'0','FICUS_SMTP_SEND_ENABLED'=>'0']);
$child=proc_open($cmd,[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,null,$env);if(!is_resource($child))throw new RuntimeException('No HTTP server');fclose($pipes[0]);
try{
    $ready=false;for($i=0;$i<50;$i++){$probe=@stream_socket_client('tcp://127.0.0.1:'.$port,$e,$s,.1);if($probe){fclose($probe);$ready=true;break;}usleep(100000);}check($ready,'domain HTTP server starts');
    $db->execute('DELETE FROM rate_buckets');$sid=$domainSession['token'];$csrf=$domainSession['csrf'];
    $headers=['Idempotency-Key: http_create_plant_01'];
    $result=httpAuth($port,'POST','/api/v1/plants',['name'=>'HTTP plant','price'=>'0.10','acquiredAt'=>'2026-03-29'],$sid,$csrf,$config->origin,$headers);
    check($result['status']===201,'HTTP plant create routes through new auth');$httpId=$result['body']['data']['id'];$httpPath='/api/v1/plants/'.$httpId;
    $again=httpAuth($port,'POST','/api/v1/plants',['name'=>'HTTP plant','price'=>'0.10','acquiredAt'=>'2026-03-29'],$sid,$csrf,$config->origin,$headers);
    check($again['status']===201&&$again['body']['data']['id']===$httpId,'HTTP ambiguous create replay returns same ID');
    $read=httpAuth($port,'GET',$httpPath,[],$sid);check($read['status']===200&&$read['body']['data']['price']==='0.10','HTTP read DTO preserves exact decimal string');
    $changed=httpAuth($port,'PATCH',$httpPath,['name'=>'HTTP changed'],$sid,$csrf,$config->origin,['Idempotency-Key: http_patch_plant_001','If-Match: "1"']);check($changed['status']===200,'HTTP If-Match quoted revision accepted');
    $bad=httpAuth($port,'PATCH',$httpPath,['name'=>'Bad header'],$sid,$csrf,$config->origin,['Idempotency-Key: http_patch_bad_header','If-Match: "2']);check($bad['status']===422,'HTTP unmatched revision quote rejected');
    $note=httpAuth($port,'POST',$httpPath.'/notes',['text'=>"HTTP Unicode 🌿\n<script>never execute</script>"],$sid,$csrf,$config->origin,['Idempotency-Key: http_note_append_01']);check($note['status']===201,'HTTP note append accepted');
    $read=httpAuth($port,'GET',$httpPath.'/notes',[],$sid);check($read['body']['data']['items'][0]['text']==="HTTP Unicode 🌿\n<script>never execute</script>"&&in_array('Content-Type: application/json; charset=utf-8',$read['headers'],true),'untrusted note text delivered as JSON data not HTML');
    $foreign=httpAuth($port,'GET',$httpPath,[],$otherSession['token']);check($foreign['status']===404,'HTTP cross-account plant ID is not disclosed');
    $foreignNote=httpAuth($port,'DELETE',$httpPath.'/notes/'.$note['body']['data']['id'],[],$otherSession['token'],$otherSession['csrf'],$config->origin,['Idempotency-Key: http_foreign_note_01','If-Match: 1']);check($foreignNote['status']===404,'HTTP foreign note mutation is owner scoped');
    $bad=httpAuth($port,'PATCH',$httpPath,['photoKey'=>'untrusted'],$sid,$csrf,$config->origin,['Idempotency-Key: http_protected_patch','If-Match: 3']);check($bad['status']===422,'HTTP cannot edit private file keys');
    $bad=httpAuth($port,'POST',$httpPath.'/trash',[],$sid,'',$config->origin,['Idempotency-Key: http_csrf_rejected','If-Match: 3']);check($bad['status']===403,'HTTP domain CSRF required');
    $trash=httpAuth($port,'POST',$httpPath.'/trash',[],$sid,$csrf,$config->origin,['Idempotency-Key: http_trash_plant_01','If-Match: 3']);check($trash['status']===200,'HTTP trash command succeeds');
    $delete=httpAuth($port,'DELETE',$httpPath,[],$sid,$csrf,$config->origin,['Idempotency-Key: http_gate_delete_01','If-Match: 4']);check($delete['status']===409&&$delete['body']['error']['code']==='permanent_delete_disabled','HTTP permanent delete gate defaults off');
    $db->execute("UPDATE users SET status='blocked' WHERE id='domain_owner'");check(httpAuth($port,'GET',$httpPath,[],$sid)['status']===401,'HTTP blocked account cannot read domain data');
    $db->execute("UPDATE users SET status='active' WHERE id='domain_owner'");check(httpAuth($port,'GET',$httpPath,[],Tokens::generate())['status']===401,'HTTP nonexistent session rejected');
    $settings=httpAuth($port,'GET','/api/v1/settings',[],$sid);check($settings['status']===200&&$settings['body']['data']['timezone']==='Europe/Moscow','HTTP settings are account scoped');
    require __DIR__.'/care-http.php';
    require __DIR__.'/statistics-http.php';
    $logs=file_get_contents($log);check(!str_contains($logs,$sid)&&!str_contains($logs,$csrf)&&!str_contains($logs,'never execute'),'domain HTTP logs omit cookie CSRF and note content');
}finally{$db->execute("UPDATE users SET status='active' WHERE id='domain_owner'");proc_terminate($child);proc_close($child);unlink($log);}
