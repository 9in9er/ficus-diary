<?php
declare(strict_types=1);

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function digest(string $file): string
{
    check(is_file($file) && !is_link($file), 'Missing or unsafe file');
    return hash_file('sha256', $file);
}

function filesIn(string $dir): array
{
    check(is_dir($dir) && !is_link($dir), 'Unsafe directory');
    $result = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = $file->getPathname();
        $name = str_replace('\\', '/', substr($path, strlen($dir) + 1));
        $result[$name] = digest($path);
    }
    ksort($result);
    return $result;
}

function publishFile(string $source, string $target, string $hash): void
{
    $temp = $target.'.'.bin2hex(random_bytes(8)).'.tmp';
    try {
        check(copy($source, $temp) && digest($temp) === $hash, 'Copy verification failed');
        $mode = is_file($target) ? fileperms($target) & 0777 : 0644;
        check(chmod($temp, $mode) && rename($temp, $target), 'Atomic replace failed');
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function publicTarget(string $web, string $path, bool $create = true): string
{
    check((bool)preg_match('~^(?:index\.html|robots\.txt|asset-manifest\.json|favicon/[\w.-]+\.(?:png|ico|svg|webmanifest)|static/(?:js|css|media)/[\w.-]+\.[a-f0-9]{8,64}\.(?:js(?:\.LICENSE\.txt)?|css|woff2?|png|jpg|webp|svg))$~D', $path), 'Unexpected public path');
    $dir = $web;
    foreach (explode('/', dirname($path)) as $part) {
        if ($part === '.') continue;
        $dir .= '/'.$part;
        check(!is_link($dir), 'Linked public directory');
        if ($create && !is_dir($dir)) check(mkdir($dir, 0755), 'Cannot create asset directory');
    }
    check(!is_link("$web/$path"), 'Linked public file');
    return "$web/$path";
}

function verifySchema(string $private): void
{
    $config = require "$private/config.php";
    foreach ($config as $key => $value) {
        check((bool)preg_match('/^FICUS_[A-Z0-9_]+$/D', $key) && is_string($value) && putenv("$key=$value"), 'Invalid environment');
    }
    require "$private/php/vendor/autoload.php";
    $pdo = Ficus\Next\Connection::open(Ficus\Next\Config::environment());
    check(Ficus\Next\Migrations::MAX_VERSION === 16, 'Schema approval required');
    (new Ficus\Next\Migrations($pdo, "$private/php/migrations"))->assertCompatible();
}

function readState(string $file): array
{
    return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
}

function saveState(string $file, array $state): void
{
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    check(file_put_contents("$file.new", $json) === strlen($json) && rename("$file.new", $file), 'Cannot store deployment state');
}

// A pending transaction also survives a disconnected SSH session.
function restore(string $web, string $private, string $snapshot, array $plan): void
{
    foreach ($plan['old'] as $name => $hash) {
        if ($hash !== null) check(digest("$snapshot/web/$name") === $hash, 'Damaged rollback file');
    }
    if ($plan['backend'] && is_dir("$snapshot/php")) {
        check(filesIn("$snapshot/php") === $plan['hashes'], 'Damaged rollback backend');
        if (is_dir("$private/php")) check(rename("$private/php", "$snapshot/outgoing"), 'Cannot detach backend');
        check(rename("$snapshot/php", "$private/php"), 'Cannot restore backend');
    }
    // Old hashed assets stay available, including for tabs opened before the switch.
    foreach ($plan['old'] as $name => $hash) {
        $target = publicTarget($web, $name);
        if ($hash !== null) publishFile("$snapshot/web/$name", $target, $hash);
        elseif (is_file($target)) check(unlink($target), 'Cannot remove new file');
    }
    saveState("$private/.deploy/current", $plan['before']);
}

function release(string $web, string $private, string $stage, string $action, string $revision,
    string $initialBundle = '95426f34b5c0bf6770eb306424d8c1a08b554ad68fe9e5caf2b475d56e8f55cc'): void
{
    // SSH may have disconnected after saving the old PHP and before installing its successor.
    check(is_dir($web) && ($action === 'rollback' || is_dir("$private/php")) && !is_link("$private/php"), 'Check release paths');
    $state = "$private/.deploy";
    if ($action !== 'verify' && !is_dir($state)) check(mkdir($state, 0700), 'Cannot create private state');
    check(!is_link($state), 'Invalid state path');
    if ($action !== 'verify' || is_file("$state/lock")) {
        $lock = fopen("$state/lock", $action === 'verify' ? 'r' : 'c');
        check(flock($lock, LOCK_EX | LOCK_NB), 'Deployment in progress');
    }
    $current = is_file("$state/current") ? readState("$state/current") : [
        'revision' => '531ee93', 'backend' => '52f309594fd0192ce6340fca32ec365a8f172475', 'previous' => null,
    ];
    if ($action === 'rollback') {
        $pending = is_file("$state/pending");
        $id = $pending ? trim(file_get_contents("$state/pending")) : $current['previous'];
        check(is_string($id) && preg_match('/^[a-f0-9]{24}$/D', $id), 'No previous release');
        $plan = readState("$state/$id/plan");
        check($plan['revision'] === $revision && ($pending || $current['revision'] === $revision), 'Unexpected rollback revision');
        restore($web, $private, "$state/$id", $plan);
        if ($pending) unlink("$state/pending");
        echo "Rollback complete\n";
        return;
    }
    check(!file_exists("$state/pending"), 'Recover interrupted deployment first');
    check(trim(file_get_contents("$stage/revision")) === $revision, 'Wrong revision');
    $backend = trim(file_get_contents("$stage/backend"));
    $replace = $current['backend'] !== $backend;
    check(filesIn("$private/php/migrations") === filesIn("$stage/php/migrations"), 'Schema approval required');
    if ($current['previous'] === null) {
        $entry = '/static/js/main.c6cbeb52.js';
        check(str_contains(file_get_contents("$web/index.html"), $entry), 'Unexpected initial index');
        check(digest($web.$entry) === $initialBundle, 'Unexpected initial JavaScript');
        foreach (file("$stage/baseline", FILE_IGNORE_NEW_LINES) as $line) {
            check((bool)preg_match('~^100644 blob ([a-f0-9]{40})\tphp/(.+)$~D', $line, $match), 'Bad baseline');
            $file = "$private/php/".$match[2];
            check(is_file($file) && !is_link($file), 'Missing initial PHP source');
            $bytes = str_replace("\r\n", "\n", file_get_contents($file));
            check(sha1("blob ".strlen($bytes)."\0".$bytes) === $match[1], 'Initial PHP differs');
        }
    }
    if (isset($current['index'])) {
        check(digest("$web/index.html") === $current['index'], 'Live index differs from last publication');
    }
    $webFiles = filesIn("$stage/web");
    check(isset($webFiles['index.html']), 'Missing index');
    $index = $webFiles['index.html'];
    unset($webFiles['index.html']);
    $webFiles['index.html'] = $index;
    foreach ($webFiles as $name => $hash) {
        $target = publicTarget($web, $name, false);
        if (str_starts_with($name, 'static/') && is_file($target)) {
            check(digest($target) === $hash, 'Asset hash collision');
        }
    }
    if ($action === 'verify') {
        echo $replace ? "Preflight passed for full release\n" : "Preflight passed for frontend\n";
        return;
    }
    check($action === 'publish', 'Unknown action');
    $id = bin2hex(random_bytes(12));
    $snapshot = "$state/$id";
    check(mkdir($snapshot, 0700), 'Cannot create snapshot');
    $old = [];
    $changes = [];
    foreach ($webFiles as $name => $hash) {
        $target = publicTarget($web, $name);
        $prior = is_file($target) ? digest($target) : null;
        if ($prior === $hash && $name !== 'index.html') continue;
        if (str_starts_with($name, 'static/')) {
            check($prior === null, 'Asset hash collision');
            publishFile("$stage/web/$name", $target, $hash);
            continue;
        }
        $old[$name] = $prior;
        $changes[$name] = $hash;
        if ($prior !== null) {
            $directory = dirname("$snapshot/web/$name");
            if (!is_dir($directory)) mkdir($directory, 0700, true);
            publishFile($target, "$snapshot/web/$name", $prior);
        }
    }
    $plan = ['revision' => $revision, 'before' => $current, 'old' => $old, 'backend' => $replace,
        'hashes' => $replace ? filesIn("$private/php") : []];
    saveState("$snapshot/plan", $plan);
    check(file_put_contents("$state/pending", $id) === strlen($id), 'Cannot record transaction');
    try {
        if ($replace) {
            check(chmod("$stage/php", fileperms("$private/php") & 0777), 'Cannot preserve directory permissions');
            check(rename("$private/php", "$snapshot/php"), 'Cannot save PHP');
            check(rename("$stage/php", "$private/php"), 'Cannot activate PHP');
        }
        foreach ($changes as $name => $hash) publishFile("$stage/web/$name", "$web/$name", $hash);
        saveState("$state/current", ['revision' => $revision, 'backend' => $backend, 'index' => $index, 'previous' => $id]);
        check(unlink("$state/pending"), 'Cannot commit switch');
    } catch (Throwable $failure) {
        restore($web, $private, $snapshot, $plan);
        unlink("$state/pending");
        throw $failure;
    }
    echo $replace ? "PHP and frontend published\n" : "Frontend published\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    error_reporting(E_ALL);
    set_error_handler(static function () { throw new RuntimeException('Filesystem or runtime check failed'); });
    try {
        [$script, $private, $action, $revision] = $argv;
        $web = '/var/www/u3758882/data/www/ficus-diary.ru/public';
        check(PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80500 && realpath($private) === $private
            && realpath($web) === $web && !str_starts_with($private, "$web/")
            && preg_match('~/ficus-sql-release-[a-f0-9]+/private$~D', $private), 'Check hosting layout');
        check(is_file("$web/api.php") && is_file("$private/config.php"), 'Missing live entry points');
        if ($action !== 'rollback') {
            check(putenv("FICUS_PUBLIC_ROOT=$web"), 'Invalid public root');
            verifySchema($private);
        }
        release($web, $private, __DIR__, $action, $revision);
    } catch (Throwable $error) {
        fwrite(STDERR, "Release stopped. Check private paths, revision, SQL schema and rollback state.\n");
        exit(1);
    }
}
