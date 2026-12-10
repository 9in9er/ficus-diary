<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0'); ini_set('log_errors', '0');
require dirname(__DIR__).'/vendor/autoload.php';
$bufferLevel = ob_get_level(); ob_start(static fn(string $output): string => '');
$success = false;
$failure = 'Care history gate activation not confirmed. Retain the current backend and gate; stop publication.';
$checkOnly = false;
try {
    $failure = 'Care history gate configuration invalid: an existing deployment document root is required.';
    if (!in_array($argc, [4, 5], true) || trim($argv[3]) === '' || !is_dir($argv[3]) || is_link($argv[3])) throw new RuntimeException();
    $documentRoot = realpath($argv[3]);
    // The deploy target already defines sibling public/ and private/ directories.
    // Reject another existing directory as well as an empty/missing root.
    $expectedRoot = realpath(dirname($argv[1], 2).'/public');
    if ($documentRoot === false || $expectedRoot === false || $documentRoot !== $expectedRoot) throw new RuntimeException();
    $failure = 'Care history gate configuration invalid: check private paths, project and arguments.';
    if (($argc === 5 && $argv[4] !== '--check') || !preg_match('/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/D', $argv[2])) throw new RuntimeException();
    $checkOnly = $argc === 5;
    $config = (static fn(string $file): mixed => require Ficus\Application::privatePath($file, $documentRoot))($argv[1]);
    if (($config['project_id'] ?? null) !== $argv[2]) throw new RuntimeException();
    $credentials = json_decode(file_get_contents(Ficus\Application::privatePath($config['service_account_file'] ?? '', $documentRoot)), true, 32, JSON_THROW_ON_ERROR);
    if (($credentials['project_id'] ?? null) !== $argv[2]) throw new RuntimeException();
    if ($checkOnly) $success = true; // No credential provider, HTTP client or database is created.
    else {
        $failure = 'Care history gate activation not confirmed. Retain the current backend and gate; stop publication.';
        $db = new Ficus\Firestore(new GuzzleHttp\Client(), new Google\Auth\Credentials\ServiceAccountCredentials(['https://www.googleapis.com/auth/datastore'], $credentials), $argv[2]);
        $db->transaction(static function () use ($db): void {
            if ($db->get('_careHistoryRollout/enforced') === null) $db->create('_careHistoryRollout/enforced', ['enabled' => true]);
        });
        $success = $db->get('_careHistoryRollout/enforced') !== null;
    }
} catch (Throwable) { /* Sanitized below; never reset an existing gate. */ }
finally { while (ob_get_level() > $bufferLevel) ob_end_clean(); }
if (!$success) { fwrite(STDERR, $failure."\n"); exit(1); }
echo $checkOnly ? "Care history gate configuration verified; no Firestore changes requested.\n" : "Care history gate verified; publishing the prepared frontend next.\n";
