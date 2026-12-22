<?php
declare(strict_types=1);
use Ficus\Next\{Config, Connection, MigrationFailure, Migrations};
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$stage = 'bootstrap';
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $stage = 'arguments';
    $args = array_slice($argv, 1);
    if ($args !== ['--apply'] && $args !== ['--check']) throw new MigrationFailure($stage, null, null, 'invalid_arguments');
    $stage = 'configuration';
    $config = Config::environment();
    $stage = 'connect';
    $runner = new Migrations(Connection::open($config), dirname(__DIR__).'/migrations');
    $stage = 'migration';
    if ($args === ['--apply']) $runner->apply();
    $runner->assertCompatible();
    fwrite(STDOUT, "SQL schema verified.\n");
} catch (Throwable $e) {
    // Exceptions can contain DSN/SQL/values. Never print an upstream message.
    $details = $stage !== 'bootstrap' && class_exists(MigrationFailure::class)
        ? MigrationFailure::fromThrowable($e, $stage)->diagnostic()
        : ['migration'=>null, 'stage'=>'bootstrap', 'operation'=>null, 'sqlstate'=>null, 'mysql_code'=>null, 'classification'=>'operation_failed'];
    fwrite(STDERR, 'SQL schema operation failed: '.json_encode($details, JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
