<?php
declare(strict_types=1);

use Ficus\LocalFiles;
use Ficus\Next\{Api,AuthAdmin,AuthConfig,AuthRepository,AuthService,Config,Connection,HttpError,MailQueue,MailTransport,Migrations,Passwords,PhotoBackupFiles,PhotoBackupProtection,PhotoBackups,PhotoCleanup,PhotoCleanupPolicy,RateLimiter,SessionRepository,Tokens};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_time_limit(90);
require dirname(__DIR__).'/vendor/autoload.php';

final class SmokeReport
{
    public string $stage = 'bootstrap';
    public int $passed = 0;
    public int $skipped = 0;
    public array $timings = [];
    private float $start;
    public function __construct() { $this->start = microtime(true); }
    public function check(bool $ok, string $label): void
    {
        $this->stage = $label;
        if (!$ok || microtime(true)-$this->start > 85) throw new RuntimeException('check failed');
        ++$this->passed;
        echo "PASS $label\n";
    }
    public function measure(string $label, callable $work): mixed
    {
        $this->stage = $label;
        $start = microtime(true);
        $result = $work();
        $this->timings[$label] = round((microtime(true)-$start)*1000, 2);
        return $result;
    }
    public function denied(callable $work, string $label, ?int $mysqlCode = null): void
    {
        $this->stage = $label;
        try { $work(); }
        catch (RuntimeException $e) {
            $this->check($mysqlCode === null || ($e instanceof PDOException && ($e->errorInfo[1]??null) === $mysqlCode), $label);
            return;
        }
        throw new RuntimeException('expected rejection');
    }
    public function skip(string $label): void { ++$this->skipped; echo "SKIP $label\n"; }
    public function elapsed(): float { return round((microtime(true)-$this->start)*1000, 2); }
}

final class SmokeMail implements MailTransport
{
    private array $messages = [];
    public function send(array $message): void
    {
        if (!in_array($message['to']??null, ['smoke-admin@example.invalid','smoke-member@example.invalid'], true)) throw new RuntimeException('unexpected mail recipient');
        if (count($this->messages)>=10) throw new RuntimeException('mail budget');
        $this->messages[] = $message;
    }
    public function token(string $purpose): string
    {
        foreach (array_reverse($this->messages) as $message) {
            if ($message['to']==='smoke-member@example.invalid' && preg_match('/purpose='.preg_quote($purpose,'/').'&token=([a-f0-9]{64})/', $message['text'], $m)) return $m[1];
        }
        throw new RuntimeException('synthetic token missing');
    }
}

/** Execute real API adapters in-process; no network, server, cookies on disk or request logging in output. */
final class SmokeApi
{
    public function __construct(private Api $api, private SmokeReport $r, private array $session) {}
    public function call(string $label,string $method,string $url,array|string $input=[],?int $revision=null,?string $key=null,int $status=200): array
    {
        $parts=parse_url($url);
        if (!$parts || (isset($parts['host']) && ($parts['host']!=='localhost'||($parts['scheme']??'')!=='https'))) throw new RuntimeException('unexpected API origin');
        $path=$parts['path'];$query=[];parse_str($parts['query']??'',$query);
        $headers=['Origin'=>'https://localhost','Content-Type'=>is_string($input)?'image/webp':'application/json','X-CSRF-Token'=>$this->session['csrf'], 'Idempotency-Key'=>$key??Tokens::generate()];
        if($revision!==null)$headers['If-Match']=(string)$revision;
        $body=$method==='GET'?'':(is_string($input)?$input:json_encode((object)$input,JSON_THROW_ON_ERROR));
        $reply=$this->r->measure($label,fn()=>$this->api->handle($method,$path,$headers,[SessionRepository::COOKIE=>$this->session['token']],$query,$body));
        if($reply['status']!==$status){$this->r->stage=$label.'_status_'.$reply['status'];throw new RuntimeException('unexpected status');}
        $this->r->check(true,$label);
        if(isset($reply['stream'])){
            try{$bytes=stream_get_contents($reply['stream'],LocalFiles::MAX_BYTES+1);}finally{fclose($reply['stream']);}
            return ['bytes'=>$bytes];
        }
        return $reply['body']['data']??$reply['body'];
    }
    public function plant(string $id,string $label='plant_read'): array { return $this->call($label,'GET','/api/v1/plants/'.$id); }
    public function edit(string $label,string $id,array $fields):array {return $this->call($label,'PATCH','/api/v1/plants/'.$id,$fields,$this->plant($id,$label.'_read')['revision']);}
}

