<?php
declare(strict_types=1);
namespace Ficus;

final class LocalFiles
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const READ_SECONDS = 600;
    public const UPLOAD_SECONDS = 300;
    public readonly string $root;

    public function __construct(string $root)
    {
        if (!is_dir($root) || is_link($root) || !is_writable($root)) throw new \RuntimeException('Private storage unavailable');
        $this->root = realpath($root) ?: throw new \RuntimeException('Private storage unavailable');
    }

    public static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));
        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-'.dechex(8 | (hexdec($hex[16]) & 3)).substr($hex, 17, 3).'-'.substr($hex, 20);
    }

    public static function prefix(string $uid, string $plantId): string
    {
        if (!Rules::id($plantId)) throw new ApiError(400, 'Некорректный ID растения.');
        return 'plants/'.hash('sha256', $uid).'/'.$plantId.'/';
    }

    public static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('~\Aplants/[a-f0-9]{64}/[A-Za-z0-9_-]{1,128}/(?:photos|uploads)/[a-f0-9-]{36}\.webp\z~D', $key) === 1;
    }

    public static function owns(string $uid, string $plantId, mixed $key, string $directory = 'photos'): bool
    {
        return self::validKey($key) && str_starts_with($key, self::prefix($uid, $plantId).$directory.'/');
    }

    public function path(string $key, bool $mkdir = false): string
    {
        if (!self::validKey($key)) throw new ApiError(400, 'Некорректный ключ фотографии.');
        $parts = explode('/', $key);
        $filename = array_pop($parts);
        $directory = $this->root;
        foreach ($parts as $part) {
            $directory .= DIRECTORY_SEPARATOR.$part;
            if (is_link($directory)) throw new \RuntimeException('Unsafe storage path');
            if ($mkdir && !is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) throw new \RuntimeException('Storage directory failed');
            if (file_exists($directory) && (!is_dir($directory) || realpath($directory) !== $directory)) throw new \RuntimeException('Unsafe storage path');
        }
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        if (is_link($path)) throw new \RuntimeException('Unsafe storage path');
        return $path;
    }

    public function locked(string $uid, string $plantId, callable $callback, ?float $deadline = null): mixed
    {
        $directory = $this->root.DIRECTORY_SEPARATOR.'.locks';
        if (is_link($directory)) throw new \RuntimeException('Unsafe lock path');
        if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) throw new \RuntimeException('Lock directory failed');
        $path = $directory.DIRECTORY_SEPARATOR.hash('sha256', self::prefix($uid, $plantId)).'.lock';
        if (is_link($path)) throw new \RuntimeException('Unsafe lock path');
        $handle = fopen($path, 'c');
        if ($handle === false) throw new \RuntimeException('Lock failed');
        chmod($path, 0600);
        try {
            if ($deadline===null) {
                if (!flock($handle, LOCK_EX)) throw new \RuntimeException('Lock failed');
            } else {
                while (!flock($handle, LOCK_EX|LOCK_NB)) {
                    if (microtime(true)>=$deadline) throw new \RuntimeException('Lock deadline');
                    usleep(10000);
                }
            }
            return $callback();
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    /** Private regular-file stream, never decode or read the entire image into memory. */
    public function openRead(string $key): array
    {
        if(!self::validKey($key)||(explode('/',$key)[3]??null)!=='photos')throw new \RuntimeException('Photo file unavailable');
        $path=$this->path($key);clearstatcache(true,$path);
        if(!is_file($path)||realpath($path)!==$path)throw new \RuntimeException('Photo file unavailable');
        $stream=@fopen($path,'rb');if($stream===false)throw new \RuntimeException('Photo file unavailable');
        try{
            $stat=fstat($stream);$this->path($key);clearstatcache(true,$path);$named=lstat($path);
            if(!$stat||!$named||($stat['mode']&0170000)!==0100000||$stat['dev']!==$named['dev']||$stat['ino']!==$named['ino']
                ||realpath($path)!==$path||$stat['nlink']!==1||$named['nlink']!==1||$stat['size']<12||$stat['size']>self::MAX_BYTES)throw new \RuntimeException('Photo file unavailable');
            $header=fread($stream,12);
            if(strlen($header)!==12||substr($header,0,4)!=='RIFF'||substr($header,8,4)!=='WEBP'||unpack('V',substr($header,4,4))[1]+8!==$stat['size']||fseek($stream,0)!==0)throw new \RuntimeException('Photo file unavailable');
            return ['stream'=>$stream,'length'=>$stat['size']];
        }catch(\Throwable $e){fclose($stream);throw $e;}
    }

    // Called with a per-plant lock. Uploads are write-once; replay can only reuse identical bytes.
    public function accept(string $key, string $bytes, int $size): void
    {
        if (strlen($bytes) !== $size || $size < 1 || $size > self::MAX_BYTES) throw new ApiError(400, 'Некорректный размер фотографии.');
        $path = $this->path($key, true);
        if (is_file($path)) {
            if (filesize($path) !== $size || !hash_equals(hash_file('sha256', $path), hash('sha256', $bytes))) throw new ApiError(409, 'Файл загрузки уже существует.');
            return;
        }
        $this->immutableWrite($path, $bytes);
    }

    private function immutableWrite(string $path, string $bytes): void
    {
        $temp = $path.'.'.bin2hex(random_bytes(12)).'.part';
        $handle = fopen($temp, 'xb');
        if ($handle === false) throw new \RuntimeException('File creation failed');
        try {
            chmod($temp, 0600);
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $written = fwrite($handle, substr($bytes, $offset));
                if (!$written) throw new \RuntimeException('File write failed');
                $offset += $written;
            }
            if (!fflush($handle)) throw new \RuntimeException('File flush failed');
            if (!fsync($handle)) throw new \RuntimeException('File sync failed');
            fclose($handle);
            $handle = null;
            if (file_exists($path) || !rename($temp, $path)) throw new \RuntimeException('Immutable publish failed');
        } finally {
            if (is_resource($handle)) fclose($handle);
            if (is_file($temp)) unlink($temp);
        }
    }

    public static function normalize(string $bytes): string
    {
        if (strlen($bytes) > self::MAX_BYTES) throw new ApiError(400, 'Image exceeds byte limit');
        $info = @getimagesizefromstring($bytes);
        // Animation is rejected before decoding; bound decoded pixels and dimensions.
        if (!$info || ($info[2] ?? null) !== IMAGETYPE_WEBP || $info[0] < 1 || $info[1] < 1
            || max($info[0], $info[1]) > 1600 || self::animated($bytes)) throw new ApiError(400, 'Некорректное изображение WebP.');
        // Bound simultaneous GD buffers, encoded strings and rotation/resampling scratch space.
        $budget = $info[0] * $info[1] * 24 + 16 * 1024 * 1024;
        $limit = ini_get('memory_limit');
        $available = $limit === '-1' ? PHP_INT_MAX : self::memoryBytes($limit) - memory_get_usage(true);
        if ($budget > 80 * 1024 * 1024 || $budget > $available) throw new ApiError(400, 'Image exceeds memory budget');
        $image = @imagecreatefromstring($bytes);
        if (!$image) throw new ApiError(400, 'Некорректное изображение WebP.');
        try {
            $orientation = self::orientation($bytes);
            if (in_array($orientation, [2, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
            if ($orientation === 4) imageflip($image, IMG_FLIP_VERTICAL);
            $angle = match ($orientation) { 3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
            if ($angle !== 0) {
                $rotated = imagerotate($image, $angle, imagecolorallocatealpha($image, 0, 0, 0, 127));
                if (!$rotated) throw new ApiError(400, 'Некорректное изображение WebP.');
                imagedestroy($image);
                $image = $rotated;
            }
            return self::webp($image, 80);
        } finally { imagedestroy($image); }
    }

    private static function orientation(string $bytes): int
    {
        // WebP EXIF: read only bounded TIFF IFD0 orientation, never filesystem EXIF APIs.
        for ($offset = 12; $offset + 8 <= strlen($bytes);) {
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            if (substr($bytes, $offset, 4) === 'EXIF') {
                $tiff = substr($bytes, $offset + 8, $size);
                if (str_starts_with($tiff, "Exif\0\0")) $tiff = substr($tiff, 6);
                if (strlen($tiff) < 8) return 1;
                $endian = substr($tiff, 0, 2);
                if (!in_array($endian, ['II', 'MM'], true)) return 1;
                $short = $endian === 'II' ? 'v' : 'n'; $long = $endian === 'II' ? 'V' : 'N';
                if (unpack($short, substr($tiff, 2, 2))[1] !== 42) return 1;
                $ifd = unpack($long, substr($tiff, 4, 4))[1];
                if ($ifd < 8 || $ifd + 2 > strlen($tiff)) return 1;
                $count = unpack($short, substr($tiff, $ifd, 2))[1];
                if ($count > 1024 || $ifd + 2 + 12 * $count > strlen($tiff)) return 1;
                for ($i = 0; $i < $count; $i++) {
                    $entry = substr($tiff, $ifd + 2 + 12 * $i, 12);
                    if (unpack($short, substr($entry, 0, 2))[1] === 0x112
                        && unpack($short, substr($entry, 2, 2))[1] === 3 && unpack($long, substr($entry, 4, 4))[1] === 1) {
                        $value = unpack($short, substr($entry, 8, 2))[1];
                        return $value >= 1 && $value <= 8 ? $value : 1;
                    }
                }
                return 1;
            }
            $offset += 8 + $size + ($size % 2);
        }
        return 1;
    }

    private static function animated(string $bytes): bool
    {
        if (strlen($bytes) < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') return true;
        $length = unpack('V', substr($bytes, 4, 4))[1] + 8;
        if ($length !== strlen($bytes)) return true;
        for ($offset = 12; $offset + 8 <= $length;) {
            $tag = substr($bytes, $offset, 4);
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            if ($size > $length - $offset - 8) return true;
            if ($tag === 'ANIM' || $tag === 'ANMF' || ($tag === 'VP8X' && $size > 0 && (ord($bytes[$offset + 8]) & 2))) return true;
            $offset += 8 + $size + ($size % 2);
        }
        return $offset !== $length;
    }

    private static function webp(\GdImage $image, int $quality): string
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        try {
            if (!imagewebp($image, null, $quality)) throw new \RuntimeException('WebP encoding failed');
            $bytes = ob_get_contents();
            if (!$bytes) throw new \RuntimeException('WebP encoding failed');
            return $bytes;
        } finally { ob_end_clean(); }
    }

    private static function memoryBytes(string $limit): int
    {
        return (int)$limit * match (strtolower(substr($limit, -1))) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 };
    }

    /** Caller holds the plant lock. SQL callers supply stable keys for crash recovery. */
    public function versions(string $uid, string $plantId, string $key, int $size, ?array $keys = null): array
    {
        if (!self::owns($uid, $plantId, $key, 'uploads')) throw new ApiError(409, 'Некорректный ключ загрузки.');
        $path = $this->path($key);
        if (!is_file($path) || filesize($path) !== $size || $size < 1 || $size > self::MAX_BYTES) throw new ApiError(400, 'Файл загрузки не найден или повреждён.');
        $bytes = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) !== $size) throw new ApiError(400, 'Некорректный размер фотографии.');
        $normalized = self::normalize($bytes);
        $image = imagecreatefromstring($normalized);
        try {
            $ratio = min(1, 300 / max(imagesx($image), imagesy($image)));
            $thumb = imagecreatetruecolor(max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)));
            try {
                imagealphablending($thumb, false);
                imagesavealpha($thumb, true);
                imagecopyresampled($thumb, $image, 0, 0, 0, 0, imagesx($thumb), imagesy($thumb), imagesx($image), imagesy($image));
                $thumbnail = self::webp($thumb, 75);
            } finally { imagedestroy($thumb); }
        } finally { imagedestroy($image); }
        $prefix = self::prefix($uid, $plantId).'photos/';
        $keys ??= ['photoKey' => $prefix.self::uuid().'.webp', 'photoThumbKey' => $prefix.self::uuid().'.webp'];
        foreach (['photoKey', 'photoThumbKey'] as $variant) {
            if (!self::owns($uid, $plantId, $keys[$variant] ?? null)) throw new \RuntimeException('Unsafe prepared key');
        }
        if ($keys['photoKey'] === $keys['photoThumbKey']) throw new \RuntimeException('Duplicate prepared key');
        // Orphans after failures are safe and removed only by permanent deletion.
        $this->accept($keys['photoKey'], $normalized, strlen($normalized));
        $this->accept($keys['photoThumbKey'], $thumbnail, strlen($thumbnail));
        return $keys;
    }

    /** Integrity manifest contains no paths outside the immutable storage namespace. */
    public function metadata(string $uid, string $plantId, array $keys): array
    {
        $result = [];
        foreach (['photoKey' => 1600, 'photoThumbKey' => 300] as $variant => $bound) {
            $key = $keys[$variant] ?? null;
            if (!self::owns($uid, $plantId, $key)) throw new \RuntimeException('Unsafe prepared key');
            $path = $this->path($key);
            clearstatcache(true, $path);
            if (!is_file($path)) throw new \RuntimeException('Prepared image missing');
            $bytes = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (!$info || strlen($bytes) > self::MAX_BYTES || $info[2] !== IMAGETYPE_WEBP
                || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > $bound || self::animated($bytes)) throw new \RuntimeException('Prepared image invalid');
            $result[$variant] = ['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'width' => $info[0], 'height' => $info[1]];
        }
        return $result;
    }

    /** Caller holds the plant lock and SQL deletion fence. Never recurse or follow links. */
    public function cleanupFile(string $key, bool $apply): array
    {
        clearstatcache();
        if (!is_dir($this->root) || !is_readable($this->root) || realpath($this->root)!==$this->root) throw new \RuntimeException('file_unavailable');
        // A registered partial must name one exact immutable-write output.
        $base=preg_replace('/\.[a-f0-9]{24}\.part$/D','',$key);
        if (!self::validKey($base)) throw new \RuntimeException('unsafe_file');
        try { $path=$this->path($base).substr($key,strlen($base)); }
        catch (\Throwable) { throw new \RuntimeException('unsafe_file'); }
        clearstatcache();
        if (is_link($path)) throw new \RuntimeException('unsafe_file');
        $stat=@lstat($path);
        if ($stat===false) {
            // Missing is success only if all existing ancestors are traversable.
            $ancestor=dirname($path);
            while (!file_exists($ancestor)) $ancestor=dirname($ancestor);
            if (!is_dir($ancestor) || !is_readable($ancestor) || (PHP_OS_FAMILY!=='Windows'&&!is_executable($ancestor)) || realpath($ancestor)!==$ancestor) throw new \RuntimeException('file_unavailable');
            return ['missing'=>true,'bytes'=>0];
        }
        if (($stat['mode']&0170000)!==0100000 || realpath($path)!==$path || $stat['nlink']!==1) throw new \RuntimeException('unsafe_file');
        // Revalidate the full directory chain and named object immediately before unlink.
        try { $this->path($base); } catch (\Throwable) { throw new \RuntimeException('unsafe_file'); }
        clearstatcache(true,$path); $again=@lstat($path);
        if (!$again || $again['dev']!==$stat['dev'] || $again['ino']!==$stat['ino'] || $again['mode']!==$stat['mode'] || realpath($path)!==$path) throw new \RuntimeException('unsafe_file');
        if ($apply && !@unlink($path)) throw new \RuntimeException('file_unavailable');
        return ['missing'=>false,'bytes'=>(int)$stat['size']];
    }

    public function deletePlant(string $uid, string $plantId): void
    {
        $probe = $this->path(self::prefix($uid, $plantId).'photos/'.str_repeat('0', 36).'.webp');
        $root = dirname(dirname($probe));
        if (!is_dir($root)) return;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isLink()) throw new \RuntimeException('Unsafe deletion path');
            if ($entry->isDir()) { if (!rmdir($entry->getPathname())) throw new \RuntimeException('Directory deletion failed'); }
            elseif (!unlink($entry->getPathname())) throw new \RuntimeException('File deletion failed');
        }
        if (!rmdir($root)) throw new \RuntimeException('Directory deletion failed');
    }
}
