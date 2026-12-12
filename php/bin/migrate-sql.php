<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config, Connection, Migrations};
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
try {
    $args = array_slice($argv, 1);
    if ($args !== ['--apply'] && $args !== ['--check']) throw new RuntimeException('Use --apply or --check');
    $runner = new Migrations(Connection::open(Config::environment()), dirname(__DIR__).'/migrations');
    if ($args === ['--apply']) $runner->apply();
    $runner->assertCompatible();
    fwrite(STDOUT, "SQL schema verified.\n");
} catch (Throwable $e) {
    // Exceptions can contain DSN/SQL/values. Never print an upstream message.
    fwrite(STDERR, "SQL schema operation failed; check configuration, compatibility and migration state privately.\n"); exit(1);
}
