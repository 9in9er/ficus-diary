<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/dev/t10b-inspection.php';

use Ficus\Next\{Config, Connection, MigrationFailure, Migrations};

function check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}

function rejects(callable $work, string $label): void
{
    try { $work(); }
    catch (RuntimeException) { check(true, $label); return; }
    throw new RuntimeException($label);
}

$mig = 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER, TRIGGER, CREATE TEMPORARY TABLES ON `example\_t10b`.* TO `example_t10mig`@`localhost`';
T10bInspection::verifyGrants([$mig], 'example_t10b', 'mig', false);
T10bInspection::verifyGrants([str_replace(', CREATE TEMPORARY TABLES', '', $mig)], 'example_t10b', 'mig', false);
check(true, 'TRIGGER required, temporary tables optional for migrator');
foreach ([str_replace(', TRIGGER', '', $mig), str_replace('\_', '_', $mig), $mig.' WITH GRANT OPTION', str_replace('`example\_t10b`.*', '*.*', $mig)] as $invalid) {
    rejects(fn()=>T10bInspection::verifyGrants([$invalid], 'example_t10b', 'mig', false), 'unsafe or incomplete migrator grant rejected');
}
foreach ([
    'GRANT TRIGGER ON *.* TO `example_t10mig`@`localhost`',
    'GRANT TRIGGER ON `other`.* TO `example_t10mig`@`localhost`',
    'GRANT `role`@`localhost` TO `example_t10mig`@`localhost`',
    'GRANT TRIGGER ON `example\_t10b`.* TO `other_t10mig`@`localhost`',
] as $invalid) {
    rejects(fn()=>T10bInspection::verifyGrants([$mig, $invalid], 'example_t10b', 'mig', false), 'additional unsafe grant rejected');
}
foreach (['app'=>'SELECT, INSERT, UPDATE, DELETE', 'ro'=>'SELECT'] as $role=>$privileges) {
    T10bInspection::verifyGrants(["GRANT $privileges ON `example\_t10b`.* TO `example_t10$role`@`localhost`"], 'example_t10b', $role, false);
    rejects(fn()=>T10bInspection::verifyGrants(["GRANT $privileges, TRIGGER ON `example\_t10b`.* TO `example_t10$role`@`localhost`"], 'example_t10b', $role, false), 'TRIGGER rejected for '.$role);
}

