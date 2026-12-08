<?php
declare(strict_types=1);
// Private SSH-only protocol receiver. Not reachable from the HTTP router.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0'); ini_set('log_errors', '0'); ini_set('zend.exception_ignore_args', '1');
umask(0077);
require dirname(__DIR__).'/vendor/autoload.php';
set_error_handler(static function (int $severity): bool { if (!(error_reporting() & $severity)) return false; throw new RuntimeException(); });
$stage = 'header';
try {
    if ($argc !== 3 || !in_array($argv[2], ['preflight', 'copy', 'verify'], true) || PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) throw new RuntimeException();
    $line = fgets(STDIN, 16 * 1024 * 1024 + 1);
    if ($line === false || !str_ends_with($line, "\n")) throw new RuntimeException();
    $header = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if (($header['protocol'] ?? null) !== 'ficus-regru-photo-copy/v1' || ($header['mode'] ?? null) !== $argv[2]) throw new RuntimeException();
    $stage = 'private target configuration';
    ob_start(static fn(string $output): string => '');
    try { $config = (static fn(string $file): mixed => require $file)($argv[1]); } finally { ob_end_clean(); }
    $base = dirname(dirname($argv[1]));
    if (is_link($argv[1]) || (fileperms($argv[1]) & 0077) !== 0 || !is_array($config)
        || ($config['project_id'] ?? null) !== ($header['projectId'] ?? null)
        || ($config['storage_root'] ?? null) !== $base.'/private/photos'
        || ($config['service_account_file'] ?? null) !== $base.'/private/firebase-service-account.json'
        || (fileperms($base.'/private') & 0077) !== 0 || is_link($base.'/private')) throw new RuntimeException();
    $files = new Ficus\LocalFiles($config['storage_root']);
    if ((fileperms($files->root) & 0077) !== 0 || !is_writable($files->root)) throw new RuntimeException();
    if ($argv[2] === 'preflight') {
        $bytes = $header['requiredBytes'] ?? null;
        if (!is_int($bytes) || $bytes < 1 || disk_free_space($files->root) < $bytes + 32 * 1024 * 1024 || !function_exists('link')) throw new RuntimeException();
        $stage = 'read-only Firestore access and prepared snapshot';
        $prepared = $header['preparedReceipt'] ?? null;
        if (!is_array($prepared) || ($prepared['projectId'] ?? null) !== $config['project_id'] || !is_string($prepared['plantsDigest'] ?? null)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $prepared['plantsDigest'])) throw new RuntimeException();
        Ficus\MigrationReferenceVerifier::verify($config, null, $prepared);
        echo json_encode(['ok' => true, 'php84' => true, 'projectMatches' => true, 'capacityOk' => true, 'firestoreSnapshotMatches' => true], JSON_THROW_ON_ERROR)."\n";
        exit;
    }
    $stage = 'manifest and frozen snapshot';
    $manifest = $header['manifest'] ?? null; $receipt = $header['receipt'] ?? null;
    if (!is_array($manifest) || !is_array($receipt)) throw new RuntimeException();
    $checked = Ficus\MigrationVerifier::manifest($files, $manifest, $argv[2] === 'copy');
    Ficus\MigrationReferenceVerifier::receipt($config, $receipt, $checked['count'], $checked['totalBytes'], $argv[2] === 'copy');
    Ficus\MigrationReferenceVerifier::verify($config, $checked['keys'], $receipt);
    if ($argv[2] === 'copy') {
        $stage = 'immutable photo stream';
        $missing = Ficus\PhotoCopyReceiver::missing($files, $manifest);
        if (disk_free_space($files->root) < $checked['missingBytes'] + 32 * 1024 * 1024) throw new RuntimeException();
        echo json_encode(['ready' => true, 'missingKeys' => array_column($missing, 'key')], JSON_THROW_ON_ERROR)."\n";
        fflush(STDOUT);
        Ficus\PhotoCopyReceiver::receive($files, $missing, STDIN);
    }
    $stage = 'complete target verification';
    Ficus\MigrationVerifier::manifest($files, $manifest);
    $references = Ficus\MigrationReferenceVerifier::verify($config, $checked['keys'], $receipt);
    $run = Ficus\LocalFiles::uuid(); $metadata = $base.'/private/migration';
    if (is_link($metadata)) throw new RuntimeException();
    if (!is_dir($metadata) && !mkdir($metadata, 0700)) throw new RuntimeException();
    if (!mkdir($metadata.'/'.$run, 0700)) throw new RuntimeException();
    foreach (['manifest.json' => $manifest, 'receipt.json' => $receipt] as $name => $value) {
        if (file_put_contents($metadata.'/'.$run.'/'.$name, json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX) === false) throw new RuntimeException();
        chmod($metadata.'/'.$run.'/'.$name, 0600);
    }
    if (file_put_contents($metadata.'/'.$run.'/verified.txt', "verified\n", LOCK_EX) === false) throw new RuntimeException();
    echo json_encode(['ok' => true, 'objects' => $checked['count'], 'bytes' => $checked['totalBytes'], 'references' => $references], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable) {
    fwrite(STDERR, 'Private migration protocol failed at: '.$stage.". No exception details or configuration values printed.\n");
    exit(1);
}
