<?php
declare(strict_types=1);
use Ficus\Next\{Api,AuthApi,AuthMiddleware,PlantRepository,PlantService,RateLimiter,SessionRepository,Tokens};

// First run truly parallel services against the same MySQL rows.
function simultaneous(array $job):array{
    global $database,$security;
    $job+=['database'=>$database,'key'=>base64_encode($security->key)];$running=[];
    for($i=0;$i<2;$i++){
        $command=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($command,'-d','extension=pdo_mysql');
        $command[]=__DIR__.'/auth-concurrent-worker.php';
        $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Could not launch concurrency test');
        fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);$running[]=[$process,$pipes];
    }
    $results=[];foreach($running as[$process,$pipes]){
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
        if($exit!==0||$err!=='')throw new RuntimeException('Concurrency worker failed');
        $results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR)['status'];
    }
    sort($results);return $results;
}
$operator->registration(true,20);$operator->invite('race@example.invalid');$queue->work($delivery,100);$raceInvite=$delivery->token('invitation','race@example.invalid');
check(simultaneous(['action'=>'register','token'=>$raceInvite,'email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase'])===[200,200],'parallel invitation requests both have generic public response');
$raceUser=$db->byEmail('race@example.invalid');check($raceUser!==null&&(int)$db->execute("SELECT COUNT(*) FROM users WHERE email_normalized='race@example.invalid'")->fetchColumn()===1,'parallel invitation produces exactly one account');
$queue->work($delivery,100);$raceVerify=$delivery->token('verify_email','race@example.invalid');
check(simultaneous(['action'=>'verify','token'=>$raceVerify])===[200,422],'parallel token consume has exactly one winner');
$raceLogin=$auth->login($authSessions->anonymous()['token'],'race@example.invalid','synthetic concurrent passphrase','127.0.2.4');
check(simultaneous(['action'=>'reauth','token'=>$raceLogin['session']['token'],'password'=>'synthetic concurrent passphrase'])===[200,401],'parallel SID rotation has one winner and one unauthorized response');

