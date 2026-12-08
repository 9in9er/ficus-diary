<?php
declare(strict_types=1);
// CLI only, read-only. Uses IAM credentials to check ALL current Firestore photo references.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\LocalFiles;
use Ficus\MigrationVerifier;
use Ficus\Firestore;
use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;

try {
    if ($argc !== 3) throw new RuntimeException('Usage: php verify-migration.php PRIVATE_CONFIG PRIVATE_MANIFEST');
    $config = require $argv[1];
    $files = new LocalFiles($config['storage_root']);
    $result = MigrationVerifier::verify($files, $argv[2]);
    $credentials = json_decode(file_get_contents($config['service_account_file']), true, 32, JSON_THROW_ON_ERROR);
    if (($credentials['project_id'] ?? null) !== $config['project_id']) throw new RuntimeException('Project mismatch');
    $auth = new ServiceAccountCredentials(['https://www.googleapis.com/auth/datastore'], $credentials);
    $token = $auth->fetchAuthToken()['access_token'];
    $http = new Client(['timeout' => 60, 'connect_timeout' => 10, 'allow_redirects' => false]);
    $pageToken = null;
    $references = 0;
    do {
        // Guzzle's array query encoding is not the repeated field syntax required by Google.
        $queryString = 'pageSize=100&mask.fieldPaths=userId&mask.fieldPaths=photoKey&mask.fieldPaths=photoThumbKey';
        if ($pageToken !== null) $queryString .= '&pageToken='.rawurlencode($pageToken);
        $response = $http->get('https://firestore.googleapis.com/v1/projects/'.rawurlencode($config['project_id']).'/databases/(default)/documents/plants',
            ['headers' => ['Authorization' => 'Bearer '.$token], 'query' => $queryString]);
        $page = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        foreach ($page['documents'] ?? [] as $document) {
            $plant = array_map(Firestore::decode(...), $document['fields'] ?? []);
            $id = basename($document['name']);
            foreach (['photoKey', 'photoThumbKey'] as $field) {
                if (empty($plant[$field])) continue;
                if (!is_string($plant['userId'] ?? null) || !LocalFiles::owns($plant['userId'], $id, $plant[$field])
                    || !isset($result['keys'][$plant[$field]])) throw new RuntimeException('Missing or invalid referenced object');
                $references++;
            }
        }
        $next = $page['nextPageToken'] ?? null;
        if ($next !== null && $next === $pageToken) throw new RuntimeException('Invalid pagination');
        $pageToken = $next;
    } while ($pageToken !== null);
    echo 'Verified '.$result['count'].' objects, '.$result['totalBytes'].' bytes, '.$references." Firestore references.\n";
} catch (Throwable) {
    fwrite(STDERR, "Verification failed. Do not switch traffic; check private files, manifest, credentials and Firestore references.\n");
    exit(1);
}
