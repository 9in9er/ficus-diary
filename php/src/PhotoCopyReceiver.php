<?php
declare(strict_types=1);
namespace Ficus;

final class PhotoCopyReceiver
{
    public static function missing(LocalFiles $files, array $manifest): array
    {
        MigrationVerifier::manifest($files, $manifest, true);
        return array_values(array_filter($manifest['objects'], static fn(array $entry): bool => !is_file($files->path($entry['key']))));
    }

    /** Stream raw original bytes directly to immutable final paths. No S3, decoding or transcoding. */
    public static function receive(LocalFiles $files, array $missing, mixed $input): void
    {
        foreach ($missing as $entry) {
            $target = $files->path($entry['key'], true);
            $temp = $target.'.copy-'.bin2hex(random_bytes(12)).'.part';
            $handle = fopen($temp, 'xb');
            if ($handle === false) throw new \RuntimeException('Private file creation failed');
            try {
                chmod($temp, 0600); $left = $entry['size']; $hash = hash_init('sha256');
                while ($left > 0) {
                    $chunk = fread($input, min($left, 65536));
                    if ($chunk === false || $chunk === '') throw new \RuntimeException('Interrupted source stream');
                    hash_update($hash, $chunk); $offset = 0;
                    while ($offset < strlen($chunk)) {
                        $n = fwrite($handle, substr($chunk, $offset));
                        if (!$n) throw new \RuntimeException('Private file write failed');
                        $offset += $n;
                    }
                    $left -= strlen($chunk);
                }
                if (!hash_equals($entry['sha256'], hash_final($hash)) || !fflush($handle)) throw new \RuntimeException('Photo stream checksum mismatch');
                fclose($handle); $handle = null;
                if (!link($temp, $target)) throw new \RuntimeException('Immutable publication failed');
            } finally {
                if (is_resource($handle)) fclose($handle);
                if (is_file($temp)) unlink($temp);
            }
        }
        if (fread($input, 1) !== '') throw new \RuntimeException('Unexpected stream tail');
    }
}
