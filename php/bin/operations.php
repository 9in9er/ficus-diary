<?php
declare(strict_types=1);

use Ficus\LocalFiles;
use Ficus\Next\{AuthAdmin, AuthConfig, AuthRepository, Config, Connection, MailQueue, Migrations,
    OperationsReport, PhotoBackupProtection, PhotoLifecycleCursor, PhotoMaintenance};

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
ini_set('log_errors','0');
umask(0077);
$private=dirname(__DIR__,2);
$log="$private/.operations.log";
$position="$private/.operations.cursor";

function recordEvent(string $log,string $event): void
{
    clearstatcache(true,$log);
    if (is_file($log) && filesize($log)>=262144 && !rename($log,"$log.1")) throw new RuntimeException();
    if (file_put_contents($log,gmdate('Y-m-d\TH:i:s\Z')." $event\n",FILE_APPEND)===false) throw new RuntimeException();
}

function recentEvents(string $log): array
{
    $result=['last_event'=>null,'last_failure'=>null];
    $finished=false;
    foreach ([$log,"$log.1"] as $path) {
        if (!is_file($path)) continue;
        foreach (array_reverse(file($path,FILE_IGNORE_NEW_LINES)) as $line) {
            if (!preg_match('/^[0-9T:Z-]{20} (started|ok|failed|busy|diagnostic|partial)$/D',$line,$m)) continue;
            $result['last_event']??=$line;
            if ($m[1]==='ok') { $finished=true; continue; }
            if ($m[1]==='started' && $finished) { $finished=false; continue; }
            // An unmatched start survives a hard timeout or process crash.
            return ['last_failure'=>$line]+$result;
        }
    }
    return $result;
}

$running=false;
try {
    $mode=$argv[1]??'status';
    if (PHP_VERSION_ID<80400 || PHP_VERSION_ID>=80500 || $argc>2 || !in_array($mode,['status','dry-run','run'],true)) {
        throw new InvalidArgumentException();
    }
    $lock=fopen(__FILE__,'rb');
    if (!flock($lock,LOCK_EX|LOCK_NB)) { echo "{\"busy\":true}\n"; exit(3); }
    if (is_file("$private/.deploy/lock")) {
        $deployment=fopen("$private/.deploy/lock",'rb');
        if (!flock($deployment,LOCK_SH|LOCK_NB)) { echo "{\"busy\":true}\n"; exit(3); }
    }
    $running=$mode==='run';
    if ($running) recordEvent($log,'started');
    require dirname(__DIR__).'/vendor/autoload.php';
    $env=require "$private/config.php";
    foreach ($env as $key=>$value) {
        if (!preg_match('/^FICUS_[A-Z0-9_]+$/D',$key) || !is_string($value) || !putenv("$key=$value")) {
            throw new RuntimeException();
        }
    }
    $authorized=($env['FICUS_PHOTO_DELETION_AUTHORIZATION']??null)==='approved-after-production-gates';
    if ($running && (!$authorized || !in_array(getenv('FICUS_SQL_READ_ONLY'),[false,'0'],true))) throw new RuntimeException();
    $config=Config::environment();
    $security=AuthConfig::environment();
    $pdo=Connection::open($config);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1, lock_wait_timeout=2, max_execution_time=3000');
    if ($mode==='status') $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $db=new AuthRepository($pdo);
    try {
        $files=new LocalFiles(getenv('FICUS_PHOTO_STORAGE_ROOT')?:'');
    } catch (RuntimeException $error) {
        if ($running) throw $error;
        $files=null;
    }
    $cursors=new PhotoLifecycleCursor($security->key);
    $output=['mode'=>$mode,'photo_authorized'=>$authorized];
    if (!$running) {
        $output+=recentEvents($log)+(new OperationsReport($db,$files,$cursors))->read();
    }
    if (!$files) {
        echo json_encode($output,JSON_THROW_ON_ERROR)."\n";
        exit(4);
    }
    $exit=0;
    if ($mode!=='status') {
        $guard=$authorized?PhotoBackupProtection::environment():PhotoBackupProtection::unavailable();
        $worker=new PhotoMaintenance($db,$files,$guard,$cursors);
        $cursor=$running && is_file($position)?file_get_contents($position):null;
        $pass=$worker->run(null,$running,50,18,$cursor);
        if ($pass['busy']) {
            if ($running) recordEvent($log,'busy');
            echo "{\"busy\":true}\n";
            exit(3);
        }
        if ($running) {
            // Commit the encrypted continuation only after a successful pass.
            if (file_put_contents("$position.new",$pass['cursor'])!==strlen($pass['cursor'])
                || !rename("$position.new",$position)) throw new RuntimeException();
            $admin=new AuthAdmin($db,new MailQueue($db,$config,$security),$config,$security);
            $output['auth']=$admin->cleanup(100);
        }
        $output['stages']=[];
        $event=count($pass['stages'])===5?'ok':'partial';
        foreach ($pass['stages'] as $name=>$stage) {
            unset($stage['cursor']);
            $output['stages'][$name]=$stage;
            if ($stage['diagnostic'] || ($stage['retry']??0) || ($stage['unknown']??0)) $event='diagnostic';
        }
        if ($running) recordEvent($log,$event);
        if ($event!=='ok') $exit=4;
    }
    echo json_encode($output,JSON_THROW_ON_ERROR)."\n";
    exit($exit);
} catch (Throwable) {
    if ($running) {
        try { recordEvent($log,'failed'); } catch (Throwable) {}
    }
    echo "{\"error\":\"operations_failed\"}\n";
    exit(1);
}
