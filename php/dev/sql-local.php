<?php
declare(strict_types=1);
// CLI-only synthetic fixture; never expose php/dev as a public webroot.
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthConfig,AuthRepository,Config,Connection,MailQueue,MailTransport,Migrations,PlantRepository,UserRepository};
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    if(getenv('FICUS_SQL_TESTS')!=='isolated')throw new RuntimeException('Isolated mode required');
    $private=realpath(getenv('FICUS_LOCAL_PRIVATE_DIR')?:'');
    $root=realpath(dirname(__DIR__,2));
    if(!$private||!str_starts_with(strtolower(str_replace('\\','/',$private).'/'),strtolower(str_replace('\\','/',$root).'/.tools/')))throw new RuntimeException('Use ignored worktree .tools private directory');
    $file=$private.'/runtime.json';$command=$argv[1]??'';
    if(in_array($command,['init','init-demo'],true)){
        if(file_exists($file))throw new RuntimeException('Fixture already exists');
        $host=getenv('FICUS_TEST_HOST');$port=(int)getenv('FICUS_TEST_PORT');$password=getenv('FICUS_TEST_PASSWORD');$username=getenv('FICUS_TEST_USER');
        if($host!=='127.0.0.1'||!$password||!$username||$port<1)throw new RuntimeException('Private loopback test config required');
        $database='ficus_frontend_'.bin2hex(random_bytes(6));
        $admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        if($command==='init-demo'){
            $normalize=static fn(string $path):string=>strtolower(rtrim(str_replace('\\','/',$path),'/'));
            if($normalize($admin->query('SELECT @@datadir')->fetchColumn())!==$normalize($private.'/mysql'))throw new RuntimeException('Demo MySQL directory mismatch');
        }
        $admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
        $values=['FICUS_DB_HOST'=>$host,'FICUS_DB_PORT'=>(string)$port,'FICUS_DB_NAME'=>$database,'FICUS_DB_USER'=>$username,'FICUS_DB_PASSWORD'=>$password,'FICUS_API_ORIGIN'=>'https://localhost:3443','FICUS_AUTH_KEY_BASE64'=>base64_encode(random_bytes(32))];
        file_put_contents($file,json_encode($values,JSON_THROW_ON_ERROR));chmod($file,0600);
    }
    $values=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    if(($values['FICUS_DB_HOST']??'')!=='127.0.0.1'||!preg_match('/^ficus_frontend_[a-f0-9]{12}$/D',$values['FICUS_DB_NAME']??'')||($values['FICUS_API_ORIGIN']??'')!=='https://localhost:3443')throw new RuntimeException('Synthetic fixture configuration required');
    foreach($values as $name=>$value)putenv($name.'='.$value);
    putenv('FICUS_SMTP_SEND_ENABLED=0');
    putenv('FICUS_PERMANENT_DELETE_ENABLED=0');
    if(!is_dir($private.'/photos'))mkdir($private.'/photos',0700);
    putenv('FICUS_PHOTO_STORAGE_ROOT='.$private.'/photos');
    $config=Config::environment();$pdo=Connection::open($config);
    $cli=static function(array $args,string $stdin='')use($private):void{
        $cmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');
        array_push($cmd,dirname(__DIR__).'/bin/auth.php',...$args);
        $env=array_merge(getenv(),['FICUS_CLI_PRIVATE_DIR'=>$private,'FICUS_PUBLIC_ROOT'=>realpath(dirname(__DIR__,2).'/public')]);
        $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        fwrite($pipes[0],$stdin);fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        if(proc_close($proc)!==0)throw new RuntimeException('Synthetic CLI failed');
    };
    if(in_array($command,['init','init-demo'],true)){
        (new Migrations($pdo,dirname(__DIR__).'/migrations'))->apply();
        $password=bin2hex(random_bytes(24));$cli(['first-admin','--email=local@example.invalid','--identity-confirmed'],$password."\n");
        if($command==='init-demo'){
            require __DIR__.'/sql-demo-data.php';
            (new SqlDemoData($pdo,$config,$private))->seed($password);
        }else{
            file_put_contents($private.'/account.txt',$password);chmod($private.'/account.txt',0600);
            (new UserRepository($pdo))->create('frontend_pending','pending@example.invalid');
            $cli(['activation','--uid=frontend_pending','--email=activated@example.invalid','--identity-confirmed','--output=activation.txt']);
        }
        // Registration remains closed until owner explicitly tests an invitation.
    }elseif($command==='invite'){
        $cli(['registration','--state=open','--limit=10']);$cli(['invite','--email=invited@example.invalid']);
    }elseif($command==='outbox'){
        $queue=new MailQueue(new AuthRepository($pdo),$config,AuthConfig::environment());
        $queue->work(new class($private) implements MailTransport{
            public function __construct(private string $directory){}
            public function send(array $message):void{
                if(!str_ends_with($message['to'],'@example.invalid'))throw new RuntimeException('Synthetic recipients only');
                $file=$this->directory.'/mail-'.bin2hex(random_bytes(8)).'.json';file_put_contents($file,json_encode($message,JSON_THROW_ON_ERROR));chmod($file,0600);
            }
        },100);
    }elseif($command==='seed-analytics-incomplete'){
        $db=new AuthRepository($pdo);$owner=$db->byEmail('local@example.invalid');
        $id=getenv('FICUS_LOCAL_PLANT_ID')?:'';
        if(!$owner||!preg_match('/^p_[a-f0-9]{64}$/D',$id))throw new RuntimeException('Synthetic history parent required');
        $changed=$db->execute('UPDATE plants SET care_history_version=0 WHERE user_id=? AND id=?',[$owner['id'],$id]);
        if($changed->rowCount()!==1)throw new RuntimeException('Synthetic history parent unavailable');
    }elseif($command==='seed-photo-measurement'){
        $db=new AuthRepository($pdo);$owner=$db->byEmail('local@example.invalid');$sourceId=getenv('FICUS_LOCAL_PLANT_ID')?:'';
        if(!$owner||!preg_match('/^p_[a-f0-9]{64}$/D',$sourceId))throw new RuntimeException('Synthetic photo source required');
        $repo=new PlantRepository($pdo);$source=$repo->get($owner['id'],$sourceId);
        $files=new \Ficus\LocalFiles($private.'/photos');
        $keys=['photoKey'=>$source['photo_key'],'photoThumbKey'=>$source['photo_thumb_key']];
        $files->metadata($owner['id'],$sourceId,$keys);
        for($i=0;$i<49;$i++){
            $id=sprintf('photo_measure_%02d',$i);$repo->create($owner['id'],$id,'Photo measurement '.$i);
            $copies=[];
            foreach($keys as $key){
                $copy=\Ficus\LocalFiles::prefix($owner['id'],$id).'photos/'.\Ficus\LocalFiles::uuid().'.webp';
                if(!copy($files->path($key),$files->path($copy,true)))throw new RuntimeException('Fixture copy failed');
                $copies[]=$copy;
            }
            $db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,photo_generation=1 WHERE user_id=? AND id=?',[...$copies,$owner['id'],$id]);
        }
    }elseif($command==='seed-care-bulk'){
        $db=new AuthRepository($pdo);$owner=$db->byEmail('local@example.invalid');if(!$owner)throw new RuntimeException('Synthetic operator required');
        $repo=new PlantRepository($pdo);
        for($i=0;$i<20;$i++){
            $id=sprintf('care_measure_%02d',$i);
            $repo->create($owner['id'],$id,'Care measure '.$i);
            $db->execute('UPDATE plants SET watering_settings=? WHERE user_id=? AND id=?',['{"mode":"fixed","fixedIntervalDays":1}',$owner['id'],$id]);
        }
    }elseif(in_array($command,['seed-lifecycle-reference','seed-lifecycle-pages'],true)){
        $db=new AuthRepository($pdo);$owner=$db->byEmail('local@example.invalid');if(!$owner)throw new RuntimeException('Synthetic operator required');
        if($command==='seed-lifecycle-reference'){
            $id=getenv('FICUS_LOCAL_PLANT_ID')?:'';if(!preg_match('/^p_[a-f0-9]{64}$/D',$id))throw new RuntimeException('Synthetic plant ID required');
            $changed=$db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,photo_generation=9,care_state=?,revision=revision+1 WHERE user_id=? AND id=?',['synthetic/lifecycle.webp','synthetic/lifecycle-thumb.webp','{"wateringLog":["2026-03-28"],"fertilizingLog":[],"soilCheckLog":[]}',$owner['id'],$id]);if($changed->rowCount()!==1)throw new RuntimeException('Synthetic parent missing');
        }else{
            $repo=new PlantRepository($pdo);foreach(['wishlist','trash','sold']as $state)for($i=0;$i<5;$i++){
                $id='life_measure_'.$state.'_'.$i;$repo->create($owner['id'],$id,'Lifecycle measure '.$state.' '.$i,'0.10','2026-03-29');
                $db->execute('UPDATE plants SET is_wishlisted=?,sold_at=?,sale_price=?,deleted_at=? WHERE user_id=? AND id=?',[(int)($state==='wishlist'),$state==='sold'?'2026-03-30':null,$state==='sold'?'0.30':null,$state==='trash'?'2026-03-31 00:00:00':null,$owner['id'],$id]);
            }
        }
    }elseif($command==='seed-collection'){
        $size=(int)getenv('FICUS_LOCAL_COLLECTION_SIZE');if(!in_array($size,[100,500,1000],true))throw new RuntimeException('Bounded synthetic size required');
        $db=new AuthRepository($pdo);$owner=$db->byEmail('local@example.invalid');if(!$owner)throw new RuntimeException('Synthetic operator required');
        $count=(int)$db->execute('SELECT COUNT(*) FROM plants WHERE user_id=?',[$owner['id']])->fetchColumn();
        $repo=new PlantRepository($pdo);
        $pdo->beginTransaction();try{for($i=$count;$i<$size;$i++)$repo->create($owner['id'],'measure_'.str_pad((string)$i,4,'0',STR_PAD_LEFT),'Контроль '.str_pad((string)$i,4,'0',STR_PAD_LEFT),'0.00','2026-03-29');$pdo->commit();}catch(Throwable $error){$pdo->rollBack();throw $error;}
    }elseif($command==='serve'){
        $cmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');
        array_push($cmd,'-S','127.0.0.1:8086',__DIR__.'/next-router.php');
        $proc=proc_open($cmd,[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes);exit(proc_close($proc));
    }elseif($command!=='init')throw new RuntimeException('Unknown local command');
    echo "Synthetic local operation completed.\n";
}catch(Throwable){fwrite(STDERR,"Synthetic local operation failed; private details suppressed.\n");exit(1);}
