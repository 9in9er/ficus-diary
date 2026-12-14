<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config,Connection,AuthRepository,PhotoCleanup,PhotoCleanupPolicy,PhotoBackupProtection};
ini_set('display_errors','0');ini_set('log_errors','0');
try {
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    $host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';
    if (getenv('FICUS_SQL_TESTS')!=='isolated'||!in_array($host,['127.0.0.1','localhost'],true)||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database'])) throw new RuntimeException();
    $config=new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));
    $db=new AuthRepository(Connection::open($config));$files=new \Ficus\LocalFiles($job['root']);
    if(isset($job['marker']))$db->execute('INSERT INTO cleanup_test_connections(id,connection_id) VALUES (?,CONNECTION_ID())',[(int)$job['marker']]);
    $backup=PhotoBackupProtection::isolated($files);
    echo json_encode((new PhotoCleanup($db,$files,new PhotoCleanupPolicy(),$backup))->run($job['owner']??null,true,$job['batch']??1,$job['seconds']??10),JSON_THROW_ON_ERROR);
} catch (Throwable) { echo '{"error":"test_cleanup_failed"}'; exit(1); }
