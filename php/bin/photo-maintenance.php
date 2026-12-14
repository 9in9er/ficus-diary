<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config,Connection,AuthRepository,AuthConfig,Migrations,PhotoBackupFiles,PhotoBackups,PhotoBackupProtection,PhotoLifecycleCursor,PhotoStorageAudit,PhotoMaintenance,Validation};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $o=[];foreach(array_slice($argv,1) as $arg){if(!preg_match('/^--(operation|backup|owner|all|apply|hashes|batch|seconds|max-plants|max-items|cursor|confirm-cancel)(?:=(.*))?$/D',$arg,$m)||isset($o[$m[1]]))throw new RuntimeException();$o[$m[1]]=$m[2]??true;}
    $operation=$o['operation']??null;if(!in_array($operation,['capture','copy','verify','release','cancel','audit-references','audit-files','maintenance','schedule','status'],true))throw new RuntimeException();
    foreach(['all','apply','hashes'] as $flag)if(isset($o[$flag])&&$o[$flag]!==true)throw new RuntimeException();
    if(isset($o['owner'])){if(!is_string($o['owner']))throw new RuntimeException();Validation::id($o['owner']);}if(isset($o['owner'])&&isset($o['all']))throw new RuntimeException();
    if(in_array($operation,['maintenance','audit-references','audit-files'],true)&&isset($o['owner'])===isset($o['all']))throw new RuntimeException();
    if(in_array($operation,['audit-references','audit-files','schedule','status'],true)&&isset($o['apply']))throw new RuntimeException();
    foreach(['batch'=>[100,500],'seconds'=>[30,300],'max-plants'=>[1000,5000],'max-items'=>[2000,10000]] as $key=>[$default,$max]){$v=$o[$key]??(string)$default;if(!is_string($v)||!ctype_digit($v)||strlen($v)>5||(int)$v<1||(int)$v>$max)throw new RuntimeException();$o[$key]=(int)$v;}
    if(isset($o['cursor'])&&!is_string($o['cursor']))throw new RuntimeException();
    if(in_array($operation,['capture','copy','verify','release','cancel'],true)){
        $id=$o['backup']??($operation==='capture'?\Ficus\LocalFiles::uuid():null);if(!is_string($id))throw new RuntimeException();PhotoBackupFiles::id($id);
        if($operation==='cancel'&&isset($o['apply'])&&($o['confirm-cancel']??null)!==$id)throw new RuntimeException();
        if(isset($o['owner'])||isset($o['all']))throw new RuntimeException();
    }
}catch(Throwable){echo '{"error":"invalid_photo_maintenance_arguments"}'."\n";exit(2);}
try{
    if($operation==='schedule'){echo json_encode(PhotoMaintenance::schedule(),JSON_THROW_ON_ERROR)."\n";exit;}
    $config=Config::environment();$pdo=Connection::open($config);(new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();$db=new AuthRepository($pdo);
    $files=new \Ficus\LocalFiles(getenv('FICUS_PHOTO_STORAGE_ROOT')?:'');$cursor=new PhotoLifecycleCursor(AuthConfig::environment()->key);$guard=PhotoBackupProtection::environment();
    if(getenv('FICUS_SQL_TESTS')==='isolated'){if(!in_array($config->host,['127.0.0.1','localhost'],true)||!preg_match('/^ficus_test_[a-f0-9]+$/D',$config->database))throw new RuntimeException();$guard=PhotoBackupProtection::isolated($files);}
    $apply=isset($o['apply']);$owner=$o['owner']??null;
    if($operation==='status'){$scope=hash('sha256',$files->root.'|backup-status');$result=PhotoBackups::status($db,$o['batch'],$cursor->decode($scope,$o['cursor']??null)['after']??'');$result['cursor']=$result['after']===null?null:$cursor->encode($scope,['after'=>$result['after']]);unset($result['after']);}
    elseif($operation==='maintenance')$result=(new PhotoMaintenance($db,$files,$guard,$cursor))->run($owner,$apply,$o['batch'],$o['seconds'],$o['cursor']??null);
    elseif(str_starts_with($operation,'audit-'))$result=(new PhotoStorageAudit($db,$files,$cursor))->run(substr($operation,5),$owner,$o['batch'],$o['seconds'],$o['cursor']??null,isset($o['hashes']));
    else{
        $destination=new PhotoBackupFiles(getenv('FICUS_PHOTO_BACKUP_ROOT')?:'');$backup=new PhotoBackups($db,$files,$destination);
        $scope=hash('sha256',$files->root.'|backup-copy|'.$destination->root.'|'.$id);
        $result=match($operation){
            'capture'=>$backup->capture($id,$apply,$o['max-plants'],$o['seconds']),
            'copy'=>$backup->copy($id,$apply,$o['batch'],$o['seconds'],$cursor->decode($scope,$o['cursor']??null)['after']??''),
            'verify','release'=>$backup->verify($id,$apply,$o['max-items'],$o['seconds'],$operation==='release'),
            'cancel'=>$backup->cancel($id,$apply)
        };
        if(array_key_exists('after',$result)){$result['cursor']=$result['after']===null?null:$cursor->encode($scope,['after'=>$result['after']]);unset($result['after']);}
    }
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
}catch(Throwable){echo '{"error":"photo_maintenance_failed"}'."\n";exit(1);}
