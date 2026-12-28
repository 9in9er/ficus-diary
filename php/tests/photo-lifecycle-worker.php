<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config,Connection,AuthRepository,PhotoLifecycle,PhotoLifecycleCursor,PhotoCleanupPolicy,PhotoBackupProtection};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);$host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';
    if(PHP_SAPI!=='cli'||getenv('FICUS_SQL_TESTS')!=='isolated'||!in_array($host,['127.0.0.1','localhost'],true)||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database']))throw new RuntimeException();
    $config=new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));
    $db=new AuthRepository(Connection::open($config));$files=new \Ficus\LocalFiles($job['root']);
    echo json_encode((new PhotoLifecycle($db,$files,new PhotoCleanupPolicy(),PhotoBackupProtection::isolated($files),new PhotoLifecycleCursor(base64_decode($job['key'],true))))->run($job['operation'],$job['owner']??null,true,$job['batch']??100,$job['seconds']??30),JSON_THROW_ON_ERROR);
}catch(Throwable){echo '{"error":"test_lifecycle_failed"}';exit(1);}
