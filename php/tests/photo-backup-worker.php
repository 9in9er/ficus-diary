<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config,Connection,AuthRepository,PhotoBackupFiles,PhotoBackups,PhotoBackupProtection};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);$host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';
    if(PHP_SAPI!=='cli'||getenv('FICUS_SQL_TESTS')!=='isolated'||!in_array($host,['127.0.0.1','localhost'],true)||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database']))throw new RuntimeException();
    $config=new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));$db=new AuthRepository(Connection::open($config));$files=new \Ficus\LocalFiles($job['root']);PhotoBackupProtection::isolated($files);
    $backup=new PhotoBackups($db,$files,new PhotoBackupFiles($job['destination']));
    $callback=isset($job['gate'])?function(PDO $pdo)use($job){$q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$job['ready']]);$q=$pdo->prepare('SELECT GET_LOCK(?,5)');$q->execute([$job['gate']]);$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$job['gate']]);}:null;
    $result=match($job['action']){'capture'=>$backup->capture($job['id'],true,5000,30,$callback),'copy'=>$backup->copy($job['id'],true,500),'release'=>$backup->verify($job['id'],true,10000,30,true)};
    echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(Throwable){echo '{"error":"test_backup_failed"}';exit(1);}