// Dedicated disposable local server only.
if (getenv('FICUS_SQL_TESTS') !== 'isolated') throw new RuntimeException('Disposable SQL server required');
$host = getenv('FICUS_TEST_HOST') ?: '127.0.0.1';
$port = (int)(getenv('FICUS_TEST_PORT') ?: 3306);
$adminPassword = getenv('FICUS_TEST_PASSWORD');
if ($host !== '127.0.0.1' || $adminPassword === false || $adminPassword === '') throw new RuntimeException('Explicit loopback credentials required');
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", getenv('FICUS_TEST_USER') ?: 'root', $adminPassword, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
check((int)$admin->query('SELECT @@global.log_bin')->fetchColumn() === 0, 'disposable server without binary logging');
$prefix = 'fixture'.bin2hex(random_bytes(5));
$database = $prefix.'_t10b';
$scope = '`'.str_replace('_', '\_', $database).'`.*';
$accounts = $connections = $configs = [];
$created = false;
$directory = dirname(__DIR__).'/migrations';
try {
    $admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
    $created = true;
    $roles = ['mig'=>'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, CREATE TEMPORARY TABLES', 'app'=>'SELECT, INSERT, UPDATE, DELETE', 'ro'=>'SELECT'];
    foreach ($roles as $role=>$privileges) {
        $user = $prefix.'_t10'.$role;
        $password = bin2hex(random_bytes(24));
        $account = $admin->quote($user).'@'.$admin->quote('127.0.0.1');
        $admin->exec('CREATE USER '.$account.' IDENTIFIED BY '.$admin->quote($password));
        $accounts[$role] = $account;
        $admin->exec("GRANT $privileges ON $scope TO $account");
        $configs[$role] = new Config($host, $port, $database, $user, $password);
        $connections[$role] = Connection::open($configs[$role]);
        if ($role !== 'mig') T10bInspection::assertRole($connections[$role], $database, $role);
    }
    $pdo = $connections['mig'];
    rejects(fn()=>T10bInspection::assertRole($pdo, $database, 'mig'), 'missing TRIGGER blocks preflight on actual database');
    // Reproduce the historical failure only in this disposable database.
    $runner = new Migrations($pdo, $directory);
    try { $runner->apply(); throw new LogicException('Expected historical failure'); }
    catch (MigrationFailure $error) { check($error->migration === 13 && $error->operation === 3 && $error->mysqlCode === 1142, 'historical partial 013 reproduced'); }
    $admin->exec("GRANT TRIGGER ON $scope TO ".$accounts['mig']);
    $runner = $pdo = $connections['mig'] = null;
    $pdo = $connections['mig'] = Connection::open($configs['mig']);
    $runner = new Migrations($pdo, $directory);
    $initial = T10bInspection::inspect($pdo, $database, $directory);
    check($initial['safe_to_reset'] && $initial['row_counts']['auth_policy'] === 1 && $initial['row_counts']['schema_migrations'] === 13 && $initial['trigger_count'] === 0, 'expected partial state including service records accepted');
    $pdo->exec('CREATE TABLE unexpected_probe(id INT PRIMARY KEY) ENGINE=InnoDB');
    check(!T10bInspection::inspect($pdo, $database, $directory)['safe_to_reset'], 'unexpected table blocks reset');
    rejects(fn()=>T10bInspection::resetTargets($pdo, $database, $directory), 'reset target generation refuses unexpected state');
    $pdo->exec('DROP TABLE unexpected_probe');
    $pdo->exec('UPDATE auth_policy SET beta_limit=16');
    check(!T10bInspection::inspect($pdo, $database, $directory)['safe_to_reset'], 'modified service record blocks reset');
    $pdo->exec('UPDATE auth_policy SET beta_limit=15');
    $pdo->exec("INSERT INTO rate_buckets VALUES(REPEAT('a',32),1,1,UTC_TIMESTAMP(6))");
    check(!T10bInspection::inspect($pdo, $database, $directory)['safe_to_reset'], 'unexpected nonempty table blocks reset');
    $pdo->exec('DELETE FROM rate_buckets');
    $pdo->exec("UPDATE schema_migrations SET checksum=REPEAT('0',64) WHERE version=13");
    check(!T10bInspection::inspect($pdo, $database, $directory)['safe_to_reset'], 'checksum drift blocks reset');
    $q = $pdo->prepare('UPDATE schema_migrations SET checksum=? WHERE version=13');
    $q->execute([hash_file('sha256', $directory.'/013_photo_backups.sql')]);
    $pdo->exec('CREATE TRIGGER unexpected_probe BEFORE DELETE ON photo_backups FOR EACH ROW SET @fixture_probe=1');
    check(!T10bInspection::inspect($pdo, $database, $directory)['safe_to_reset'], 'unexpected trigger blocks reset');
    $pdo->exec('DROP TRIGGER unexpected_probe');
    check(T10bInspection::inspect($pdo, $database, $directory)['safe_to_reset'], 'all expected state restored in disposable fixture');

    // Same exact allowlist and atomic DDL planned for owner-approved reset; no foreign key checks disabled.
    $qualified = T10bInspection::resetTargets($pdo, $database, $directory);
    $pdo->exec('DROP TABLE '.implode(', ', $qualified));
    check((int)$pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn() === 0, 'atomic allowlisted table reset preserves schema and users');
    foreach ($connections as $role=>$connection) T10bInspection::assertRole($connection, $database, $role);
    $runner->apply();
    $runner->apply();
    foreach ($connections as $connection) (new Migrations($connection, $directory))->assertCompatible();
    T10bInspection::assertCompleteTriggers($pdo, $database);
    check(true, 'all 16 migrations, idempotency, checksums and five trigger definitions verified');

    // Actual trigger behavior through least-privileged app connection, with migrator as persistent definer.
    $app = $connections['app'];
    $id = str_repeat('a',36);
    $other = str_repeat('b',36);
    $hash = str_repeat('c',64);
    $app->prepare("INSERT INTO photo_backups(id,state) VALUES (?,'capturing'),(?,'capturing')")->execute([$id,$other]);
    $insert = $app->prepare("INSERT INTO photo_backup_items(backup_id,user_id,plant_id,generation,variant,storage_key,byte_size,sha256) VALUES (?,'fixture','plant',1,'original',?,12,?)");
    $insert->execute([$id,'fixture-key',$hash]);
    $app->prepare("UPDATE photo_backups SET state='ready',manifest_sha256=?,item_count=1 WHERE id=?")->execute([$hash,$id]);
    $app->prepare("UPDATE photo_backups SET id=?,manifest_sha256=REPEAT('d',64),item_count=9 WHERE id=?")->execute([$other,$id]);
    $header = $app->query("SELECT id,manifest_sha256,item_count FROM photo_backups WHERE state='ready'")->fetch();
    check($header['id'] === $id && $header['manifest_sha256'] === $hash && (int)$header['item_count'] === 1, 'header immutable fields enforced');
    $app->prepare("UPDATE photo_backup_items SET backup_id=?,user_id='changed',plant_id='changed',generation=9,variant='thumbnail',storage_key='changed',byte_size=13,sha256=REPEAT('d',64),copied_at=UTC_TIMESTAMP(6) WHERE storage_key='fixture-key'")->execute([$other]);
    $item = $app->query('SELECT * FROM photo_backup_items')->fetch();
    check($item['backup_id'] === $id && $item['user_id'] === 'fixture' && $item['plant_id'] === 'plant'
        && (int)$item['generation'] === 1 && $item['variant'] === 'original' && $item['storage_key'] === 'fixture-key'
        && (int)$item['byte_size'] === 12 && $item['sha256'] === $hash && $item['copied_at'] !== null, 'item immutable fields and permitted copy timestamp enforced');
    rejects(fn()=>$app->exec('DELETE FROM photo_backup_items'), 'item retention trigger rejects deletion');
    rejects(fn()=>$app->prepare('DELETE FROM photo_backups WHERE id=?')->execute([$other]), 'header retention trigger rejects deletion');
    rejects(fn()=>$insert->execute([$id,'late-key',$hash]), 'sealed backup rejects additional item');
    check((int)$app->query('SELECT COUNT(*) FROM photo_backup_items')->fetchColumn() === 1 && (int)$app->query('SELECT COUNT(*) FROM photo_backups')->fetchColumn() === 2, 'trigger denials preserved rows');
} finally {
    $connections = [];
    $pdo = $runner = $app = $insert = $connection = $q = null;
    if ($created) $admin->exec("DROP DATABASE `$database`");
    foreach ($accounts as $account) $admin->exec('DROP USER '.$account);
}
