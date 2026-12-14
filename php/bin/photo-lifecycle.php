<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthConfig,AuthRepository,Config,Connection,Migrations,PhotoCleanup,PhotoLifecycle,PhotoLifecycleCursor,PhotoCleanupPolicy,PhotoBackupProtection,Validation};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $options=[];foreach(array_slice($argv,1) as $arg){
        if(!preg_match('/^--(operation|owner|all|apply|batch|seconds|files|cursor)(?:=(.*))?$/D',$arg,$m)||isset($options[$m[1]]))throw new RuntimeException();$options[$m[1]]=$m[2]??true;
    }
    if(!in_array($options['operation']??null,['tickets','drafts','files','finalize','execute'],true)||isset($options['owner'])===isset($options['all']))throw new RuntimeException();
    if(isset($options['owner'])){if(!is_string($options['owner']))throw new RuntimeException();Validation::id($options['owner']);}
    foreach(['all','apply'] as $flag)if(isset($options[$flag])&&$options[$flag]!==true)throw new RuntimeException();
    foreach(['batch'=>[100,500],'seconds'=>[30,300],'files'=>[500,500]] as $key=>[$default,$max]){$v=$options[$key]??(string)$default;if(!is_string($v)||!ctype_digit($v)||strlen($v)>3||(int)$v<1||(int)$v>$max)throw new RuntimeException();$options[$key]=(int)$v;}
    if(isset($options['cursor'])&&(!is_string($options['cursor'])||$options['operation']==='execute'))throw new RuntimeException();
}catch(Throwable){echo '{"error":"invalid_lifecycle_arguments"}'."\n";exit(2);}
try{
    $config=Config::environment();$pdo=Connection::open($config);(new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $files=new \Ficus\LocalFiles(getenv('FICUS_PHOTO_STORAGE_ROOT')?:'');$backup=PhotoBackupProtection::environment();
    if(getenv('FICUS_SQL_TESTS')==='isolated'){
        if(!in_array($config->host,['127.0.0.1','localhost'],true)||!preg_match('/^ficus_test_[a-f0-9]+$/D',$config->database))throw new RuntimeException();
        $backup=PhotoBackupProtection::isolated($files);
    }
    $db=new AuthRepository($pdo);$policy=PhotoCleanupPolicy::environment();$owner=$options['owner']??null;$apply=isset($options['apply']);
    $result=$options['operation']==='execute'?(new PhotoCleanup($db,$files,$policy,$backup))->run($owner,$apply,$options['batch'],$options['seconds']):
        (new PhotoLifecycle($db,$files,$policy,$backup,new PhotoLifecycleCursor(AuthConfig::environment()->key)))->run($options['operation'],$owner,$apply,$options['batch'],$options['seconds'],$options['cursor']??null,$options['files']);
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";exit(($result['diagnostic']??0)>0?3:(($result['retry']??0)>0?4:0));
}catch(Throwable){echo '{"error":"photo_lifecycle_failed"}'."\n";exit(1);}
