<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthAdmin,AuthConfig,AuthRepository,AuthService,Config,Connection,HttpError,MailQueue,Passwords,RateLimiter,SessionRepository};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    if(getenv('FICUS_SQL_TESTS')!=='isolated'||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database']))throw new RuntimeException('Not isolated');
    $config=new Config(getenv('FICUS_TEST_HOST')?:'127.0.0.1',(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));
    $security=new AuthConfig(base64_decode($job['key'],true));$pdo=Connection::open($config);$db=new AuthRepository($pdo);$sessions=new SessionRepository($pdo,$config,$security);
    $queue=new MailQueue($db,$config,$security);
    $auth=new AuthService($db,$sessions,new Passwords(),$queue,new RateLimiter($pdo),$config,$security);
    match($job['action']){
        'register'=>$auth->register($sessions->anonymous()['token'],$job['token'],$job['email'],$job['password'],'127.0.2.1',true,AuthService::CONSENT_VERSION),
        'reissue'=>(new AuthAdmin($db,$queue,$config,$security))->reissueInvite($job['handle']),
        'verify'=>$auth->verifyEmail($job['token'],'127.0.2.2'),
        'reauth'=>$auth->reauth($job['token'],$job['password'],'127.0.2.3'),
        default=>throw new RuntimeException('Unknown test action'),
    };
    echo json_encode(['status'=>200]);
}catch(Throwable $e){echo json_encode(['status'=>$e instanceof HttpError?$e->status:503,'dbCode'=>$e instanceof PDOException?(int)($e->errorInfo[1]??0):0]);}
