<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\Next\{Config, Connection, MigrationFailure, Migrations};

function check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}

function failure(callable $work): MigrationFailure
{
    try { $work(); }
    catch (MigrationFailure $error) { return $error; }
    throw new RuntimeException('Expected migration failure');
}

$fixture = new PDOException('synthetic private exception message');
$fixture->errorInfo = ['42000', 1419, 'synthetic private server message'];
$safe = MigrationFailure::fromThrowable($fixture, 'execute_sql', 13, 3);
check($safe->diagnostic() === ['migration'=>13, 'stage'=>'execute_sql', 'operation'=>3, 'sqlstate'=>'42000', 'mysql_code'=>1419, 'classification'=>'binary_logging_restriction'], 'safe SQL diagnostic fields');
check($safe->getPrevious() === null && !str_contains($safe->getMessage(), 'private'), 'upstream error omitted');

// Dedicated disposable server only; binary logging must be disabled to isolate the TRIGGER privilege case.
if (getenv('FICUS_SQL_TESTS') !== 'isolated') throw new RuntimeException('Disposable SQL server required');
$host = getenv('FICUS_TEST_HOST') ?: '127.0.0.1';
$port = (int)(getenv('FICUS_TEST_PORT') ?: 3306);
$adminPassword = getenv('FICUS_TEST_PASSWORD');
if ($host !== '127.0.0.1' || $adminPassword === false || $adminPassword === '') throw new RuntimeException('Explicit loopback credentials required');
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", getenv('FICUS_TEST_USER') ?: 'root', $adminPassword, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
check((int)$admin->query('SELECT @@global.log_bin')->fetchColumn() === 0, 'disposable server without binary logging');
$suffix = bin2hex(random_bytes(6));
$db = 'ficus_test_'.$suffix;
$fresh = $db.'_fresh';
$user = 'ficus_probe_'.$suffix;
$password = bin2hex(random_bytes(24));
$account = $admin->quote($user).'@'.$admin->quote('127.0.0.1');
$created = [];
$createdUser = false;
$pdo = $other = null;
try {
    foreach ([$db, $fresh] as $name) {
        $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
        $created[] = $name;
    }
    $admin->exec('CREATE USER '.$account.' IDENTIFIED BY '.$admin->quote($password));
    $createdUser = true;
    $scope = static fn(string $name): string => '`'.str_replace('_', '\_', $name).'`.*';
    $grants = 'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER, CREATE TEMPORARY TABLES';
    $admin->exec("GRANT $grants ON ".$scope($db).' TO '.$account);
    $pdo = Connection::open(new Config($host, $port, $db, $user, $password));
    $runner = new Migrations($pdo, dirname(__DIR__).'/migrations');
    $failed = failure(fn()=>$runner->apply());
    check($failed->diagnostic() === ['migration'=>13, 'stage'=>'execute_sql', 'operation'=>3, 'sqlstate'=>'42000', 'mysql_code'=>1142, 'classification'=>'privilege_denied'], 'actual migration 013 fails at first trigger without TRIGGER grant');
    $rows = $pdo->query('SELECT version,state,applied_at FROM schema_migrations ORDER BY version')->fetchAll();
    check(count($rows) === 13 && array_column(array_slice($rows, 0, 12), 'state') === array_fill(0, 12, 'applied') && $rows[12]['state'] === 'applying' && $rows[12]['applied_at'] === null, 'interrupted migration retains dirty marker');
    check((int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() === 20, 'both backup tables committed before trigger failure');
    check($pdo->query('SELECT checksum FROM schema_migrations WHERE version=13')->fetchColumn() === hash_file('sha256', dirname(__DIR__).'/migrations/013_photo_backups.sql'), 'interrupted migration retains original checksum');
    $admin->exec("USE `$db`");
    check(count($admin->query('SHOW TRIGGERS')->fetchAll()) === 0, 'privileged view confirms no triggers');
    $retry = failure(fn()=>$runner->apply());
    check($retry->stage === 'validate_history' && $retry->migration === 13 && $retry->operation === null && $retry->classification === 'incomplete_migration', 'dirty migration refuses retry before DDL');
    $verify = failure(fn()=>$runner->assertCompatible());
    check($verify->stage === 'verify_schema' && $verify->migration === 13 && $verify->classification === 'incomplete_migration', 'compatibility rejects incomplete migration');

    // Validate the untouched migration files on a separate fresh schema with the required scoped privilege.
    $admin->exec("GRANT $grants, TRIGGER ON ".$scope($fresh).' TO '.$account);
    $other = Connection::open(new Config($host, $port, $fresh, $user, $password));
    $complete = new Migrations($other, dirname(__DIR__).'/migrations');
    $complete->apply();
    $complete->apply();
    $complete->assertCompatible();
    check((int)$other->query("SELECT COUNT(*) FROM schema_migrations WHERE state='applied'")->fetchColumn() === 16, 'fresh schema 16 applies, repeats, and verifies with scoped TRIGGER');
    check(count($other->query('SHOW TRIGGERS')->fetchAll()) === 5, 'all required triggers created');

    // Distinguish a failed final metadata update from a failed SQL statement.
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-migration-finalize-'.$suffix;
    mkdir($directory, 0700);
    try {
        foreach (glob(dirname(__DIR__).'/migrations/*.sql') as $file) copy($file, $directory.'/'.basename($file));
        file_put_contents($directory.'/017_finalize.sql', 'CREATE TABLE finalize_probe(id INT PRIMARY KEY) ENGINE=InnoDB;');
        $other->exec("CREATE TRIGGER finalize_probe_reject BEFORE UPDATE ON schema_migrations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic private finalization error'");
        $extend = new Migrations($other, $directory);
        $final = failure(fn()=>$extend->apply());
        check($final->diagnostic() === ['migration'=>17, 'stage'=>'mark_applied', 'operation'=>null, 'sqlstate'=>'45000', 'mysql_code'=>1644, 'classification'=>'server_signal'], 'final metadata update identified separately');
        check($other->query('SELECT state FROM schema_migrations WHERE version=17')->fetchColumn() === 'applying', 'finalization failure retains dirty marker');
        check((int)$other->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='finalize_probe'")->fetchColumn() === 1, 'DDL committed before finalization failure');
        check(failure(fn()=>$extend->apply())->classification === 'incomplete_migration', 'finalization failure also blocks retry');
    } finally {
        foreach (glob($directory.'/*.sql') as $file) unlink($file);
        rmdir($directory);
    }
} finally {
    $pdo = $other = $runner = $complete = $extend = null;
    foreach ($created as $name) $admin->exec("DROP DATABASE `$name`");
    if ($createdUser) $admin->exec('DROP USER '.$account);
}