// Real HTTP adapter / headers with the development server and disposable DB.
// The loopback server is HTTP: the test deliberately sends the Secure cookie
// manually, and verifies its wire attributes. Production requires HTTPS.
$socket=stream_socket_server('tcp://127.0.0.1:0',$errCode,$errString);if(!$socket)throw new RuntimeException('No test port');
$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
$httpLog=tempnam(sys_get_temp_dir(),'ficus-http-');
$command=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($command,'-d','extension=pdo_mysql');
array_push($command,'-S','127.0.0.1:'.$port,__DIR__.'/../dev/next-router.php');
$environment=array_merge(getenv(),[
    'FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$database,
    'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,'FICUS_API_ORIGIN'=>$config->origin,
    'FICUS_AUTH_KEY_BASE64'=>base64_encode($security->key),
    'FICUS_SMTP_SEND_ENABLED'=>'0',
]);
$process=proc_open($command,[0=>['pipe','r'],1=>['file',$httpLog,'a'],2=>['file',$httpLog,'a']],$pipes,null,$environment);
if(!is_resource($process))throw new RuntimeException('HTTP test server did not start');fclose($pipes[0]);
function httpAuth(int $port,string $method,string $path,array $data=[],string $cookie='',string $csrf='',string $origin='https://localhost',array $extra=[]):array{
    $headers=['Content-Type: application/json','Origin: '.$origin,...$extra];if($cookie!=='')$headers[]='Cookie: '.SessionRepository::COOKIE.'='.$cookie;if($csrf!=='')$headers[]='X-CSRF-Token: '.$csrf;
    $context=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$method==='GET'?'':json_encode((object)$data,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>15]]);
    $body=file_get_contents('http://127.0.0.1:'.$port.$path,false,$context);$responseHeaders=$http_response_header??[];
    preg_match('/ (\d{3}) /',$responseHeaders[0]??'',$match);$sid=null;$cookieHeader='';$retry=null;
    foreach($responseHeaders as $header){if(str_starts_with(strtolower($header),'set-cookie:')){$cookieHeader=$header;preg_match('/'.preg_quote(SessionRepository::COOKIE,'/').'=([^;]*)/',$header,$m);$sid=$m[1]??'';}if(str_starts_with(strtolower($header),'retry-after:'))$retry=(int)trim(substr($header,12));}
    return ['status'=>(int)($match[1]??0),'body'=>json_decode($body,true,512,JSON_THROW_ON_ERROR),'cookie'=>$sid,'cookieHeader'=>$cookieHeader,'headers'=>$responseHeaders,'retry'=>$retry];
}
try{
    $ready=false;for($i=0;$i<50;$i++){$probe=@stream_socket_client('tcp://127.0.0.1:'.$port,$e,$s,.1);if($probe){fclose($probe);$ready=true;break;}usleep(100000);}
    check($ready,'HTTP isolated server starts');
    $db->execute('DELETE FROM rate_buckets');
    $bootstrap=httpAuth($port,'GET','/api/v1/auth/session');$sid=$bootstrap['cookie'];$csrf=$bootstrap['body']['data']['csrfToken']??'';
    check($bootstrap['status']===200&&Tokens::valid($sid)&&Tokens::valid($csrf),'HTTP anonymous bootstrap delivers CSRF and cookie');
    check(str_contains($bootstrap['cookieHeader'],'Secure')&&str_contains($bootstrap['cookieHeader'],'HttpOnly')&&str_contains($bootstrap['cookieHeader'],'SameSite=Lax')&&str_contains($bootstrap['cookieHeader'],'Path=/')&&!str_contains(strtolower($bootstrap['cookieHeader']),'domain='),'HTTP cookie has __Host properties');
    $bad=httpAuth($port,'POST','/api/v1/auth/login',['email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase'],$sid,'');check($bad['status']===403,'HTTP login rejects missing CSRF');
    $bad=httpAuth($port,'POST','/api/v1/auth/login',['email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase'],$sid,$csrf,'https://evil.invalid');check($bad['status']===403,'HTTP login rejects foreign Origin');
    $bad=httpAuth($port,'POST','/api/v1/auth/register',['email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase','invitationToken'=>Tokens::generate(),'role'=>'admin'],$sid,$csrf);check($bad['status']===422,'HTTP body cannot elevate role');
    $login=httpAuth($port,'POST','/api/v1/auth/login',['email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase'],$sid,$csrf);
    check($login['status']===200&&$login['cookie']!==$sid&&!str_contains(json_encode($login['body']),$login['cookie']),'HTTP login rotates SID and excludes bearer from JSON');
    $old=httpAuth($port,'GET','/api/v1/auth/session',[],$sid);check($old['status']===401&&$old['cookie']===null,'late response for rotated SID cannot overwrite new cookie');
    $sid=$login['cookie'];$csrf=$login['body']['data']['csrfToken'];$account=httpAuth($port,'GET','/api/v1/account',[],$sid);
    check($account['status']===200&&$account['body']['data']['id']===$raceUser['id'],'HTTP account owner is server derived');
    check(httpAuth($port,'GET','/api/v1/plants?userId=alpha',[],$sid)['status']===422,'HTTP admin or member cannot choose another owner');
    $reauth=httpAuth($port,'POST','/api/v1/auth/reauth',['password'=>'synthetic concurrent passphrase'],$sid,$csrf);check($reauth['status']===200&&$reauth['cookie']!==$sid,'HTTP reauth rotates cookie');
    $sid=$reauth['cookie'];$csrf=$reauth['body']['data']['csrfToken'];$logout=httpAuth($port,'POST','/api/v1/auth/logout',[],$sid,$csrf);
    check($logout['status']===200&&$logout['cookie']==='','HTTP logout clears secure cookie');check(httpAuth($port,'GET','/api/v1/account',[],$sid)['status']===401,'HTTP logout revokes server session');
    $anon=httpAuth($port,'GET','/api/v1/auth/session');
    for($i=0;$i<6;$i++)$limited=httpAuth($port,'POST','/api/v1/auth/login',['email'=>'http-rate@example.invalid','password'=>'wrong synthetic passphrase'],$anon['cookie'],$anon['body']['data']['csrfToken'],'https://localhost',['X-Forwarded-For: 192.0.2.'.$i]);
    check($limited['status']===429&&$limited['retry']>0&&$limited['retry']<=900,'HTTP rate limits have bounded Retry-After despite forged forwarded headers');
    $db->execute('DELETE FROM rate_buckets');
    for($i=0;$i<61;$i++)$anonFlood=httpAuth($port,'GET','/api/v1/auth/session',[],'','','https://localhost',['X-Forwarded-For: 192.0.2.'.$i]);
    check($anonFlood['status']===429,'HTTP anonymous peer limiter ignores changing X-Forwarded-For');
    $db->execute('DELETE FROM rate_buckets');
    $missing=httpAuth($port,'POST','/api/v1/auth/password/forgot',['email'=>'http-missing@example.invalid'],$anon['cookie'],$anon['body']['data']['csrfToken']);
    $known=httpAuth($port,'POST','/api/v1/auth/password/forgot',['email'=>'race@example.invalid'],$anon['cookie'],$anon['body']['data']['csrfToken']);
    check($missing['status']===$known['status']&&$missing['body']['data']===$known['body']['data'],'HTTP recovery response does not enumerate accounts');
    $safe=json_encode($known['body']);check(!str_contains($safe,'password_hash')&&!str_contains($safe,'smtp')&&!str_contains($safe,'token_hash'),'public API response contains no sensitive configuration');
    $log=file_get_contents($httpLog);check(!str_contains($log,'synthetic concurrent passphrase')&&!str_contains($log,$sid)&&!str_contains($log,$csrf)&&!str_contains($log,'race@example.invalid'),'HTTP and application logs omit credentials and recipients');
}finally{proc_terminate($process);proc_close($process);unlink($httpLog);}
// Exercise the actual CLI entry point. Password/grants travel only over private pipes/files.
function cliAuth(array $arguments,array $environment,string $stdin=''):array{
    $cmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');
    array_push($cmd,__DIR__.'/../bin/auth.php',...$arguments);
    $child=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$environment);
    fwrite($pipes[0],$stdin);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return ['exit'=>proc_close($child),'out'=>$out,'err'=>$err];
}
$result=cliAuth(['registration','--state=closed'],$environment);check($result['exit']===0&&!(bool)$db->execute('SELECT registration_open FROM auth_policy')->fetchColumn(),'CLI closes registration');
$result=cliAuth(['registration','--state=open','--limit=20'],$environment);check($result['exit']===0,'CLI opens registration with beta cap');
$result=cliAuth(['invite','--email=cli-invite@example.invalid'],$environment);check($result['exit']===0&&str_contains($result['out'],'Invitation handle:'),'CLI invitation emits handle rather than bearer');
preg_match('/Invitation handle: ([a-f0-9]{64})/',$result['out'],$handleMatch);$result=cliAuth(['revoke-invite','--handle='.$handleMatch[1]],$environment);check($result['exit']===0,'CLI revokes invitation');
(new \Ficus\Next\UserRepository($pdo))->create('cli_pending','cli-pending@example.invalid');
$privateDir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-grant-'.bin2hex(random_bytes(6));mkdir($privateDir,0700);
try{
    $cliEnvironment=$environment+['FICUS_CLI_PRIVATE_DIR'=>$privateDir,'FICUS_PUBLIC_ROOT'=>realpath(__DIR__.'/../dev')];
    $result=cliAuth(['activation','--uid=cli_pending','--email=cli-controlled@example.invalid','--identity-confirmed','--output=grant.txt'],$cliEnvironment);
    $grant=trim(file_get_contents($privateDir.'/grant.txt'));check($result['exit']===0&&Tokens::valid($grant)&&!str_contains($result['out'],$grant)&&!str_contains($result['err'],$grant),'CLI writes owner grant only to private file');
}finally{if(is_file($privateDir.'/grant.txt'))unlink($privateDir.'/grant.txt');rmdir($privateDir);}
$result=cliAuth(['first-admin','--email=duplicate-cli@example.invalid','--identity-confirmed'],$environment,"synthetic secret stdin phrase\n");
check($result['exit']===1&&!str_contains($result['out'].$result['err'],'synthetic secret stdin phrase'),'CLI errors never echo stdin password');
$result=cliAuth(['mail-work'],$environment);check($result['exit']===1,'CLI SMTP delivery disabled without explicit opt-in');
$result=cliAuth(['cleanup'],$environment);check($result['exit']===0&&(int)$db->execute('SELECT COUNT(*) FROM auth_tokens WHERE consumed_at IS NOT NULL')->fetchColumn()===0,'CLI cleanup removes consumed grants');
echo "Auth parallel and HTTP scenarios complete.\n";
