<?php
declare(strict_types=1);
namespace Ficus;

final class MigrationVerifier
{
    public static function snapshotDigest(array $versions): string
    {
        ksort($versions, SORT_STRING);
        $digest = hash_init('sha256');
        foreach ($versions as $id => $updated) {
            if (!is_string($updated) || $updated === '') throw new \RuntimeException('Invalid snapshot metadata');
            hash_update($digest, strlen((string) $id).':'.$id.':'.$updated."\n");
        }
        return hash_final($digest);
    }

    public static function verify(LocalFiles $files, string $manifestFile, bool $allowMissing = false): array
    {
        if (is_link($manifestFile) || !is_file($manifestFile)) throw new \RuntimeException('Manifest unavailable');
        $manifest = json_decode(file_get_contents($manifestFile), true, 32, JSON_THROW_ON_ERROR);
        return self::manifest($files, $manifest, $allowMissing);
    }

    public static function manifest(LocalFiles $files, array $manifest, bool $allowMissing = false): array
    {
        if (($manifest['version'] ?? null) !== 1 || ($manifest['complete'] ?? null) !== true
            || !is_array($manifest['objects'] ?? null) || !array_is_list($manifest['objects'])
            || count($manifest['objects']) !== ($manifest['count'] ?? null) || !$manifest['count']) throw new \RuntimeException('Invalid manifest');
        $keys = [];
        $total = 0;
        $missingBytes = 0;
        $missingCount = 0;
        foreach ($manifest['objects'] as $entry) {
            $key = $entry['key'] ?? '';
            if (!LocalFiles::validKey($key) || !str_contains($key, '/photos/') || isset($keys[$key])
                || !is_int($entry['size'] ?? null) || $entry['size'] < 1 || !is_string($entry['sha256'] ?? null)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $entry['sha256'])) throw new \RuntimeException('Invalid manifest entry');
            $path = $files->path($key);
            if ($allowMissing && !file_exists($path)) { $missingCount++; $missingBytes += $entry['size']; }
            elseif (!is_file($path) || filesize($path) !== $entry['size'] || !hash_equals($entry['sha256'], hash_file('sha256', $path))) throw new \RuntimeException('Photo verification failed');
            $keys[$key] = true;
            $total += $entry['size'];
        }
        if ($total !== ($manifest['totalBytes'] ?? null)) throw new \RuntimeException('Invalid manifest total');
        return ['count' => count($keys), 'totalBytes' => $total, 'keys' => $keys, 'missingCount' => $missingCount, 'missingBytes' => $missingBytes];
    }
}
