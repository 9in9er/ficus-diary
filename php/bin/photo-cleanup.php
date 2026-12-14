<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthRepository,Config,Connection,Migrations,PhotoCleanup,PhotoCleanupPolicy,PhotoBackupProtection};
ini_set('display_errors','0'); ini_set('log_errors','0');
$options=[];
try {
    foreach (array_slice($argv,1) as $arg) {
        if (!preg_match('/^--(owner|all|apply|batch|seconds)(?:=(.*))?$/D',$arg,$m) || isset($options[$m[1]])) throw new RuntimeException();
        $options[$m[1]]=$m[2]??true;
    }
    if (isset($options['owner'])===isset($options['all']) || (isset($options['owner'])&&!is_string($options['owner']))) throw new RuntimeException();
    foreach (['all','apply'] as $flag) if (isset($options[$flag])&&$options[$flag]!==true) throw new RuntimeException();
    foreach (['batch'=>[100,500],'seconds'=>[30,300]] as $key=>[$default,$max]) {
        $value=$options[$key]??(string)$default;
        if (!is_string($value)||!ctype_digit($value)||strlen($value)>3||(int)$value<1||(int)$value>$max) throw new RuntimeException();
        $options[$key]=(int)$value;
    }
} catch (Throwable) { echo '{"error":"invalid_cleanup_arguments"}'."\n"; exit(2); }
try {
    $config=Config::environment(); $pdo=Connection::open($config);
    (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $files=new \Ficus\LocalFiles(getenv('FICUS_PHOTO_STORAGE_ROOT')?:'');
    $backup=PhotoBackupProtection::environment();
    if (getenv('FICUS_SQL_TESTS')==='isolated') {
        if (!in_array($config->host,['127.0.0.1','localhost'],true) || !preg_match('/^ficus_test_[a-f0-9]+$/D',$config->database)) throw new RuntimeException();
        $backup=PhotoBackupProtection::isolated($files);
    }
    $result=(new PhotoCleanup(new AuthRepository($pdo),$files,PhotoCleanupPolicy::environment(),$backup))->run($options['owner']??null,isset($options['apply']),$options['batch'],$options['seconds']);
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    exit($result['diagnostic']>0?3:($result['retry']>0||$result['protected_backup']>0?4:0));
} catch (Throwable) { echo '{"error":"photo_cleanup_failed"}'."\n"; exit(1); }
