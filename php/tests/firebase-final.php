<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\{Firestore,LocalFiles};
use Ficus\Next\{Config,Connection,FirebaseMigrationPlan,FirebaseSnapshot,FinalMigration,Migrations,Validation};

if(getenv('FICUS_SQL_TESTS')!=='isolated'||getenv('FICUS_TEST_HOST')!=='127.0.0.1')exit(1);
$port=(int)getenv('FICUS_TEST_PORT');$password=getenv('FICUS_TEST_PASSWORD');
if($port<1||$port>65535||!is_string($password)||$password==='')exit(1);
$admin=new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",'root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$clientHost=$admin->query("SELECT SUBSTRING_INDEX(USER(),'@',-1)")->fetchColumn();
// The disposable MySQL service may see the runner's bridge address instead of loopback.
if(!is_string($clientHost)||!preg_match('/^[a-zA-Z0-9.:-]+$/D',$clientHost))throw new RuntimeException('Unexpected fixture client host');
$accountHost=$admin->quote($clientHost);
$suffix=bin2hex(random_bytes(6));$database='ficus_final_'.$suffix;$app='app_'.$suffix;$ro='ro_'.$suffix;
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-migration-'.$suffix;
function checkFinal(bool $value,string $label):void{if(!$value)throw new RuntimeException($label);echo "PASS $label\n";}
function rejectFinal(callable $work,string $label):void{try{$work();}catch(Throwable){checkFinal(true,$label);return;}throw new RuntimeException($label);}
function writeFinal(string $path,string $bytes):void{if(file_put_contents($path,$bytes)===false)throw new RuntimeException('fixture write');chmod($path,0600);}

