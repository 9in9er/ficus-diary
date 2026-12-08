<?php
declare(strict_types=1);
namespace Ficus;

use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;

final class MigrationReferenceVerifier
{
    public static function receipt(array $config, array $receipt, int $count, int $bytes, bool $fresh): void
    {
        if (($receipt['version'] ?? null) !== 1 || ($receipt['freezeConfirmed'] ?? null) !== true
            || ($receipt['projectId'] ?? null) !== $config['project_id'] || !is_string($receipt['plantsDigest'] ?? null)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $receipt['plantsDigest'])
            || ($receipt['sourceObjects'] ?? null) !== $count || ($receipt['sourceBytes'] ?? null) !== $bytes) throw new \RuntimeException('Invalid receipt');
        $read = is_string($receipt['readTime'] ?? null) ? strtotime($receipt['readTime']) : false;
        $frozen = is_string($receipt['frozenAt'] ?? null) ? strtotime($receipt['frozenAt']) : false;
        $created = is_string($receipt['createdAt'] ?? null) ? strtotime($receipt['createdAt']) : false;
        if ($read === false || $frozen === false || $created === false || $read < $frozen + 360 || $created < $read
            || ($fresh && (time() - $read > 3600 || time() - $created > 3600 || $created > time() + 60))) throw new \RuntimeException('Fresh frozen snapshot required');
    }

    /** Read-only IAM access. No user tokens, writes, response bodies or document fields are printed. */
    public static function verify(array $config, ?array $keys, ?array $receipt = null): int
    {
        $credentials = json_decode(file_get_contents($config['service_account_file']), true, 32, JSON_THROW_ON_ERROR);
        if (($credentials['project_id'] ?? null) !== $config['project_id']) throw new \RuntimeException('Project mismatch');
        $auth = new ServiceAccountCredentials(['https://www.googleapis.com/auth/datastore'], $credentials);
        $token = $auth->fetchAuthToken()['access_token'];
        $http = new Client(['timeout' => 60, 'connect_timeout' => 10, 'allow_redirects' => false]);
        $pageToken = null; $references = 0; $versions = []; $seenTokens = [];
        $prefix = 'projects/'.$config['project_id'].'/databases/(default)/documents/plants/';
        do {
            $query = 'pageSize=100&mask.fieldPaths=userId&mask.fieldPaths=photoKey&mask.fieldPaths=photoThumbKey';
            if ($pageToken !== null) $query .= '&pageToken='.rawurlencode($pageToken);
            $response = $http->get('https://firestore.googleapis.com/v1/'.substr($prefix, 0, -1),
                ['headers' => ['Authorization' => 'Bearer '.$token], 'query' => $query]);
            $page = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
            if (isset($page['documents']) && !is_array($page['documents'])) throw new \RuntimeException('Invalid page');
            foreach ($page['documents'] ?? [] as $document) {
                $name = $document['name'] ?? '';
                $id = basename($name);
                if (!str_starts_with($name, $prefix) || substr($name, strlen($prefix)) !== $id || $id === ''
                    || !is_string($document['updateTime'] ?? null) || array_key_exists($id, $versions)) throw new \RuntimeException('Unexpected document');
                $versions[$id] = $document['updateTime'];
                $plant = array_map(Firestore::decode(...), $document['fields'] ?? []);
                foreach (['photoKey', 'photoThumbKey'] as $field) {
                    $value = $plant[$field] ?? null;
                    if ($value === null || $value === '') continue;
                    if (!is_string($plant['userId'] ?? null) || !LocalFiles::owns($plant['userId'], $id, $value) || ($keys !== null && !isset($keys[$value]))) throw new \RuntimeException('Missing or foreign referenced object');
                    $references++;
                }
            }
            $next = $page['nextPageToken'] ?? null;
            if ($next !== null && (!is_string($next) || $next === '' || isset($seenTokens[$next]))) throw new \RuntimeException('Invalid pagination');
            if ($next !== null) $seenTokens[$next] = true;
            $pageToken = $next;
        } while ($pageToken !== null);
        if ($receipt !== null && (count($versions) !== ($receipt['documentCount'] ?? null)
            || !hash_equals($receipt['plantsDigest'], MigrationVerifier::snapshotDigest($versions)))) throw new \RuntimeException('Firestore changed since frozen backup');
        return $references;
    }
}
