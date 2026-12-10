<?php
declare(strict_types=1);
// Synthetic local files only. --check must return before creating any Firestore client.
$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-gate-tests-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
$bin = dirname(__DIR__).'/bin/enable-care-history.php';
$tests = 0; $failed = 0;
function gateAssert(bool $condition): void { if (!$condition) throw new RuntimeException('Gate regression assertion failed'); }
function gateRun(array $args): array {
    global $bin;
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', $bin, ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException();
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $status = proc_close($process);
    return [$status, $out];
}
function gateTest(string $name, callable $test): void {
    global $tests, $failed; $tests++;
    try { $test(); echo 'PASS '.$name."\n"; } catch (Throwable) { $failed++; echo 'FAIL '.$name."\n"; }
}
try {
    mkdir($root.'/public'); mkdir($root.'/private'); mkdir($root.'/unrelated');
    $credentials = $root.'/private/account.json';
    file_put_contents($credentials, json_encode(['project_id' => 'example-project']));
    $config = $root.'/private/config.php';
    file_put_contents($config, '<?php return '.var_export(['project_id' => 'example-project', 'service_account_file' => $credentials], true).';');
    $args = [$config, 'example-project', $root.'/public', '--check'];
    gateTest('correct deployment public directory validates without network or database changes', function () use ($args, $root): void {
        [$status, $out] = gateRun($args);
        gateAssert($status === 0 && str_contains($out, 'no Firestore changes requested') && !str_contains($out, $root));
    });
    gateTest('missing and empty document root fail closed with a sanitized explanation', function () use ($config, $root): void {
        foreach ([[$config, 'example-project'], [$config, 'example-project', '', '--check']] as $args) {
            [$status, $out] = gateRun($args);
            gateAssert($status === 1 && str_contains($out, 'document root is required') && !str_contains($out, $root));
        }
    });
    gateTest('nonexistent, file, private and unrelated roots are rejected', function () use ($args, $root, $credentials): void {
        foreach ([$root.'/missing', $credentials, $root.'/private', $root.'/unrelated'] as $directory) {
            $attempt = $args; $attempt[2] = $directory; [$status, $out] = gateRun($attempt);
            gateAssert($status === 1 && str_contains($out, 'document root is required') && !str_contains($out, $root));
        }
    });
    gateTest('configuration and credentials inside the public directory remain forbidden', function () use ($args, $config, $root): void {
        copy($config, $root.'/public/config.php'); $attempt = $args; $attempt[0] = $root.'/public/config.php';
        [$status, $out] = gateRun($attempt); gateAssert($status === 1 && !str_contains($out, $root));
        copy($root.'/private/account.json', $root.'/public/account.json');
        file_put_contents($config, '<?php return '.var_export(['project_id' => 'example-project', 'service_account_file' => $root.'/public/account.json'], true).';');
        [$status, $out] = gateRun($args); gateAssert($status === 1 && !str_contains($out, $root));
    });
} finally {
    // Remove only the resolved temporary fixture created above, never follow symlinks.
    gateAssert(realpath(dirname($root)) === realpath(sys_get_temp_dir()) && str_starts_with(basename($root), 'ficus-gate-tests-'));
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) { if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
    rmdir($root);
}
echo "$tests gate regression tests, $failed failures\n";
exit($failed ? 1 : 0);