try{
    mkdir($root,0700);mkdir($root.'/source-photos',0700);mkdir($root.'/target',0700);
    $realShape=PHP_OS_FAMILY!=='Windows';
    if($realShape){
        checkFinal(FirebaseSnapshot::realRoot($root)===$root,'private POSIX directory accepted');
        chmod($root,0755);clearstatcache(true,$root);
        rejectFinal(fn()=>FirebaseSnapshot::realRoot($root),'public POSIX directory rejected');
        chmod($root,0700);clearstatcache(true,$root);
        symlink($root,$root.'/alias');rejectFinal(fn()=>FirebaseSnapshot::realRoot($root.'/alias'),'symlink root rejected');unlink($root.'/alias');
        $env=getenv();$env['FICUS_SQL_READ_ONLY']='0';
        $child=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/firebase-final.php','apply',$root],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        if(!is_resource($child))throw new RuntimeException('CLI test unavailable');
        fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        checkFinal(proc_close($child)===2&&$error===''&&json_decode($output,true)===['error'=>'final_read_only_required'],'CLI requires closed mode');
    }
    $scope='`'.str_replace('_','\\_',$database).'`.*';
    $admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
    foreach([$app=>'SELECT, INSERT, UPDATE, DELETE',$ro=>'SELECT'] as $user=>$grants){
        $admin->exec("CREATE USER '$user'@$accountHost IDENTIFIED BY ".$admin->quote($password));
        $admin->exec("GRANT $grants ON $scope TO '$user'@$accountHost");
    }
    $rootConfig=new Config('127.0.0.1',$port,$database,'root',$password);
    (new Migrations(Connection::open($rootConfig),dirname(__DIR__).'/migrations'))->apply();
    $config=new Config('127.0.0.1',$port,$database,$app,$password);$pdo=Connection::open($config);
    $key=LocalFiles::prefix('alpha','ficus').'photos/'.LocalFiles::uuid().'.webp';
    $source=new LocalFiles($root.'/source-photos');
    $image=imagecreatetruecolor(64,64);ob_start();imagewebp($image);$bytes=ob_get_clean();imagedestroy($image);
    $source->accept($key,$bytes,strlen($bytes));
    $at='2026-01-01T00:00:00Z';$project=$realShape?'ficus-final-fixture':'demo-ficus-final';
    $datasets=[
        'accounts'=>[['uid'=>'alpha','email'=>'alpha@example.invalid','emailVerified'=>true,'disabled'=>false,'createdAt'=>$at]],
        'profiles'=>[['uid'=>'alpha','timezone'=>'Europe/Moscow','preferences'=>[]]],
        'plants'=>[['name'=>'projects/'.$project.'/databases/(default)/documents/plants/ficus','createTime'=>$at,'updateTime'=>$at,
            'fields'=>array_map(Firestore::encode(...),['userId'=>'alpha','name'=>'Fixture','photoKey'=>$key,'price'=>12.34])]],
        'care-events'=>[], 'photos'=>[['uid'=>'alpha','plantId'=>'ficus','variant'=>'original','key'=>$key,'size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)]],
    ];
    foreach($datasets as $name=>$rows)writeFinal($root.'/'.$name.'.ndjson',implode('',array_map(fn($row)=>Validation::json($row)."\n",$rows)));
    writeFinal($root.'/source.json',Validation::json(['format'=>FirebaseSnapshot::FORMAT,'snapshotId'=>bin2hex(random_bytes(16)),
        'projectId'=>$project,'readTime'=>$at,'authCapturedAt'=>$at,'coverage'=>['history'=>'complete','profiles'=>'complete'],
        'counts'=>array_map('count',$datasets)]));
    FirebaseSnapshot::seal($root,$realShape);$snapshot=new FirebaseSnapshot($root,$realShape,hash_file('sha256',$root.'/manifest.json'));
    $plan=new FirebaseMigrationPlan($snapshot,$config);$target=new LocalFiles($root.'/target');
    $receipt=['database'=>$database,'appUser'=>$app,'readUser'=>$ro,'ownerId'=>'alpha','frozen'=>true,'manifestSha256'=>$snapshot->digest,
        'readTime'=>$at,'warnings'=>$plan->warnings];$progress=$root.'/progress';
    $run=fn($mode,$approval=null)=>FinalMigration::run($mode,$pdo,$config,$snapshot,$target,$approval??$receipt,$progress);
    rejectFinal(fn()=>$run('apply',array_replace($receipt,['frozen'=>false])),'missing freeze rejected');
    rejectFinal(fn()=>$run('apply',array_replace($receipt,['manifestSha256'=>str_repeat('0',64)])),'wrong digest rejected');
    rejectFinal(fn()=>$run('apply',array_replace($receipt,['database'=>'different'])),'wrong target rejected');
    rejectFinal(fn()=>$run('apply',array_replace($receipt,['ownerId'=>'other'])),'wrong owner rejected');
    writeFinal($root.'/target/unexpected','fixture');
    rejectFinal(fn()=>$run('apply'),'nonempty target rejected');unlink($root.'/target/unexpected');
    checkFinal($run('dry-run')['sql']['inserted']===0&&!file_exists($progress),'dry run makes no progress marker');
    checkFinal($run('apply')['sql']['complete'],'final import and photo copy');
    checkFinal($run('apply')['sql']['complete']&&$run('verify')['photos']['reuse']===2,'resume and photo verification');
    rejectFinal(fn()=>$run('apply',array_replace($receipt,['readUser'=>'changed'])),'changed receipt blocks resume');
    $readConfig=new Config('127.0.0.1',$port,$database,$ro,$password);
    $export=FinalMigration::export(Connection::open($readConfig),$readConfig,$receipt);
    checkFinal(count($export['users'])===1&&count($export['plants'])===1&&!array_key_exists('password_hash',$export['users'][0]),'independent SELECT-only export');
    $pdo->exec("UPDATE plants SET name='changed'");rejectFinal(fn()=>$run('apply'),'changed target blocks resume');
    putenv('FICUS_AUTH_KEY_BASE64='.base64_encode(random_bytes(32)));putenv('FICUS_SQL_READ_ONLY=1');
    $api=(require dirname(__DIR__).'/next-bootstrap.php')($config);
    foreach([['POST','/api/v1/plants'],['PATCH','/api/v1/settings'],['PUT','/api/v1/photo-files'],['POST','/api/v1/account/deletion'],['POST','/api/v1/account/export']] as [$method,$path])
        checkFinal($api->handle($method,$path,[],[])['status']===503,'closed mode blocks '.$method.' '.$path);
    checkFinal($api->handle('GET','/api/v1/plants',[],[])['status']===401,'read still requires auth');
    checkFinal($api->handle('GET','/api/v1/plants/fixture/photo',[],[])['status']===401,'photo link read still requires auth');
    $session=$api->handle('GET','/api/v1/auth/session',[],[]);
    checkFinal($session['status']===200&&str_contains($session['headers']['Set-Cookie']??'','Secure'),'closed mode permits session bootstrap');
    checkFinal($api->handle('POST','/api/v1/auth/activation/start',[],[])['status']!==503,'closed mode permits activation route');
    putenv('FICUS_SQL_READ_ONLY=0');$api=(require dirname(__DIR__).'/next-bootstrap.php')($config);
    checkFinal($api->handle('POST','/api/v1/plants',[],[])['status']===401,'normal mode retains auth');
}finally{
    putenv('FICUS_SQL_READ_ONLY');putenv('FICUS_AUTH_KEY_BASE64');
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
    foreach([$app,$ro] as $user)$admin->exec("DROP USER IF EXISTS '$user'@$accountHost");
    if(is_dir($root)){
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}
        rmdir($root);
    }
}
