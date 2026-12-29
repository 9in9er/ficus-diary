<?php
declare(strict_types=1);
use Ficus\Next\{Api,AuthApi,AuthService,AuthMiddleware,PlantRepository,PlantService,RateLimiter,SessionRepository,Tokens};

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
$operator->registration(true,20);
$raceHandle=$operator->invite('race@example.invalid');
$queue->work($delivery,100);
$oldInvite=$delivery->token('invitation','race@example.invalid');
check(simultaneous(['action'=>'reissue','handle'=>$raceHandle])===[200,409],'parallel reissue creates one successor');
$auth->register($authSessions->anonymous()['token'],$oldInvite,'race@example.invalid','synthetic concurrent passphrase','127.0.2.8',true,AuthService::CONSENT_VERSION);
check($db->byEmail('race@example.invalid')===null&&$operator->invitations($raceHandle)[0]['status']==='revoked','reissue fences previous delivery');
$queue->work($delivery,100);$raceInvite=$delivery->token('invitation','race@example.invalid');
check(simultaneous(['action'=>'register','token'=>$raceInvite,'email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase'])===[200,200],'parallel invitation requests both have generic public response');
$raceUser=$db->byEmail('race@example.invalid');check($raceUser!==null&&(int)$db->execute("SELECT COUNT(*) FROM users WHERE email_normalized='race@example.invalid'")->fetchColumn()===1,'parallel invitation produces exactly one account');
$consumedHandle=bin2hex(Tokens::digest($raceInvite));
rejects(fn()=>$operator->reissueInvite($consumedHandle),'consumed invitation cannot be reissued',409);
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
$adminStorage=sys_get_temp_dir().DIRECTORY_SEPARATOR.'beta-empty-'.bin2hex(random_bytes(6));
mkdir($adminStorage,0700);
$environment=array_merge(getenv(),[
    'FICUS_PHOTO_STORAGE_ROOT'=>$adminStorage,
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
    $bad=httpAuth($port,'POST','/api/v1/auth/register',['email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase','invitationToken'=>Tokens::generate(),'consentAccepted'=>true,'consentVersion'=>AuthService::CONSENT_VERSION,'role'=>'admin'],$sid,$csrf);check($bad['status']===422,'HTTP body cannot elevate role');
    $registration=['email'=>'no-invite@example.invalid','password'=>'synthetic concurrent passphrase','invitationToken'=>Tokens::generate()];
    foreach ([[], ['consentVersion'=>AuthService::CONSENT_VERSION], ['consentAccepted'=>true],
              ['consentAccepted'=>false,'consentVersion'=>AuthService::CONSENT_VERSION],
              ['consentAccepted'=>'true','consentVersion'=>AuthService::CONSENT_VERSION],
              ['consentAccepted'=>true,'consentVersion'=>'obsolete']] as $invalidConsent) {
        $denied=httpAuth($port,'POST','/api/v1/auth/register',$registration+$invalidConsent,$sid,$csrf);
        check($denied['status']===422,'HTTP registration requires explicit current consent');
    }
    $withoutInvite=httpAuth($port,'POST','/api/v1/auth/register',$registration+['consentAccepted'=>true,'consentVersion'=>AuthService::CONSENT_VERSION],$sid,$csrf);
    check($withoutInvite['status']===202&&$db->byEmail('no-invite@example.invalid')===null,'HTTP enrollment remains invite-only while gate is open');
    $login=httpAuth($port,'POST','/api/v1/auth/login',['email'=>'race@example.invalid','password'=>'synthetic concurrent passphrase'],$sid,$csrf);
    check($login['status']===200&&$login['cookie']!==$sid&&!str_contains(json_encode($login['body']),$login['cookie']),'HTTP login rotates SID and excludes bearer from JSON');
    $old=httpAuth($port,'GET','/api/v1/auth/session',[],$sid);check($old['status']===401&&$old['cookie']===null,'late response for rotated SID cannot overwrite new cookie');
    $sid=$login['cookie'];$csrf=$login['body']['data']['csrfToken'];$account=httpAuth($port,'GET','/api/v1/account',[],$sid);
    check($account['status']===200&&$account['body']['data']['id']===$raceUser['id'],'HTTP account owner is server derived');
    check(httpAuth($port,'GET','/api/v1/plants?userId=alpha',[],$sid)['status']===422,'HTTP admin or member cannot choose another owner');
    check(httpAuth($port,'GET','/api/v1/admin/accounts',[],$adminSession['token'])['status']===404,'HTTP has no operator route even for application admin');
    $reauth=httpAuth($port,'POST','/api/v1/auth/reauth',['password'=>'synthetic concurrent passphrase'],$sid,$csrf);check($reauth['status']===200&&$reauth['cookie']!==$sid,'HTTP reauth rotates cookie');
    $sid=$reauth['cookie'];$csrf=$reauth['body']['data']['csrfToken'];$logout=httpAuth($port,'POST','/api/v1/auth/logout',[],$sid,$csrf);
    check($logout['status']===200&&$logout['cookie']==='','HTTP logout clears secure cookie');check(httpAuth($port,'GET','/api/v1/account',[],$sid)['status']===401,'HTTP logout revokes server session');
    require __DIR__.'/admin-http.php';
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
}finally{proc_terminate($process);proc_close($process);unlink($httpLog);rmdir($adminStorage);}
require_once __DIR__.'/auth-cli.php';
// Bootstrap on synthetic data only. Restore the operator for subsequent fixtures.
$bootstrapArgs=['promote-owner','--identity-confirmed'];
$ownerInput=$adminRow['id']."\n".$adminRow['email']."\n";
check(cliAuth($bootstrapArgs,$environment,$ownerInput)['exit']===1,'existing admin prevents owner bootstrap');
$db->execute("UPDATE users SET role='member',email_verified_at=NULL WHERE id=?",[$adminRow['id']]);
check(cliAuth($bootstrapArgs,$environment,$ownerInput)['exit']===1,'unverified owner refused');
$db->execute("UPDATE users SET email_verified_at=UTC_TIMESTAMP(6) WHERE id=?",[$adminRow['id']]);
check(cliAuth($bootstrapArgs,$environment,$adminRow['id']."\nwrong@example.invalid\n")['exit']===1,'owner proof requires matching email');
$beforePromotion=$authSessions->issue($adminRow['id']);
check(cliAuth(['promote-owner'],$environment,$ownerInput)['exit']===1,'owner identity confirmation required');
check(cliAuth($bootstrapArgs,$environment,$ownerInput)['exit']===0&&$db->user($adminRow['id'])['role']==='admin','verified owner promoted once');
rejects(fn()=>$authSessions->resolve($beforePromotion['token']),'promotion requires new login',401);
check(cliAuth($bootstrapArgs,$environment,$ownerInput)['exit']===1,'bootstrap cannot repeat');
$result=cliAuth(['registration','--state=closed'],$environment);check($result['exit']===0&&!(bool)$db->execute('SELECT registration_open FROM auth_policy')->fetchColumn(),'CLI closes registration');
$result=cliAuth(['registration','--state=open','--limit=20'],$environment);check($result['exit']===0,'CLI opens registration with beta cap');
$result=cliAuth(['invite','--email=cli-invite@example.invalid','--seconds=120'],$environment);check($result['exit']===0&&str_contains($result['out'],'Invitation handle:'),'CLI invitation emits handle rather than bearer');
preg_match('/Invitation handle: ([a-f0-9]{64})/',$result['out'],$handleMatch);$handle=$handleMatch[1];
$result=cliAuth(['invitations','--handle='.$handle],$environment);
$listed=json_decode($result['out'],true,32,JSON_THROW_ON_ERROR)[0];
check($result['exit']===0&&$listed['status']==='pending'&&strtotime($listed['expires_at'])-strtotime($listed['created_at'])===120,'CLI lists status and configured lifetime');
$result=cliAuth(['revoke-invite','--handle='.$handle],$environment);check($result['exit']===0,'CLI revokes invitation');
$revoked=$operator->invitations($handle)[0];
$operator->revokeInvite($handle);
check($revoked===$operator->invitations($handle)[0]&&$revoked['status']==='revoked','repeat revoke preserves original status timestamp');
$result=cliAuth(['reissue-invite','--handle='.$handle,'--seconds=172800'],$environment);
check($result['exit']===0&&$operator->invitations($handle)[0]['reissued_at']!==null,'CLI reissues a previously revoked invitation');
check(cliAuth(['reissue-invite','--handle='.$handle],$environment)['exit']===1,'repeating CLI reissue creates no additional successor');
check((int)$db->execute("SELECT COUNT(*) FROM mail_outbox o JOIN invitations i ON i.token_hash=o.invitation_hash WHERE i.email_normalized='cli-invite@example.invalid' AND o.expires_at>=i.expires_at")->fetchColumn()===2,'outbox lifetime follows invitation including TTL beyond one day');
$expiredHandle=$operator->invite('cli-expired@example.invalid',1);
$db->execute('UPDATE invitations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE token_hash=?',[hex2bin($expiredHandle)]);
$operator->cleanup();
check($operator->invitations($expiredHandle)[0]['status']==='expired','recent expired invitation status survives routine cleanup');
$db->execute("CREATE TRIGGER admin_action_failure BEFORE INSERT ON admin_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic admin rollback'");
try{
    rejects(fn()=>$operator->reissueInvite($expiredHandle),'invitation reissue fails atomically on audit error');
    rejects(fn()=>$operator->quotas($raceUser['id'],['plant-limit'=>1,'upload-hourly'=>1]),'quota update fails atomically on audit error');
}finally{$db->execute('DROP TRIGGER admin_action_failure');}
check($operator->invitations($expiredHandle)[0]['status']==='expired'&&$operator->invitations($expiredHandle)[0]['revoked_at']===null,'failed reissue leaves old invitation unchanged');
check($db->user($raceUser['id'])['plant_limit_override']===null&&(int)$db->execute('SELECT upload_hourly FROM user_quotas WHERE user_id=?',[$raceUser['id']])->fetchColumn()===$config->uploadHourly,'failed quota update rolls back both rows');
$result=cliAuth(['accounts','--uid='.$raceUser['id']],$environment);
$cliAccount=json_decode($result['out'],true,32,JSON_THROW_ON_ERROR)[0];
check($result['exit']===0&&$cliAccount['status']==='active'&&str_ends_with($cliAccount['created_at'],'Z')&&!isset($cliAccount['password_hash']),'CLI account metadata is allowlisted');
check(cliAuth(['set-quotas','--uid='.$raceUser['id'],'--upload-hourly=4294967296'],$environment)['exit']===1,'CLI rejects quota overflow');
check(cliAuth(['set-quotas','--uid='.$raceUser['id'],'--upload-hourly=0'],$environment)['exit']===1,'CLI rejects zero quota');
$operator->registration(false);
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
