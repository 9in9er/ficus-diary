<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config,Connection,HttpError,Migrations};
if(getenv('FICUS_SQL_TESTS')!=='isolated')throw new RuntimeException('Explicit isolated test mode required');
$host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';$port=(int)(getenv('FICUS_TEST_PORT')?:3306);
if($host!=='127.0.0.1')throw new RuntimeException('Loopback required');
$username=getenv('FICUS_TEST_USER')?:'root';$password=getenv('FICUS_TEST_PASSWORD');
if(!$password)throw new RuntimeException('Private test password required');
$database='ficus_test_'.bin2hex(random_bytes(6));
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$config=new Config($host,$port,$database,$username,$password);$count=0;
function check(bool $value,string $label):void{global $count;if(!$value)throw new RuntimeException($label);$count++;echo "PASS $label\n";}
function rejects(callable $work,string $label,?int $status=null):void{
    try{$work();}catch(Throwable $e){if($status!==null&&(!$e instanceof HttpError||$e->status!==$status))throw new RuntimeException('Unexpected rejection: '.$label);check(true,$label);return;}throw new RuntimeException('Expected rejection: '.$label);
}
try{
    $pdo=Connection::open($config);(new Migrations($pdo,dirname(__DIR__).'/migrations'))->apply();
    check((int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===Migrations::MAX_VERSION,'auth target schema version');
    require __DIR__.'/auth-scenarios.php';require __DIR__.'/auth-http.php';
    echo "PASS $count focused auth assertions\n";
}finally{$pdo=null;$admin->exec("DROP DATABASE `$database`");}
