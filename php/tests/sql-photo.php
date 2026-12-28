<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthConfig,AuthRepository,Config,Connection,HttpError,Migrations,PlantRepository,SessionRepository,UserRepository};

if(PHP_SAPI!=='cli'||getenv('FICUS_SQL_TESTS')!=='isolated')throw new RuntimeException('Explicit isolated test mode required');
$host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';
if(!in_array($host,['127.0.0.1','localhost'],true))throw new RuntimeException('Loopback required');
$port=(int)(getenv('FICUS_TEST_PORT')?:3306);$username=getenv('FICUS_TEST_USER')?:'root';$password=getenv('FICUS_TEST_PASSWORD');
if(!$password)throw new RuntimeException('Test password required');
$database='ficus_test_'.bin2hex(random_bytes(6));
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$config=new Config($host,$port,$database,$username,$password);$count=0;
function check(bool $value,string $label):void{global $count;if(!$value)throw new RuntimeException($label);$count++;echo "PASS $label\n";}
function rejects(callable $work,string $label,?int $status=null):void{
    try{$work();}catch(Throwable $e){if($status!==null&&(!$e instanceof HttpError||$e->status!==$status))throw new RuntimeException('Unexpected rejection: '.$label,0,$e);check(true,$label);return;}
    throw new RuntimeException('Expected rejection: '.$label);
}
try{
    $pdo=Connection::open($config);$second=Connection::open($config);
    $migrations=new Migrations($pdo,dirname(__DIR__).'/migrations');$migrations->apply();$migrations->apply();$migrations->assertCompatible();
    check((int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===Migrations::MAX_VERSION,'photo schema migrations and checksums');
    $security=new AuthConfig(random_bytes(32));$db=new AuthRepository($pdo);$authSessions=new SessionRepository($pdo,$config,$security);$repo=new PlantRepository($pdo);
    (new UserRepository($pdo))->create('domain_other','other@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id='domain_other'");
    $otherSession=$authSessions->issue('domain_other');
    require __DIR__.'/photo-tickets.php';
    require __DIR__.'/photo-preparation.php';
    require __DIR__.'/photo-drafts.php';
    require __DIR__.'/photo-references.php';
    require __DIR__.'/photo-http.php';
    require __DIR__.'/photo-cleanup.php';
    require __DIR__.'/photo-lifecycle.php';
    require __DIR__.'/photo-backup-integration.php';
    require __DIR__.'/account-export-scenarios.php';
    echo "SQL photo: $count assertions passed.\n";
}finally{
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    if(isset($second)&&$second->inTransaction())$second->rollBack();
    $admin->exec("DROP DATABASE `$database`");
}
