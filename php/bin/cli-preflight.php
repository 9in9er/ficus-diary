<?php
declare(strict_types=1);
// Private, read-only CLI diagnostic. Never expose this file through a web route.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$stage = 'PHP version (requires 8.4)';
$passed = [];
$failure = null;
$bufferLevel = ob_get_level();
$load = static function (string $file): mixed { return require $file; };
// Discard unexpected output from private config/bootstrap, including on exceptions.
ob_start();
set_error_handler(static function (int $severity): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new RuntimeException('Runtime warning');
});
try {
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) throw new RuntimeException();
    $passed[] = $stage;
    foreach (['curl', 'openssl', 'gd', 'fileinfo', 'mbstring', 'sodium', 'iconv'] as $extension) {
        $stage = 'extension '.$extension;
        if (!extension_loaded($extension)) throw new RuntimeException();
    }
    $passed[] = 'required extensions';
    $stage = 'GD WebP support';
    if (!(gd_info()['WebP Support'] ?? false)) throw new RuntimeException();
    $passed[] = $stage;

    $stage = 'deployment base';
    if ($argc !== 2 || !is_dir($argv[1])) throw new RuntimeException();
    $base = rtrim($argv[1], '/');
    $configFile = $base.'/private/config.php';
    $accountFile = $base.'/private/firebase-service-account.json';
    $storage = $base.'/private/photos';
    $paths = [
        'private directory' => [$base.'/private', true],
        'photo storage directory' => [$storage, true],
        'private configuration file' => [$configFile, false],
        'service account file' => [$accountFile, false],
        'deployment marker' => [$base.'/private/.ficus-deploy-target', false],
    ];
    foreach ($paths as $label => [$path, $directory]) {
        $stage = $label.' access/permissions';
        if (is_link($path) || !is_readable($path) || ($directory ? !is_dir($path) : !is_file($path))
            || (fileperms($path) & 0077) !== 0) throw new RuntimeException();
    }
    $passed[] = 'private paths and permissions'; // An empty marker is valid.
    $stage = 'photo storage write access';
    if (!is_writable($storage)) throw new RuntimeException();
    $passed[] = $stage; // No test files or photos are created.

    $stage = 'private configuration load';
    $config = $load($configFile);
    if (!is_array($config)) throw new RuntimeException();
    $stage = 'configured private paths';
    if (($config['storage_root'] ?? null) !== $storage || ($config['service_account_file'] ?? null) !== $accountFile) throw new RuntimeException();
    $passed[] = $stage;
    $stage = 'permanent deletion and diagnostics disabled';
    if (($config['enable_permanent_delete'] ?? null) !== false || ($config['diagnostic_token'] ?? null) !== '' || ($config['diagnostic_until'] ?? null) !== 0) throw new RuntimeException();
    $passed[] = $stage;
    $stage = 'signing key configuration';
    if (!is_string($config['signing_key_base64'] ?? null)) throw new RuntimeException();
    $key = base64_decode($config['signing_key_base64'], true);
    if ($key === false || strlen($key) < 32) throw new RuntimeException();
    $passed[] = $stage;
    $stage = 'service account JSON and project consistency';
    $account = json_decode(file_get_contents($accountFile), true, 32, JSON_THROW_ON_ERROR);
    if (!is_string($config['project_id'] ?? null) || ($account['project_id'] ?? null) !== $config['project_id']) throw new RuntimeException();
    $passed[] = $stage;

    $stage = 'Composer dependencies and application bootstrap';
    $_SERVER['DOCUMENT_ROOT'] = $base.'/public';
    $create = $load($base.'/private/app/bootstrap.php');
    $app = $create($configFile);
    $passed[] = $stage;
    $stage = 'unauthenticated API guard';
    if ($app->handle(['REQUEST_URI' => '/api/photos', 'REQUEST_METHOD' => 'POST'], [], '{}')[0] !== 401) throw new RuntimeException();
    $passed[] = $stage;
} catch (Throwable) {
    // Print only the fixed stage label; never exception messages, traces or values.
    $failure = $stage;
} finally {
    restore_error_handler();
    while (ob_get_level() > $bufferLevel) ob_end_clean();
}
echo 'CLI PHP: '.PHP_VERSION."\n";
foreach ($passed as $label) echo 'PASS '.$label."\n";
if ($failure !== null) {
    fwrite(STDERR, 'CLI preflight failed at: '.$failure.". Inspect that setting privately.\n");
    exit(1);
}
echo "CLI runtime, private permissions and application bootstrap: OK\n";
