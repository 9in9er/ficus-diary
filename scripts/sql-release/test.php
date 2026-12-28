<?php
declare(strict_types=1);
require __DIR__.'/switch.php';

function writeFixture(string $file, string $value): void
{
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0700, true);
    check(file_put_contents($file, $value) === strlen($value), 'Fixture failed');
}

function reject(callable $fn, string $expected): void
{
    try {
        $fn();
    } catch (RuntimeException $error) {
        check($error->getMessage() === $expected, 'Wrong rejection: '.$error->getMessage());
        return;
    }
    throw new RuntimeException("Expected $expected");
}

$root = sys_get_temp_dir().'/ficus-switch-'.bin2hex(random_bytes(10));
$private = "$root/private";
$web = "$root/public";
$stage = "$root/candidate";
$old = '/static/js/main.c6cbeb52.js';
$rev = str_repeat('a', 40);
try {
    writeFixture("$private/config.php", 'fixture');
    writeFixture("$private/auth-key", 'fixture');
    writeFixture("$web/api.php", 'fixture');
    writeFixture("$web/.htaccess", 'fixture');
    writeFixture("$web/index.html", $old);
    writeFixture("$web/$old", 'old');
    writeFixture("$stage/web/index.html", '/static/js/main.12345678.js');
    writeFixture("$stage/web/static/js/main.12345678.js", 'new');
    writeFixture("$stage/web/robots.txt", 'robots');
    writeFixture("$stage/backend", '52f309594fd0192ce6340fca32ec365a8f172475');
    writeFixture("$stage/revision", $rev);
    writeFixture("$stage/baseline", "100644 blob ".sha1("blob 3\0old")."\tphp/next-http.php\n");
    writeFixture("$private/php/next-http.php", 'old');
    writeFixture("$stage/php/next-http.php", 'new');
    foreach ([$private, $stage] as $base) writeFixture("$base/php/migrations/016.sql", 'v16');
    $run = static fn(string $action) => release($web, $private, $stage, $action, $rev, hash('sha256', 'old'));
    $run('verify');
    check(!is_file("$web/static/js/main.12345678.js") && !is_dir("$private/.deploy"), 'Preflight published a file');
    $run('publish');
    check(file_get_contents("$private/php/next-http.php") === 'old' && is_dir("$stage/php"), 'Frontend replaced PHP');
    check(file_get_contents("$web/index.html") === '/static/js/main.12345678.js' && is_file("$web/$old"), 'Missing assets');
    reject(fn() => release($web, $private, $stage, 'rollback', str_repeat('b', 40)), 'Unexpected rollback revision');
    $run('rollback');
    check(file_get_contents("$web/index.html") === $old && !file_exists("$web/robots.txt"), 'Bad frontend rollback');
    writeFixture("$stage/php/migrations/016.sql", 'v17');
    reject(fn() => $run('publish'), 'Schema approval required');
    writeFixture("$stage/php/migrations/016.sql", 'v16');
    writeFixture("$stage/web/static/js/main.12345678.js", 'different');
    reject(fn() => $run('publish'), 'Asset hash collision');
    writeFixture("$stage/web/static/js/main.12345678.js", 'new');
    writeFixture("$stage/backend", str_repeat('b', 40));
    $run('publish');
    check(file_get_contents("$private/php/next-http.php") === 'new', 'PHP was not switched');
    $active = readState("$private/.deploy/current");
    writeFixture("$private/.deploy/pending", $active['previous']);
    reject(fn() => $run('publish'), 'Recover interrupted deployment first');
    check(rename("$private/php", "$stage/php"), 'Cannot simulate interrupted PHP rename');
    $run('rollback');
    check(file_get_contents("$private/php/next-http.php") === 'old' && file_get_contents("$web/index.html") === $old, 'Bad full rollback');
    // A real rename failure after the PHP switch must restore both parts.
    mkdir("$web/robots.txt");
    reject(fn() => @$run('publish'), 'Atomic replace failed');
    check(!file_exists("$private/.deploy/pending") && file_get_contents("$private/php/next-http.php") === 'old'
        && file_get_contents("$web/index.html") === $old, 'Automatic recovery failed');
    foreach (["$private/config.php", "$private/auth-key", "$web/api.php", "$web/.htaccess"] as $file) {
        check(file_get_contents($file) === 'fixture', 'Protected file changed');
    }
    echo "Release tests passed\n";
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        if ($item->isDir()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir($root);
}
