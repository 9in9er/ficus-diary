<?php
declare(strict_types=1);
// Dedicated, one-time local owner preview. Never serve php/dev as a webroot.
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\LocalFiles;
use Ficus\Next\{AuthAdmin,AuthConfig,AuthRepository,AuthService,CareProjection,Config,Connection,FirebaseMigrationError,FirebaseMigrationPlan,FirebaseSnapshot,FirebaseSqlImport,MailQueue,MailTransport,Migrations,Passwords,RateLimiter,SessionRepository};

try {
    if(PHP_OS_FAMILY!=='Windows'||getenv('FICUS_SQL_TESTS')!=='isolated'||($argv[1]??'')!=='import'||count($argv)!==2
        ||getenv('FICUS_TEST_HOST')!=='127.0.0.1'||getenv('FICUS_TEST_PORT')!=='33347'||getenv('FICUS_TEST_USER')!=='root')
        throw new RuntimeException('isolated_preview_required');
    $base=FirebaseSnapshot::realRoot(getenv('LOCALAPPDATA').'/FicusDiary/PrivateSnapshots');
    $private=FirebaseSnapshot::realRoot(getenv('FICUS_LOCAL_PRIVATE_DIR')?:'');
    if(dirname($private)!==$base||!in_array(basename($private),['migration-preview','migration-preview-recheck'],true)||file_exists($private.'/runtime.json'))
        throw new RuntimeException('fresh_preview_required');
    $sources=glob($base.'/owner-final-*',GLOB_ONLYDIR);
    if(count($sources)!==1)throw new RuntimeException('single_final_snapshot_required');
    $source=FirebaseSnapshot::realRoot($sources[0]);
    $receipt=json_decode(file_get_contents($source.'/final-verification.json'),true,40,JSON_THROW_ON_ERROR);
    $digest=$receipt['manifestSha256']??'';
    if(($receipt['format']??null)!=='ficus-owner-private-final/v1'||!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest)
        ||!str_contains(file_get_contents($source.'/manifest.sha256'),$digest)
        ||!hash_equals($receipt['photoInventorySha256']??'',hash_file('sha256',$source.'/photos.ndjson')))
        throw new RuntimeException('final_receipt_invalid');
    $snapshot=new FirebaseSnapshot($source,true,$digest);
    if($snapshot->manifest['counts']!==$receipt['sourceCounts']||$snapshot->manifest['counts']['accounts']!==1
        ||$snapshot->manifest['coverage']!==['history'=>'complete','profiles'=>'complete'])
        throw new RuntimeException('final_receipt_mismatch');

    $database='ficus_migration_'.bin2hex(random_bytes(6));
    $config=FirebaseSqlImport::config($database);
    $plan=new FirebaseMigrationPlan($snapshot,$config);
    $counts=array_map('count',$plan->rows);
    if($counts!==$receipt['dry']['targetCounts']||$plan->warnings!==$receipt['dry']['warnings']
        ||$plan->photos->check(null)!==$receipt['check']['photos'])throw new RuntimeException('final_plan_mismatch');
    $admin=new PDO("mysql:host={$config->host};port={$config->port};charset=utf8mb4",$config->username,$config->password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $normalize=static fn(string $path):string=>strtolower(rtrim(str_replace('\\','/',$path),'/'));
    if($normalize($admin->query('SELECT @@datadir')->fetchColumn())!==$normalize($private.'/mysql')
        ||$admin->query('SELECT @@bind_address')->fetchColumn()!=='127.0.0.1')throw new RuntimeException('preview_database_mismatch');
    $admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
    $pdo=Connection::open($config);
    $migrations=new Migrations($pdo,dirname(__DIR__).'/migrations');
    $migrations->apply();$migrations->assertCompatible();
    $db=new AuthRepository($pdo);
    $import=new FirebaseSqlImport($db,$plan);
    $dry=$import->run('dry-run');
    if($dry['conflict']||array_sum(array_column($dry['tables'],'actual'))!==0)throw new RuntimeException('empty_database_required');
    mkdir($private.'/photos');
    $target=new LocalFiles(FirebaseSnapshot::realRoot($private.'/photos'));
    $copied=$plan->photos->check($target,false,true);
    $plan->photos->check($target,true);
    $applied=$import->run('apply');
    $verified=$import->run('verify');
    $photos=$plan->photos->check($target,true);
    if(!$applied['complete']||!$verified['complete']||$photos['reuse']!==$snapshot->manifest['counts']['photos'])
        throw new RuntimeException('preview_verification_failed');
    $owner=reset($plan->rows['users']);
    $projection=new CareProjection($db);$projectionMatches=0;
    foreach($plan->rows['plants'] as $plant){
        if($projection->build($owner['id'],$plant['id'])!=json_decode($plant['care_state'],true,40,JSON_THROW_ON_ERROR))
            throw new RuntimeException('projection_mismatch');
        $projectionMatches++;
    }
    $state=$pdo->query('SELECT SUM(deleted_at IS NULL AND is_wishlisted=0) collection_count,SUM(deleted_at IS NULL AND is_wishlisted=1) wishlist_count,SUM(deleted_at IS NOT NULL AND is_wishlisted=0) collection_trash,SUM(deleted_at IS NOT NULL AND is_wishlisted=1) wishlist_trash,SUM(sold_at IS NOT NULL) sold_count,SUM(hidden) hidden_count,SUM(external_photo_url IS NOT NULL) external_photos FROM plants')->fetch();
    $tombstones=(int)$pdo->query('SELECT COUNT(*) FROM care_events WHERE deleted=1')->fetchColumn();
    $result=['counts'=>$counts,'warnings'=>$plan->warnings,'copy'=>$copied,'photos'=>$photos,'apply'=>$applied,'verify'=>$verified,'states'=>$state,'tombstones'=>$tombstones,'projectionMatches'=>$projectionMatches];
    file_put_contents($private.'/migration-verification.json',json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));

    $runtime=['FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$database,'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,'FICUS_API_ORIGIN'=>'https://localhost:3443','FICUS_AUTH_KEY_BASE64'=>base64_encode(random_bytes(32))];
    foreach($runtime as $name=>$value)putenv($name.'='.$value);
    $config=Config::environment();$security=AuthConfig::environment();
    $queue=new MailQueue($db,$config,$security);
    // The owner confirmed the exact scoped identity for this local trial.
    // Use both existing activation proofs with a private file-only delivery transport.
    if($owner['status']!=='pending_activation'||$owner['email_verified_at']!==null)throw new RuntimeException('pending_owner_required');
    $operator=new AuthAdmin($db,$queue,$config,$security);
    $grant=$operator->activation($owner['id'],$owner['email'],true);
    $auth=new AuthService($db,new SessionRepository($pdo,$config,$security),new Passwords(),$queue,new RateLimiter($pdo),$config,$security);
    $auth->startActivation($grant,$owner['email'],'127.0.0.1');
    $mailFile=$private.'/activation-mail.json';
    $delivery=$queue->work(new class($mailFile,$owner['email_normalized']) implements MailTransport {
        public function __construct(private string $file,private string $email){}
        public function send(array $message):void {
            if($message['to']!==$this->email||!str_contains($message['text'],'#purpose=activation_email&token='))throw new RuntimeException('local_activation_only');
            $stream=fopen($this->file,'xb');if(!$stream)throw new RuntimeException('private_mail_exists');
            try{fwrite($stream,json_encode($message,JSON_THROW_ON_ERROR));}finally{fclose($stream);}
        }
    },1);
    if($delivery['sent']!==1)throw new RuntimeException('local_activation_delivery_failed');
    $mail=json_decode(file_get_contents($mailFile),true,32,JSON_THROW_ON_ERROR);
    if(!preg_match('/#purpose=activation_email&token=([a-f0-9]{64})\b/',$mail['text'],$matches))throw new RuntimeException('local_activation_proof_missing');
    $password=bin2hex(random_bytes(24));
    $login=['email'=>$owner['email_normalized'],'password'=>$password];
    file_put_contents($private.'/local-login.json',json_encode($login,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    $auth->finishActivation($grant,$matches[1],$password,'127.0.0.1');
    file_put_contents($private.'/runtime.json',json_encode($runtime,JSON_THROW_ON_ERROR));
    echo "Private preview imported and verified.\n";
} catch(FirebaseMigrationError $e){
    fwrite(STDERR,"Preview migration failed: {$e->codeName}\n");exit(1);
} catch(Throwable $e){
    fwrite(STDERR,"Private migration preview failed; details suppressed.\n");exit(1);
}