function dbConnection(string $database,string $role): array
{
    $user=T10bInspection::prefix($database).'_t10'.$role;
    $password=getenv('T10_'.strtoupper($role).'_PASSWORD');
    if(!is_string($password)||$password==='')throw new RuntimeException('credentials required');
    putenv('FICUS_DB_USER='.$user);putenv('FICUS_DB_PASSWORD='.$password);
    $config=Config::environment();
    if($config->database!==$database)throw new RuntimeException('database mismatch');
    $pdo=Connection::open($config);
    $transport=$config->unixSocket!==null?'UNIX socket':'TCP/IP';
    if(stripos((string)$pdo->getAttribute(PDO::ATTR_CONNECTION_STATUS),$transport)===false)throw new RuntimeException('transport mismatch');
    T10bInspection::assertRole($pdo,$database,$role);
    (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
    $pdo->exec('SET SESSION lock_wait_timeout=2');
    return [$pdo,$config];
}

function freshSchema(PDO $pdo): array
{
    $tables=[...T10bInspection::TABLES,'admin_actions','account_export_pins','account_deletions'];sort($tables);
    $actual=$pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN);
    if($actual!==$tables)throw new RuntimeException('unexpected table inventory');
    $expected=array_fill_keys($tables,0);$expected['auth_policy']=1;$expected['schema_migrations']=16;
    foreach($tables as $table)if((int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()!==$expected[$table])throw new RuntimeException('test schema not pristine');
    if((int)$pdo->query('SELECT COUNT(*) FROM auth_policy WHERE id=1 AND registration_open=0 AND beta_limit=15')->fetchColumn()!==1)throw new RuntimeException('policy not pristine');
    return $tables;
}

function privateDirectory(string $path): string
{
    $real=realpath($path);
    if(!$real||$real!==$path||is_link($path)||!is_dir($path)||!is_writable($path))throw new RuntimeException('invalid private directory');
    if(PHP_OS_FAMILY!=='Windows' && ((fileperms($real)&0777)!==0700 || (function_exists('posix_geteuid')&&fileowner($real)!==posix_geteuid())))throw new RuntimeException('private directory permissions');
    return $real;
}

function imageFixture(): string
{
    $image=imagecreatetruecolor(640,480);
    if(!$image)throw new RuntimeException('GD unavailable');
    imagefill($image,0,0,imagecolorallocate($image,80,150,90));
    imagefilledrectangle($image,10,20,200,300,imagecolorallocate($image,230,200,50));
    ob_start();
    try { if(!imagewebp($image,null,80))throw new RuntimeException('WebP encode failed');return (string)ob_get_contents(); }
    finally { ob_end_clean();imagedestroy($image); }
}

function filesystemSmoke(SmokeReport $r,AuthRepository $db,LocalFiles $files,string $scratch,string $owner,string $plant,string $bytes): void
{
    $temp=$scratch.'/atomic.tmp';$named=$scratch.'/atomic.ready';
    $r->stage='filesystem_temp';$h=fopen($temp,'xb');if(!$h)throw new RuntimeException('temp create');
    try{$r->check(fwrite($h,'fixture')===7&&fflush($h)&&fsync($h),'filesystem_fsync');}finally{fclose($h);}
    $r->check(rename($temp,$named)&&!file_exists($temp)&&file_get_contents($named)==='fixture','filesystem_atomic_rename');
    $files->locked($owner,$plant,function()use($r,$files,$owner,$plant){
        $r->denied(fn()=>$files->locked($owner,$plant,static fn()=>null,microtime(true)+0.08),'filesystem_flock_contention');
    });
    $r->check($files->locked($owner,$plant,static fn()=>true,microtime(true)+0.5),'filesystem_lock_reacquire');
    $r->denied(fn()=>$files->path('../outside.webp',true),'filesystem_traversal_rejected');
    $key=LocalFiles::prefix($owner,$plant).'uploads/'.LocalFiles::uuid().'.webp';
    $files->locked($owner,$plant,fn()=>PhotoBackupProtection::fence($db,function()use($r,$files,$key,$bytes,$scratch){
        $files->accept($key,$bytes,strlen($bytes));$files->accept($key,$bytes,strlen($bytes));
        $r->denied(fn()=>$files->accept($key,$bytes.'x',strlen($bytes)+1),'filesystem_immutable_write_rejects_change');
        $path=$files->path($key);$alias=$scratch.'/hardlink';
        if(PHP_OS_FAMILY!=='Windows'){
            $r->check(link($path,$alias),'filesystem_hardlink');
            $r->denied(fn()=>$files->cleanupFile($key,true),'filesystem_hardlink_cleanup_denied');
            $r->check(is_file($path)&&unlink($alias),'filesystem_remove_fixture_alias');
        }else $r->skip('Linux_hardlink_cleanup_required');
        $r->check(!$files->cleanupFile($key,false)['missing']&&is_file($path),'filesystem_cleanup_dry_run');
        $r->check(!$files->cleanupFile($key,true)['missing']&&!file_exists($path)&&$files->cleanupFile($key,true)['missing'],'filesystem_cleanup_retry_idempotent');
    }));
    if(PHP_OS_FAMILY==='Windows'){$r->skip('Linux_file_directory_symlink_required');return;}
    $probe=LocalFiles::prefix($owner,$plant).'photos/'.LocalFiles::uuid().'.webp';
    $path=$files->path($probe,true);
    $r->check(symlink($named,$path),'filesystem_create_synthetic_file_symlink');
    try{$r->denied(fn()=>$files->openRead($probe),'filesystem_file_symlink_escape_denied');}finally{unlink($path);}
    $prefix=LocalFiles::prefix($owner,'smoke_dir_escape');$dir=$files->root.'/'.rtrim($prefix,'/');
    $r->check(symlink($scratch,$dir),'filesystem_create_synthetic_directory_symlink');
    try{$r->denied(fn()=>$files->path($prefix.'photos/'.LocalFiles::uuid().'.webp',true),'filesystem_directory_symlink_escape_denied');}finally{unlink($dir);}
    $r->check(file_get_contents($named)==='fixture','filesystem_outside_fixture_preserved');
}

function runSmoke(SmokeReport $r,PDO $pdo,Config $config,PDO $readOnly,string $storage,string $scratch,string $backupRoot): void
{
    $r->denied(fn()=>$pdo->exec('CREATE TABLE t10b_smoke_ddl_probe(id INT)'), 'runtime_ddl_denied',1142);
    $r->denied(fn()=>$readOnly->exec('UPDATE auth_policy SET registration_open=registration_open WHERE id=1'),'verifier_write_denied',1142);
    $secret=new AuthConfig(random_bytes(32));putenv('FICUS_AUTH_KEY_BASE64='.base64_encode($secret->key));
    putenv('FICUS_PHOTO_STORAGE_ROOT='.$storage);putenv('FICUS_PERMANENT_DELETE_ENABLED=0');
    putenv('FICUS_ACCOUNT_DELETION=0');putenv('FICUS_SQL_TESTS');putenv('FICUS_SMTP_SEND_ENABLED=0');putenv('FICUS_PHOTO_DELETION_AUTHORIZATION');
    ini_set('error_log',$scratch.'/adapter.log');
    $db=new AuthRepository($pdo);$queue=new MailQueue($db,$config,$secret);$mail=new SmokeMail();
    $sessions=new SessionRepository($pdo,$config,$secret);$passwords=new Passwords();
    $auth=new AuthService($db,$sessions,$passwords,$queue,new RateLimiter($pdo),$config,$secret);$admin=new AuthAdmin($db,$queue,$config,$secret);
    $adminEmail='smoke-admin@example.invalid';$memberEmail='smoke-member@example.invalid';$pass=bin2hex(random_bytes(24));$pass2=bin2hex(random_bytes(24));
    $r->measure('admin_bootstrap',fn()=>$admin->firstAdmin($adminEmail,$pass));
    $owner=$db->byEmail($adminEmail);
    $r->check($owner['status']==='active'&&$owner['email_verified_at']!==null&&password_get_info($owner['password_hash'])['algoName']==='argon2id'&&$passwords->verify($pass,$owner['password_hash']),'admin_active_argon2id_verify');
    $admin->invite($memberEmail);$queue->work($mail,5);$invite=$mail->token('invitation');
    $auth->register($sessions->anonymous()['token'],$invite,$memberEmail,$pass2,'127.0.0.11');
    $r->check(!$db->byEmail($memberEmail),'closed_registration_denies_invite');
    $admin->registration(true,1);
    try{
        $auth->register($sessions->anonymous()['token'],$invite,$memberEmail,$pass2,'127.0.0.12');
        $r->check(!$db->byEmail($memberEmail),'registration_capacity');
        $admin->registration(true,2);
        $auth->register($sessions->anonymous()['token'],$invite,$memberEmail,$pass2,'127.0.0.13');
        $member=$db->byEmail($memberEmail);$r->check($member&&$member['email_verified_at']===null,'invite_creates_unverified_member');
        $queue->work($mail,5);$verify=$mail->token('verify_email');$auth->verifyEmail($verify,'127.0.0.14');
        $r->denied(fn()=>$auth->verifyEmail($verify,'127.0.0.14'),'verification_token_single_use');
    }finally{$admin->registration(false,15);}
    $member=$db->byEmail($memberEmail);
    $r->check($member['email_verified_at']!==null&&$member['role']==='member'&&password_get_info($member['password_hash'])['algoName']==='argon2id','member_verified_argon2id');
    $anon=$sessions->anonymous();$login=$r->measure('login',fn()=>$auth->login($anon['token'],$adminEmail,$pass,'127.0.0.15'))['session'];
    $other=$auth->login($sessions->anonymous()['token'],$memberEmail,$pass2,'127.0.0.16')['session'];
    $r->check($sessions->resolve($login['token'])['user_id']===$owner['id']&&$sessions->resolve($other['token'])['user_id']===$member['id'],'two_server_sessions');
    $r->denied(fn()=>$sessions->resolve($anon['token'],true),'anonymous_session_rotated');

    $factory=require dirname(__DIR__).'/next-bootstrap.php';
    $api=new SmokeApi($factory($config),$r,$login);$foreign=new SmokeApi($factory($config),$r,$other);
    $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
    $key=Tokens::generate();$form=['name'=>'Synthetic fern','price'=>'10.10','acquiredAt'=>$today,'wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>7]];
    $created=$api->call('create_plant','POST','/api/v1/plants',$form,null,$key,201);$id=$created['id'];$path='/api/v1/plants/'.$id;
    $r->check($api->call('create_replay','POST','/api/v1/plants',$form,null,$key,201)===$created,'idempotent_create_receipt');
    $api->call('changed_replay_conflict','POST','/api/v1/plants',[...$form,'name'=>'Different'],null,$key,409);
    $otherId=$foreign->call('other_create','POST','/api/v1/plants',['name'=>'Synthetic other'],null,null,201)['id'];
    $foreign->call('foreign_plant_hidden','GET',$path,[],null,null,404);
    $api->call('foreign_plant_mutation_denied','PATCH','/api/v1/plants/'.$otherId,['name'=>'Denied'],1,null,404);
    $edit=$api->call('patch_plant','PATCH',$path,['description'=>'Synthetic detail'],1);
    $api->call('stale_revision_conflict','PATCH',$path,['name'=>'Stale'],1,null,409);
    $r->check($api->plant($id)['description']==='Synthetic detail','edit_persisted');
    $note=$api->call('append_note','POST',$path.'/notes',['text'=>'Synthetic note'],null,null,201);
    $r->check($api->call('read_notes','GET',$path.'/notes')['items'][0]['text']==='Synthetic note','note_content');
    $foreign->call('foreign_notes_hidden','GET',$path.'/notes',[],null,null,404);
    $wish=$api->call('create_wishlist','POST','/api/v1/plants',['name'=>'Synthetic wish','isWishlisted'=>true,'price'=>'20.10'],null,null,201)['id'];$wp='/api/v1/plants/'.$wish;
    $acquire=$api->call('wishlist_acquire','POST',$wp.'/acquire',['acquiredAt'=>$today],1);
    $r->check(!$api->plant($wish)['isWishlisted'],'wishlist_moved');
    $sale=$api->call('sale','POST',$wp.'/sale',['soldAt'=>$today,'salePrice'=>'35.30'],$acquire['revision']);
    $trash=$api->call('trash','POST',$wp.'/trash',[],$sale['revision']);
    $api->call('permanent_delete_gate_closed','DELETE',$wp,[],$trash['revision'],null,409);
    $api->call('restore','POST',$wp.'/restore',[],$trash['revision']);
    $r->check($api->plant($wish)['soldAt']===$today,'restore_sold_state');
    $finance=$api->call('finance','GET','/api/v1/plants/sales-summary');
    $r->check($finance['count']===1&&$finance['revenue']==='35.30'&&$finance['difference']==='15.20','finance_exact_decimal');

    $base=(new DateTimeImmutable('-5 days',new DateTimeZone('UTC')))->setTime(12,0);
    $instant=static fn(int $days):string=>$base->modify("+$days days")->format('Y-m-d\TH:i:s.v\Z');
    $at=$instant(0);$rev=$api->plant($id)['revision'];$careKey=Tokens::generate();
    $water=$api->call('water','POST',$path.'/care',['kind'=>'water','at'=>$at],$rev,$careKey);
    $r->check($api->call('water_replay','POST',$path.'/care',['kind'=>'water','at'=>$at],$rev,$careKey)==$water,'care_idempotent');
    $fert=$api->call('fertilize','POST',$path.'/care',['kind'=>'fertilize','at'=>$instant(1)],$water['revision']);
    $postpone=$api->call('postpone','POST',$path.'/care',['kind'=>'postpone','wateringAt'=>$at,'days'=>3,'at'=>$instant(2)],$fert['revision']);
    $api->call('soil_check','POST',$path.'/care',['kind'=>'check','wateringAt'=>$at,'condition'=>'ready','water'=>true,'at'=>$instant(3)],$postpone['revision']);
    $bulkPlant=$api->call('bulk_second_plant','POST','/api/v1/plants',['name'=>'Synthetic bulk'],null,null,201)['id'];
    $bulk=['operationId'=>Tokens::generate(),'ids'=>[$id,$bulkPlant],'kind'=>'water','at'=>$instant(4)];
    $bulkResult=$api->call('bulk_water','POST','/api/v1/care/bulk',$bulk);
    $r->check($bulkResult['complete']&&count($bulkResult['succeeded'])===2,'bulk_two_plants');
    $r->check($api->call('bulk_replay','POST','/api/v1/care/bulk',$bulk)['succeeded']===$bulkResult['succeeded'],'bulk_idempotency');
    $history=$api->call('care_history','GET','/api/v1/care/history?limit=20');
    $r->check(count($history['items'])>=6,'care_archive_present');
    $stats=$api->call('care_statistics','GET','/api/v1/care/statistics?period=30');
    $r->check($stats['counts']['watering']>=3 && $stats['counts']['fertilizing']>=1,'care_statistics_counts');
    $api->call('plant_statistics','GET',$path.'/statistics?period=30');
    $api->call('care_dashboard','GET','/api/v1/care?mode=all');

    // Two actual connections and a bounded row-lock contention on a synthetic fixture.
    $second=Connection::open($config);$second->exec('SET SESSION innodb_lock_wait_timeout=1');
    $pdo->beginTransaction();try{
        $q=$pdo->prepare('SELECT id FROM plants WHERE user_id=? AND id=? FOR UPDATE');$q->execute([$owner['id'],$id]);
        $r->denied(function()use($second,$owner,$id){$q=$second->prepare('UPDATE plants SET revision=revision WHERE user_id=? AND id=?');$q->execute([$owner['id'],$id]);},'sql_row_lock_contention',1205);
    }finally{$pdo->rollBack();}
    $before=$api->plant($id)['name'];
    $r->denied(fn()=>Connection::transaction($pdo,function()use($db,$owner,$id){$db->execute('UPDATE plants SET name=? WHERE user_id=? AND id=?',['Rollback fixture',$owner['id'],$id]);throw new RuntimeException('synthetic rollback');}),'transaction_rollback');
    $r->check($api->plant($id)['name']===$before,'rollback_preserves_data');

    $admin->quotas($owner['id'],['plant-limit'=>3]);
    $api->call('plant_quota_rejects_extra','POST','/api/v1/plants',['name'=>'Over quota'],null,null,429);
    $api->edit('edit_at_quota',$id,['description'=>'Synthetic quota edit']);
    $files=new LocalFiles($storage);$bytes=$r->measure('webp_generate',fn()=>imageFixture());
    $rev=$api->plant($id)['revision'];$admin->quotas($owner['id'],['upload-hourly'=>1]);
    $ticket=$api->call('photo_ticket','POST',$path.'/photo-uploads',['size'=>strlen($bytes)],$rev);
    $api->call('upload_quota_denied','POST',$path.'/photo-uploads',['size'=>strlen($bytes)],$rev,null,429);
    $foreign->call('foreign_upload_denied','PUT',$ticket['url'],$bytes,null,null,403);
    $api->call('photo_upload','PUT',$ticket['url'],$bytes);
    $uploadPath=$path.'/photo-uploads/'.$ticket['uploadId'];
    $api->call('photo_prepare','POST',$uploadPath.'/prepare');
    $commitKey=Tokens::generate();$commit=$api->call('photo_commit','POST',$uploadPath.'/commit',[],$rev,$commitKey);
    $r->check($api->call('photo_commit_replay','POST',$uploadPath.'/commit',[],$rev,$commitKey)==$commit,'photo_commit_idempotency');
    $plant=(new \Ficus\Next\PlantRepository($pdo))->get($owner['id'],$id);
    $r->check($plant['photo_generation']==1&&LocalFiles::owns($owner['id'],$id,$plant['photo_key'])&&LocalFiles::owns($owner['id'],$id,$plant['photo_thumb_key']),'sql_photo_references');
    foreach(['original'=>'photo_key','thumbnail'=>'photo_thumb_key']as $variant=>$column){
        $signed=$api->call('photo_link_'.$variant,'GET',$path.'/photo?variant='.$variant.'&photoGeneration=1');
        $image=$api->call('photo_read_'.$variant,'GET',$signed['url'])['bytes'];
        $dimensions=getimagesizefromstring($image);
        $r->check($image===file_get_contents($files->path($plant[$column]))&&$dimensions[2]===IMAGETYPE_WEBP&&max($dimensions[0],$dimensions[1])===($variant==='thumbnail'?300:640),'photo_integrity_'.$variant);
        $foreign->call('photo_foreign_read_'.$variant,'GET',$signed['url'],[],null,null,403);
    }

    // Only dry-run the SQL cleanup worker; direct file removal is limited to a separately generated unreferenced fixture.
    PhotoCleanupPolicy::enqueue($db,$owner['id'],$id,$plant['photo_key'],'detached');
    $cleanup=new PhotoCleanup($db,$files,new PhotoCleanupPolicy(),PhotoBackupProtection::unavailable());
    $out=$cleanup->run($owner['id'],false,5,3);
    $r->check($out['dry_run']&&$out['protected_references']===1&&is_file($files->path($plant['photo_key'])),'cleanup_current_reference_preserved');
    filesystemSmoke($r,$db,$files,$scratch,$owner['id'],$id,$bytes);

    // Capture only a tiny synthetic manifest; no backup copy or restore is attempted.
    $backups=new PhotoBackups($db,$files,new PhotoBackupFiles($backupRoot));$backupId=LocalFiles::uuid();
    $captured=$backups->capture($backupId,true,10,10);
    $r->check($captured['items']===2&&$captured['state']==='ready','synthetic_manifest_capture');
    $header=$db->execute('SELECT id,manifest_sha256,item_count FROM photo_backups WHERE id=?',[$backupId])->fetch();
    $unusedBackup=LocalFiles::uuid();
    $db->execute('UPDATE photo_backups SET id=?,manifest_sha256=?,item_count=99 WHERE id=?',[$unusedBackup,str_repeat('a',64),$backupId]);
    $r->check($db->execute('SELECT id,manifest_sha256,item_count FROM photo_backups WHERE id=?',[$backupId])->fetch()===$header,'trigger_header_immutable');
    $columns='backup_id,user_id,plant_id,generation,variant,storage_key,sha256,byte_size';
    $item=$db->execute("SELECT $columns FROM photo_backup_items WHERE backup_id=? ORDER BY storage_key LIMIT 1",[$backupId])->fetch();
    $db->execute("UPDATE photo_backup_items SET backup_id=?,user_id=?,plant_id=?,generation=999,variant=IF(variant='original','thumbnail','original'),storage_key='synthetic-change',sha256=?,byte_size=12,copied_at=UTC_TIMESTAMP(6) WHERE backup_id=? AND storage_key=?",[$unusedBackup,$member['id'],$otherId,str_repeat('b',64),$backupId,$item['storage_key']]);
    $after=$db->execute("SELECT $columns,copied_at FROM photo_backup_items WHERE backup_id=? AND storage_key=?",[$backupId,$item['storage_key']])->fetch();
    $r->check(array_intersect_key($after,$item)===$item&&$after['copied_at']!==null,'trigger_item_immutable');
    $r->denied(fn()=>$db->execute('DELETE FROM photo_backup_items WHERE backup_id=? AND storage_key=?',[$backupId,$item['storage_key']]),'trigger_item_delete_denied',1644);
    $r->denied(fn()=>$db->execute('DELETE FROM photo_backups WHERE id=?',[$backupId]),'trigger_header_delete_denied',1644);
    $r->denied(fn()=>$db->execute("INSERT INTO photo_backup_items(backup_id,user_id,plant_id,generation,variant,storage_key,byte_size,sha256) VALUES (?,?,?,1,'original',?,12,?)",[$backupId,$owner['id'],$bulkPlant,'synthetic-late',str_repeat('c',64)]),'trigger_sealed_insert_denied',1048);
    $r->check((int)$db->execute('SELECT COUNT(*) FROM photo_backup_items WHERE backup_id=?',[$backupId])->fetchColumn()===2,'trigger_rows_preserved');
    $sessions->revoke($login['token']);$sessions->revoke($other['token']);
    $r->denied(fn()=>$sessions->resolve($login['token']),'logout_revokes_session');
    $r->denied(fn()=>$sessions->resolve($other['token']),'member_logout_revokes_session');
}

$r=new SmokeReport();$lockHeld=false;$exitCode=0;
try{
    require __DIR__.'/t10b-inspection.php';
    if(count($argv)!==4||!in_array($argv[1],['--preflight','--run'],true)||PHP_MAJOR_VERSION!==8||PHP_MINOR_VERSION!==4)throw new RuntimeException('arguments');
    $database=$argv[2];T10bInspection::prefix($database);
    if(getenv('FICUS_DB_NAME')!==$database||getenv('FICUS_API_ORIGIN')!=='https://localhost'||ini_get('memory_limit')!=='128M')throw new RuntimeException('invalid runtime');
    $r->stage='private_storage';$root=privateDirectory($argv[3]);if(basename($root)!=='ficus-10b')throw new RuntimeException('root mismatch');
    $parent=privateDirectory($root.DIRECTORY_SEPARATOR.'storage');$run=$parent.DIRECTORY_SEPARATOR.'smoke-once';
    if(file_exists($run)||is_link($run))throw new RuntimeException('run already exists');
    $r->stage='migration_role';
    [$mig]=dbConnection($database,'mig');T10bInspection::assertCompleteTriggers($mig,$database);$mig=null;
    $r->stage='runtime_and_verifier_roles';
    [$ro]=dbConnection($database,'ro');[$pdo,$config]=dbConnection($database,'app');
    $key='ficus_schema_'.substr(hash('sha256',$database),0,48);
    if($argv[1]==='--run'){
        $r->stage='owner_confirmation';
        if(getenv('T10_SMOKE_APPROVAL')!=='RUN SMOKE '.$database)throw new RuntimeException('approval required');
        $r->stage='migration_lock';
        $lock=$pdo->prepare('SELECT GET_LOCK(?,0)');$lock->execute([$key]);if((int)$lock->fetchColumn()!==1)throw new RuntimeException('lock unavailable');$lockHeld=true;
    }
    $r->stage='pristine_schema';$tables=freshSchema($pdo);
    $r->check(true,'exact_schema_roles_and_pristine_state');
    if($argv[1]==='--preflight'){echo "10B smoke preflight complete; no test writes\n";exit(0);}
    $r->stage='create_private_run';if(!mkdir($run,0700))throw new RuntimeException('run already exists');
    foreach(['files','scratch','manifest'] as $directory){if(!mkdir($run.DIRECTORY_SEPARATOR.$directory,0700))throw new RuntimeException('private fixture directory');}
    $storage=privateDirectory($run.DIRECTORY_SEPARATOR.'files');$scratch=privateDirectory($run.DIRECTORY_SEPARATOR.'scratch');$backup=privateDirectory($run.DIRECTORY_SEPARATOR.'manifest');
    runSmoke($r,$pdo,$config,$ro,$storage,$scratch,$backup);
    $counts=$r->measure('sql_fixture_counts',function()use($ro,$tables){$counts=[];foreach($tables as $table)$counts[$table]=(int)$ro->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();return $counts;});
    $sql=$r->measure('sql_allocated_bytes',fn()=>$ro->query('SELECT COALESCE(SUM(DATA_LENGTH),0) data_bytes,COALESCE(SUM(INDEX_LENGTH),0) index_bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetch());
    $fileBytes=0;$fileCount=0;$privateModes=true;
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($run,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $file){
        if($file->isLink())throw new RuntimeException('unexpected link');
        if($file->isFile()){$fileBytes+=$file->getSize();$fileCount++;$privateModes=$privateModes&&($file->getPerms()&0077)===0;}
        elseif($file->isDir())$privateModes=$privateModes&&($file->getPerms()&0777)===0700;
    }
    if(PHP_OS_FAMILY==='Windows')$r->skip('Linux_private_file_modes_required');else $r->check($privateModes,'filesystem_private_modes');
    echo json_encode(['passed'=>$r->passed,'skipped'=>$r->skipped,'elapsed_ms'=>$r->elapsed(),'peak_php_bytes'=>memory_get_peak_usage(true),'timings_ms'=>$r->timings,'sql_rows'=>$counts,'sql_allocated'=>$sql,'files'=>$fileCount,'file_bytes'=>$fileBytes],JSON_THROW_ON_ERROR),PHP_EOL;
    echo "10B smoke completed; synthetic fixtures retained\n";
}catch(Throwable $e){
    $code=$e instanceof PDOException?($e->errorInfo[1]??null):null;
    fwrite(STDERR,json_encode(['smoke_failed'=>$r->stage,'passed'=>$r->passed,'sql_code'=>is_int($code)?$code:null,'category'=>$e instanceof PDOException?'sql_error':($e instanceof HttpError?'domain_error':'check_or_runtime_error')],JSON_THROW_ON_ERROR).PHP_EOL);
    $exitCode=1;
}finally{
    if($lockHeld){try{$release=$pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$key]);}catch(Throwable){}}
}
exit($exitCode);
