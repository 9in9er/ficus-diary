<?php
declare(strict_types=1);
$cliEnv=['FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$database,'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,'FICUS_API_ORIGIN'=>'https://localhost','FICUS_PHOTO_STORAGE_ROOT'=>$cr,'FICUS_SQL_TESTS'=>'isolated'];
$cli=function(array $args)use($cliEnv):array{
    $saved=[];foreach($cliEnv as $key=>$value){$saved[$key]=getenv($key);putenv($key.'='.$value);}
    try{
        $p=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/../bin/photo-cleanup.php',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Cleanup CLI unavailable');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);
        if($err!=='')throw new RuntimeException('Unsafe CLI output');return ['exit'=>$exit,'result'=>json_decode($out,true,32,JSON_THROW_ON_ERROR),'raw'=>$out];
    }finally{foreach($saved as $key=>$value)putenv($value===false?$key:$key.'='.$value);}
};
$r=$cli(['--owner=cleanup_owner','--batch=2']);check($r['result']['dry_run']===true&&$r['result']['found']<=2,'cleanup CLI defaults to bounded dry-run');
check(!str_contains($r['raw'],$cr)&&!str_contains($r['raw'],$config->password)&&!str_contains($r['raw'],$cs)&&!str_contains($r['raw'],'storage_key'),'cleanup CLI emits aggregates without private paths credentials capabilities or identities');
$r=$cli(['--all','--batch=1']);check($r['result']['dry_run']===true&&$r['result']['found']<=1,'cleanup CLI supports explicit global bounded scope');
$cliOwner='cleanup_cli_owner';(new \Ficus\Next\UserRepository($pdo))->create($cliOwner,'cleanup-cli@example.invalid');$repo->create($cliOwner,'cli_probe','Synthetic CLI deletion');
$cliKey=\Ficus\LocalFiles::prefix($cliOwner,'cli_probe').'photos/'.\Ficus\LocalFiles::uuid().'.webp';$cf->accept($cliKey,$cbytes,strlen($cbytes));\Ficus\Next\PhotoCleanupPolicy::enqueue($db,$cliOwner,'cli_probe',$cliKey,'superseded');
$db->execute('UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY WHERE user_id=?',[$cliOwner]);
$r=$cli(['--owner='.$cliOwner]);check($r['exit']===0&&$r['result']['ready']===1&&is_file($cf->path($cliKey)),'cleanup CLI without apply preserves eligible bytes');
$r=$cli(['--owner='.$cliOwner,'--apply']);check($r['exit']===0&&$r['result']['deleted']===1&&!file_exists($cf->path($cliKey)),'cleanup CLI explicit apply deletes only isolated owner fixture');
foreach([[],['--all','--owner=cleanup_owner'],['--all','--apply=false'],['--all','--batch=501'],['--all','--seconds=0'],['--all','--apply','--apply']] as $args)check($cli($args)['exit']===2,'cleanup CLI rejects ambiguous or invalid arguments');
// Brand-new root: dry-run must not even create a lock file or directory.
$emptyRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));mkdir($emptyRoot,0700);$emptyFiles=new \Ficus\LocalFiles($emptyRoot);
$emptyCleanup=new \Ficus\Next\PhotoCleanup($db,$emptyFiles,new \Ficus\Next\PhotoCleanupPolicy(),\Ficus\Next\PhotoBackupProtection::isolated($emptyFiles));
$emptyCleanup->run($cu,false,1);check(scandir($emptyRoot)===['.','..'],'cleanup dry-run creates no filesystem lock artifacts');rmdir($emptyRoot);
