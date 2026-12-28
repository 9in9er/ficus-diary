<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\LocalFiles;
use Ficus\Next\{Config,Connection,FirebaseMigrationError,FirebaseSnapshot,FinalMigration,Validation};

try{
    if(count($argv)!==3||!in_array($argv[1],['dry-run','apply','verify','export'],true)||PHP_OS_FAMILY==='Windows')
        throw new FirebaseMigrationError('final_cli_arguments');
    if(getenv('FICUS_SQL_READ_ONLY')!=='1')throw new FirebaseMigrationError('final_read_only_required');
    $mode=$argv[1];$root=FirebaseSnapshot::realRoot($argv[2]);
    $file=$root.'/approval.json';$stat=@lstat($file);
    if(!$stat||($stat['mode']&0170000)!==0100000||($stat['mode']&0077)!==0||$stat['nlink']!==1||$stat['size']>32768)
        throw new FirebaseMigrationError('final_receipt_required');
    $receipt=json_decode(file_get_contents($file),true,40,JSON_THROW_ON_ERROR);
    FirebaseSnapshot::keys($receipt,['format','frozen','database','appUser','readUser','socket','sourceRoot','photoRoot',
        'publicRoot','ownerId','manifestSha256','readTime','warnings']);
    if($receipt['format']!=='ficus-final-cutover/v1'||$receipt['frozen']!==true
        ||!preg_match('/^[a-f0-9]{64}$/D',$receipt['manifestSha256'])||$receipt['appUser']===$receipt['readUser']
        ||!is_array($receipt['warnings']))throw new FirebaseMigrationError('final_receipt_mismatch');
    $source=FirebaseSnapshot::realRoot($receipt['sourceRoot']);$photos=FirebaseSnapshot::realRoot($receipt['photoRoot']);
    $public=realpath($receipt['publicRoot']);
    if(!$public||$public!==$receipt['publicRoot']||$public!==getenv('FICUS_PUBLIC_ROOT')||!is_dir($public))
        throw new FirebaseMigrationError('final_public_root_required');
    $paths=[$root,$source,$photos,$public];
    foreach($paths as $i=>$a)foreach($paths as $j=>$b){
        if($i!==$j&&($a===$b||str_starts_with($a,$b.'/')))throw new FirebaseMigrationError('final_paths_overlap');
    }
    $config=Config::environment();
    if($config->unixSocket===null||$config->unixSocket!==$receipt['socket'])throw new FirebaseMigrationError('final_socket_required');
    $snapshot=new FirebaseSnapshot($source,true,$receipt['manifestSha256']);
    if($snapshot->manifest['readTime']!==$receipt['readTime'])throw new FirebaseMigrationError('final_receipt_mismatch');
    $pdo=Connection::open($config);$progress=$root.'/import-progress';
    if($mode==='export'){
        if(!FinalMigration::matchesMarker($progress.'.verified',hash('sha256',Validation::json($receipt))))
            throw new FirebaseMigrationError('final_progress_required');
        $data=FinalMigration::export($pdo,$config,$receipt);
        $bytes=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
        $out=fopen($root.'/sql-audit.json','xb');
        if(!$out)throw new FirebaseMigrationError('final_export_exists');
        try{chmod($root.'/sql-audit.json',0600);if(fwrite($out,$bytes)!==strlen($bytes)||!fflush($out)||!fsync($out))
            throw new FirebaseMigrationError('final_export_failed');}finally{fclose($out);}
        echo json_encode(['exported'=>array_map('count',$data),'sha256'=>hash('sha256',$bytes)],JSON_THROW_ON_ERROR)."\n";
    }else{
        $result=FinalMigration::run($mode,$pdo,$config,$snapshot,new LocalFiles($photos),$receipt,$progress);
        echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    }
}catch(FirebaseMigrationError $e){echo json_encode(['error'=>$e->codeName],JSON_THROW_ON_ERROR)."\n";exit(2);}
catch(Throwable){echo '{"error":"final_migration_failed"}'."\n";exit(1);}
