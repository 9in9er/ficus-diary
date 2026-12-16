<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
ini_set('log_errors','0');
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\LocalFiles;
use Ficus\Next\{AccountDeletion,AccountDeletionWorker,AuthConfig,AuthRepository,Config,Connection,Migrations,PhotoBackupProtection,PhotoCleanupPolicy,PhotoLifecycleCursor};

try {
    $args=array_slice($argv,1);
    $command=array_shift($args);
    $options=[];
    foreach($args as $arg){
        if(!preg_match('/^--(owner|batch|seconds)=(.+)$/D',$arg,$match)||isset($options[$match[1]]))throw new InvalidArgumentException();
        $options[$match[1]]=$match[2];
    }
    if(!in_array($command,['status','run','retry-files'],true)||($command==='retry-files'&&!isset($options['owner'])))throw new InvalidArgumentException();
    foreach(['batch'=>[100,500],'seconds'=>[30,300]] as $key=>[$default,$max]){
        $value=$options[$key]??(string)$default;
        if(!ctype_digit($value)||strlen($value)>3||(int)$value<1||(int)$value>$max)throw new InvalidArgumentException();
        $options[$key]=(int)$value;
    }
}catch(Throwable){echo '{"error":"invalid_deletion_arguments"}'."\n";exit(2);}

try{
    $config=Config::environment();
    if(!AccountDeletion::enabled($config)||!str_starts_with($config->database,'ficus_test_')){
        echo '{"error":"account_deletion_disabled"}'."\n";exit(2);
    }
    $pdo=Connection::open($config);
    (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $files=new LocalFiles(getenv('FICUS_PHOTO_STORAGE_ROOT')?:'');
    $worker=new AccountDeletionWorker(new AuthRepository($pdo),$files,PhotoCleanupPolicy::environment(),PhotoBackupProtection::isolated($files),new PhotoLifecycleCursor(AuthConfig::environment()->key));
    $owner=$options['owner']??null;
    $result=$command==='status'?$worker->status($owner):$worker->run($owner,$options['batch'],$options['seconds'],$command==='retry-files');
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    exit(empty($result['error'])?0:3);
}catch(Throwable){echo '{"error":"account_deletion_worker_failed"}'."\n";exit(1);}
