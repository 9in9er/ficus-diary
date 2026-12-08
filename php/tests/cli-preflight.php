<?php
declare(strict_types=1);
// POSIX modes are part of the production security contract; Windows cannot model them.
if (PHP_OS_FAMILY === 'Windows') { echo "SKIP CLI preflight permission cases: POSIX filesystem required (run in Linux CI).\n"; exit; }

$root = sys_get_temp_dir().'/ficus-cli-tests-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
$bin = dirname(__DIR__).'/bin/cli-preflight.php';
$failures = 0;
$tests = 0;

function cliAssert(bool $condition): void { if (!$condition) throw new RuntimeException('CLI diagnostic assertion failed'); }
function cliFixture(string $root): array {
    $base = $root.'/'.bin2hex(random_bytes(8));
    mkdir($base, 0700);
    mkdir($base.'/public', 0755);
    mkdir($base.'/private', 0700);
    mkdir($base.'/private/photos', 0700);
    mkdir($base.'/private/app', 0700);
    $config = ['storage_root' => $base.'/private/photos', 'service_account_file' => $base.'/private/firebase-service-account.json',
        'project_id' => 'example-project', 'public_origin' => 'https://example.invalid', 'enable_permanent_delete' => false,
        'diagnostic_token' => '', 'diagnostic_until' => 0, 'signing_key_base64' => base64_encode(random_bytes(32))];
    file_put_contents($base.'/private/config.php', '<?php return '.var_export($config, true).';');
    file_put_contents($base.'/private/firebase-service-account.json', json_encode(['project_id' => 'example-project']));
    file_put_contents($base.'/private/.ficus-deploy-target', '');
    // Test-only bootstrap: no credentials, Firebase connections or application data.
    file_put_contents($base.'/private/app/bootstrap.php', '<?php return static function () { return new class { public function handle(...$args) { return [401]; } }; };');
    foreach (glob($base.'/private/*') as $path) if (is_file($path)) chmod($path, 0600);
    chmod($base.'/private/.ficus-deploy-target', 0600);
    return [$base, $config];
}
function cliRun(string $bin, string $base): array {
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', $bin, $base],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('CLI fixture could not start');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $status = proc_close($process);
    cliAssert(!str_contains($output, $base));
    return [$status, $output];
}
function cliTest(string $name, callable $test): void {
    global $failures, $tests;
    $tests++;
    try { $test(); echo 'PASS '.$name."\n"; }
    catch (Throwable) { $failures++; echo 'FAIL '.$name."\n"; }
}
try {
    cliTest('read-only success accepts an empty marker and preserves private files', function () use ($root, $bin): void {
        [$base] = cliFixture($root);
        $before = [hash_file('sha256', $base.'/private/config.php'), hash_file('sha256', $base.'/private/firebase-service-account.json')];
        [$status, $output] = cliRun($bin, $base);
        cliAssert($status === 0 && str_contains($output, 'CLI PHP: 8.4.') && str_contains($output, 'application bootstrap: OK'));
        cliAssert(filesize($base.'/private/.ficus-deploy-target') === 0 && count(scandir($base.'/private/photos')) === 2);
        cliAssert($before === [hash_file('sha256', $base.'/private/config.php'), hash_file('sha256', $base.'/private/firebase-service-account.json')]);
    });
    cliTest('private config, credentials, storage and marker retain strict permission checks', function () use ($root, $bin): void {
        foreach (['private/config.php', 'private/firebase-service-account.json', 'private/photos', 'private/.ficus-deploy-target'] as $name) {
            [$base] = cliFixture($root);
            chmod($base.'/'.$name, is_dir($base.'/'.$name) ? 0755 : 0644);
            [$status, $output] = cliRun($bin, $base);
            cliAssert($status === 1 && str_contains($output, 'access/permissions'));
        }
    });
    cliTest('missing signing key, mismatched project and active diagnostics fail at named stages', function () use ($root, $bin): void {
        foreach ([['signing_key_base64', '', 'signing key configuration'], ['project_id', 'other-project', 'project consistency'],
            ['diagnostic_token', bin2hex(random_bytes(32)), 'diagnostics disabled'], ['enable_permanent_delete', true, 'permanent deletion']] as [$field, $value, $stage]) {
            [$base, $config] = cliFixture($root);
            $config[$field] = $value;
            file_put_contents($base.'/private/config.php', '<?php return '.var_export($config, true).';');
            [$status, $output] = cliRun($bin, $base);
            cliAssert($status === 1 && str_contains($output, $stage));
            cliAssert(!is_string($value) || $value === '' || !str_contains($output, $value));
        }
    });
    cliTest('config output and exception contents are discarded and cannot replace stage labels', function () use ($root, $bin): void {
        [$base] = cliFixture($root);
        $sentinel = bin2hex(random_bytes(32));
        file_put_contents($base.'/private/config.php', '<?php $stage='.var_export($sentinel, true).'; echo $stage; throw new RuntimeException($stage);');
        [$status, $output] = cliRun($bin, $base);
        cliAssert($status === 1 && str_contains($output, 'private configuration load') && !str_contains($output, $sentinel));
    });
    cliTest('bootstrap output and exception contents are discarded', function () use ($root, $bin): void {
        [$base] = cliFixture($root);
        $sentinel = bin2hex(random_bytes(32));
        file_put_contents($base.'/private/app/bootstrap.php', '<?php echo '.var_export($sentinel, true).'; throw new RuntimeException('.var_export($sentinel, true).');');
        [$status, $output] = cliRun($bin, $base);
        cliAssert($status === 1 && str_contains($output, 'Composer dependencies and application bootstrap') && !str_contains($output, $sentinel));
    });
    cliTest('malformed credential JSON and symlinks are rejected without response dumps', function () use ($root, $bin): void {
        [$base] = cliFixture($root);
        $sentinel = bin2hex(random_bytes(32));
        file_put_contents($base.'/private/firebase-service-account.json', $sentinel);
        [$status, $output] = cliRun($bin, $base);
        cliAssert($status === 1 && str_contains($output, 'service account JSON') && !str_contains($output, $sentinel));
        [$base] = cliFixture($root);
        rename($base.'/private/config.php', $base.'/private/fixture.php');
        symlink($base.'/private/fixture.php', $base.'/private/config.php');
        [$status, $output] = cliRun($bin, $base);
        cliAssert($status === 1 && str_contains($output, 'private configuration file access/permissions'));
    });
} finally {
    // Only the dedicated random fixture root. Never follow symlinks during cleanup.
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) { if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname()); else rmdir($entry->getPathname()); }
    rmdir($root);
}
echo $tests.' CLI preflight tests, '.$failures." failures\n";
exit($failures ? 1 : 0);
