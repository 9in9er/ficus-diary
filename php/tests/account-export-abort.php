<?php
declare(strict_types=1);
use Ficus\Next\SessionRepository;

$abortTemp=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-export-abort-'.bin2hex(random_bytes(6));
mkdir($abortTemp,0700);
$abortLog=tempnam(sys_get_temp_dir(),'ficus-export-log-');
$listener=stream_socket_server('tcp://127.0.0.1:0');
$exportPort=(int)substr(strrchr(stream_socket_get_name($listener,false),':'),1);
fclose($listener);
$command=[PHP_BINARY,'-d','sys_temp_dir='.$abortTemp,'-d','extension_dir='.ini_get('extension_dir')];
if(PHP_OS_FAMILY==='Windows')array_push($command,'-d','extension=pdo_mysql');
array_push($command,'-S','127.0.0.1:'.$exportPort,__DIR__.'/photo-http-router.php');
$exportEnvironment=array_replace($photoEnv,['FICUS_PHOTO_STORAGE_ROOT'=>$exportRoot]);
$server=proc_open($command,[0=>['pipe','r'],1=>['file',$abortLog,'a'],2=>['file',$abortLog,'a']],$pipes,null,$exportEnvironment);
if(!is_resource($server))throw new RuntimeException('Could not start export abort fixture');
fclose($pipes[0]);
$client=null;
try {
    for($i=0;$i<50;$i++){
        $client=@stream_socket_client('tcp://127.0.0.1:'.$exportPort,$errno,$error,0.2);
        if($client)break;
        usleep(100000);
    }
    check(is_resource($client),'export abort HTTP server starts');
    stream_set_timeout($client,20);
    $session=$authSessions->issue($exportForeign);
    $body='{"format":"zip"}';
    fwrite($client,"POST /api/v1/account/export HTTP/1.1\r\nHost: localhost\r\nOrigin: https://localhost\r\n"
        .'Cookie: '.SessionRepository::COOKIE.'='.$session['token']."\r\nX-CSRF-Token: ".$session['csrf']
        ."\r\nConnection: close\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
    check(str_contains((string)fgets($client),'200 OK'),'export abort fixture receives attachment header');
    $lock='ficus_export_'.substr(hash('sha256',$database),0,40);
    check(!(bool)$db->execute('SELECT IS_FREE_LOCK(?)',[$lock])->fetchColumn(),'export holds global admission while streaming');
    fclose($client);$client=null;
    for($i=0;$i<50;$i++){
        if((bool)$db->execute('SELECT IS_FREE_LOCK(?)',[$lock])->fetchColumn())break;
        usleep(100000);
    }
    check($i<50&&count(scandir($abortTemp))===2,'aborted attachment releases admission and deletes temporary files');
    check(!(bool)$db->execute('SELECT 1 FROM account_export_pins')->fetchColumn(),'aborted attachment retains no export pins');
} finally {
    if(is_resource($client))fclose($client);
    proc_terminate($server);proc_close($server);
    unlink($abortLog);
    rmdir($abortTemp);
}
