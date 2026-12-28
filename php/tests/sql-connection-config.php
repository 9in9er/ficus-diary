<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\Next\{Config, Connection};

function check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}

function rejects(callable $work, string $label): void
{
    try { $work(); }
    catch (InvalidArgumentException|RuntimeException) { check(true, $label); return; }
    throw new RuntimeException($label);
}

$tcp = new Config('127.0.0.1', 3307, 'synthetic', 'test', '');
check($tcp->dsn() === 'mysql:host=127.0.0.1;port=3307;dbname=synthetic;charset=utf8mb4', 'TCP DSN');
check((new Config('localhost', 3306, 'synthetic', 'test', ''))->dsn() === 'mysql:host=127.0.0.1;port=3306;dbname=synthetic;charset=utf8mb4', 'localhost explicitly uses TCP');
$socket = '/private/test/mysql.sock';
$local = new Config('', 3306, 'synthetic', 'test', '', unixSocket: $socket);
check($local->dsn() === "mysql:unix_socket=$socket;dbname=synthetic;charset=utf8mb4", 'Unix socket DSN contains no TCP fields');
foreach (['', 'relative.sock', '/tmp/../other.sock', '/tmp/mysql.sock;host=127.0.0.1', "/tmp/a\0.sock"] as $invalid) {
    rejects(fn()=>new Config('', 3306, 'synthetic', 'test', '', unixSocket: $invalid), 'invalid socket rejected');
}
rejects(fn()=>new Config('127.0.0.1', 3306, 'synthetic', 'test', '', unixSocket: $socket), 'ambiguous constructor rejected');
try {
    Connection::open(new Config('', 3306, 'synthetic', 'test', '', unixSocket: '/missing-ficus-test-'.bin2hex(random_bytes(8)).'.sock'));
    throw new LogicException('Missing socket unexpectedly opened');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Configured database Unix socket is unavailable', 'missing socket fails before PDO without TCP fallback');
}

$environment = [
    'FICUS_DB_SOCKET', 'FICUS_DB_HOST', 'FICUS_DB_PORT', 'FICUS_DB_NAME',
    'FICUS_DB_USER', 'FICUS_DB_PASSWORD', 'FICUS_API_ORIGIN',
];
$previous = [];
foreach ($environment as $key) { $previous[$key] = getenv($key); putenv($key); }
try {
    putenv('FICUS_DB_NAME=synthetic');
    putenv('FICUS_DB_USER=test');
    putenv('FICUS_DB_PASSWORD=fixture-only');
    putenv('FICUS_API_ORIGIN=https://localhost');
    putenv('FICUS_DB_HOST=127.0.0.1');
    putenv('FICUS_DB_PORT=3307');
    check(Config::environment()->dsn() === $tcp->dsn(), 'existing TCP environment');
    putenv("FICUS_DB_SOCKET=$socket");
    rejects(fn()=>Config::environment(), 'mixed environment rejected');
    putenv('FICUS_DB_HOST');
    rejects(fn()=>Config::environment(), 'socket with explicit port rejected');
    putenv('FICUS_DB_PORT');
    check(Config::environment()->dsn() === $local->dsn(), 'socket environment');
    putenv('FICUS_DB_SOCKET=');
    rejects(fn()=>Config::environment(), 'empty socket is an error');
} finally {
    foreach ($previous as $key=>$value) { putenv($value === false ? $key : "$key=$value"); }
}
