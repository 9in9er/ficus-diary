<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0'); ini_set('log_errors', '0');
require dirname(__DIR__).'/vendor/autoload.php';
$bufferLevel = ob_get_level(); ob_start(static fn(string $output): string => '');
$summary = null;
try {
    if (!in_array($argc, [3, 4], true)) throw new RuntimeException();
    $config = (static fn(string $file): mixed => require $file)($argv[1]);
    $files = new Ficus\LocalFiles($config['storage_root']);
    $result = Ficus\MigrationVerifier::verify($files, $argv[2]);
    $receipt = $argc === 4 ? json_decode(file_get_contents($argv[3]), true, 16, JSON_THROW_ON_ERROR) : null;
    if ($receipt !== null) Ficus\MigrationReferenceVerifier::receipt($config, $receipt, $result['count'], $result['totalBytes'], false);
    $references = Ficus\MigrationReferenceVerifier::verify($config, $result['keys'], $receipt);
    $summary = 'Verified '.$result['count'].' objects, '.$result['totalBytes'].' bytes, '.$references." Firestore references.\n";
} catch (Throwable) { /* Sanitized below. */ }
finally { while (ob_get_level() > $bufferLevel) ob_end_clean(); }
if ($summary === null) { fwrite(STDERR, "Verification failed. Do not switch traffic; check private files, manifest, frozen snapshot and Firestore references.\n"); exit(1); }
echo $summary;
