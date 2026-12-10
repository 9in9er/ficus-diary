<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0'); ini_set('log_errors', '0');
require dirname(__DIR__).'/vendor/autoload.php';
$bufferLevel = ob_get_level(); ob_start(static fn(string $output): string => '');
$success = false;
try {
    if ($argc !== 3 || !preg_match('/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/D', $argv[2])) throw new RuntimeException();
    $config = (static fn(string $file): mixed => require Ficus\Application::privatePath($file, ''))($argv[1]);
    if (($config['project_id'] ?? null) !== $argv[2]) throw new RuntimeException();
    $credentials = json_decode(file_get_contents(Ficus\Application::privatePath($config['service_account_file'] ?? '', '')), true, 32, JSON_THROW_ON_ERROR);
    if (($credentials['project_id'] ?? null) !== $argv[2]) throw new RuntimeException();
    $db = new Ficus\Firestore(new GuzzleHttp\Client(), new Google\Auth\Credentials\ServiceAccountCredentials(['https://www.googleapis.com/auth/datastore'], $credentials), $argv[2]);
    $db->transaction(static function () use ($db): void {
        if ($db->get('_careHistoryRollout/enforced') === null) $db->create('_careHistoryRollout/enforced', ['enabled' => true]);
    });
    $success = $db->get('_careHistoryRollout/enforced') !== null;
} catch (Throwable) { /* Sanitized below; never reset an existing gate. */ }
finally { while (ob_get_level() > $bufferLevel) ob_end_clean(); }
if (!$success) { fwrite(STDERR, "Care history gate activation not confirmed. Retain the current backend and gate; stop publication.\n"); exit(1); }
echo "Care history gate verified; publishing the prepared frontend next.\n";
