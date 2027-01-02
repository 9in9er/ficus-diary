<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
ini_set('log_errors','0');
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\LocalFiles;
use Ficus\Next\{DeletionJournal,AccountDeletion,AccountDeletionWorker,AuthConfig,AuthRepository,Config,Connection,Migrations,PhotoBackupProtection,PhotoCleanupPolicy,PhotoLifecycleCursor};

try {
    $args=array_slice($argv,1);
    $command=array_shift($args);
    $options=[];
    foreach($args as $arg){
        if(!preg_match('/^--(owner|batch|seconds)=(.+)$/D',$arg,$match)||isset($options[$match[1]]))throw new InvalidArgumentException();
        $options[$match[1]]=$match[2];
    }
    if(!in_array($command,['status','run','retry-files','initialize','replay','check','confirm','restore'],true)||($command==='retry-files'&&!isset($options['owner'])))throw new InvalidArgumentException();
    if(in_array($command,['initialize','check','replay','confirm','restore'],true)&&$options)throw new InvalidArgumentException();
    foreach(['batch'=>[100,500],'seconds'=>[30,300]] as $key=>[$default,$max]){
        $value=$options[$key]??(string)$default;
        if(!ctype_digit($value)||strlen($value)>3||(int)$value<1||(int)$value>$max)throw new InvalidArgumentException();
        $options[$key]=(int)$value;
    }
}catch(Throwable){echo '{"error":"invalid_deletion_arguments"}'."\n";exit(2);}

try{
    $private=dirname(__DIR__,2);
    $isolated=getenv('FICUS_ACCOUNT_DELETION')==='isolated'&&getenv('FICUS_SQL_TESTS')==='isolated';
    if(is_file("$private/config.php")){
        if($isolated)throw new RuntimeException();
        $env=require "$private/config.php";
        foreach($env as $key=>$value){
            if(!preg_match('/^FICUS_[A-Z0-9_]+$/D',$key)||!is_string($value)||!putenv("$key=$value"))throw new RuntimeException();
        }
        putenv('FICUS_PUBLIC_ROOT='.dirname($private).'/public');
    }
    if(!$isolated&&(!isset($env['FICUS_ACCOUNT_DELETION'],$env['FICUS_SQL_READ_ONLY'],$env['FICUS_DB_SOCKET'])
        ||!in_array($env['FICUS_ACCOUNT_DELETION'],['production','recovery','operator','operator-recovery','beta-init','beta','beta-recovery'],true))){
        echo "{\"error\":\"account_deletion_disabled\"}\n";
        exit(2);
    }
    $mode=getenv('FICUS_ACCOUNT_DELETION');
    $config=Config::environment();
    $recovery=getenv('FICUS_SQL_READ_ONLY')==='1' && match($mode){
        'beta-init'=>$command==='initialize',
        'beta-recovery'=>in_array($command,['check','replay','status'],true),
        'recovery','operator-recovery'=>in_array($command,['initialize','check','replay','status','restore'],true),
        default=>false,
    };
    if($isolated?(!AccountDeletion::enabled($config)||!str_starts_with($config->database,'ficus_test_')
        ||!in_array($command,['status','run','retry-files'],true))
        :(!isset($env)||$config->unixSocket===null||getenv('FICUS_SQL_TESTS')!==false
            ||(!$recovery&&(!AccountDeletion::enabled($config)||!in_array($command,['status','run','retry-files','check','confirm'],true))))){
        echo '{"error":"account_deletion_disabled"}'."\n";exit(2);
    }
    if(!$isolated){
        if($options['batch']>100||$options['seconds']>30)throw new InvalidArgumentException();
        $lock=fopen(__FILE__,'rb');
        if(!flock($lock,LOCK_EX|LOCK_NB)){echo "{\"busy\":true}\n";exit(3);}
        if(is_file("$private/.deploy/lock")){
            $deploy=fopen("$private/.deploy/lock",'rb');
            if(!flock($deploy,LOCK_SH|LOCK_NB)){echo "{\"busy\":true}\n";exit(3);}
        }
    }
    $pdo=Connection::open($config);
    (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $db=new AuthRepository($pdo);
    if(!$isolated){
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=1, lock_wait_timeout=2, max_execution_time=3000');
        $journal=new DeletionJournal();
        if($command==='initialize'){
            if($db->execute('SELECT 1 FROM account_deletions LIMIT 1')->fetchColumn())throw new RuntimeException();
            $journal->initialize();
            if(DeletionJournal::operatorMode()){
                echo "{\"initialized\":true,\"ready\":false}\n";
                exit(0);
            }
        }
        if(in_array($command,['confirm','restore'],true)){
            if(!DeletionJournal::operatorMode())throw new RuntimeException();
            $journal->exchange($command,\Ficus\Next\DeletionApproval::pipe(...));
            echo "{\"verified\":true}\n";
            exit(0);
        }
        if($command==='replay'||$command==='run'){
            $replayed=AccountDeletion::replay($db,$journal,100);
            if($replayed){
                echo json_encode(['replayed'=>$replayed])."\n";
                exit(3);
            }
        }
        AccountDeletion::assertReady($db,$journal);
        if(DeletionJournal::operatorMode()&&$command!=='status'){
            try { $journal->entries(null,true); }
            catch(UnderflowException){
                echo "{\"error\":\"operator_export_required\"}\n";
                exit(3);
            }
        }
        if(in_array($command,['initialize','check','replay'],true)){
            echo "{\"ready\":true}\n";
            exit(0);
        }
        if($command!=='status'&&($env['FICUS_PHOTO_DELETION_AUTHORIZATION']??null)!=='approved-after-production-gates'){
            echo "{\"error\":\"photo_deletion_disabled\"}\n";
            exit(2);
        }
    }
    $files=new LocalFiles(getenv('FICUS_PHOTO_STORAGE_ROOT')?:'');
    if(!$isolated){
        $public=realpath(getenv('FICUS_PUBLIC_ROOT'));
        if(!$public||str_starts_with($files->root.DIRECTORY_SEPARATOR,$public.DIRECTORY_SEPARATOR))throw new RuntimeException();
    }
    $guard=$isolated?PhotoBackupProtection::isolated($files):PhotoBackupProtection::environment();
    $worker=new AccountDeletionWorker($db,$files,PhotoCleanupPolicy::environment(),$guard,new PhotoLifecycleCursor(AuthConfig::environment()->key));
    $owner=$options['owner']??null;
    $result=$command==='status'?$worker->status($owner):$worker->run($owner,$options['batch'],$options['seconds'],$command==='retry-files');
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    exit(empty($result['error'])?0:3);
}catch(Throwable){echo '{"error":"account_deletion_worker_failed"}'."\n";exit(1);}
