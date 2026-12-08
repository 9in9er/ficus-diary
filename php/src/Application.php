<?php
declare(strict_types=1);
namespace Ficus;

final class Application
{
    public function __construct(private PhotoService $photos, private LocalFiles $files, private SignedLinks $links,
        private mixed $authenticate, private array $config)
    {
    }

    public static function privatePath(string $path, string $documentRoot): string
    {
        $real = realpath($path);
        $public = realpath($documentRoot);
        if ($real === false || $public === false || $real === $public
            || str_starts_with(str_replace('\\', '/', $real).'/', rtrim(str_replace('\\', '/', $public), '/').'/')) {
            throw new \RuntimeException('Private paths must be outside document root');
        }
        return $real;
    }

    /** Returns status, headers, body or a private file path. No request values are logged. */
    public function handle(array $server, array $query, string $bytes): array
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer', 'Content-Type' => 'application/json; charset=utf-8'];
        try {
            $path = parse_url($server['REQUEST_URI'] ?? '', PHP_URL_PATH);
            $method = $server['REQUEST_METHOD'] ?? '';
            if ($path === '/api/runtime') return $this->diagnostic($server, $headers);
            if ($path === '/api/files') {
                if (!in_array($method, ['GET', 'PUT'], true)) return [405, $headers + ['Allow' => 'GET, PUT'], ['error' => 'Метод не поддерживается.']];
                $claims = $this->links->verify($query['token'] ?? null, $method === 'GET' ? 'read' : 'upload');
                if ($method === 'GET') {
                    $file = $this->files->path($claims['key']);
                    if (!is_file($file)) throw new ApiError(404, 'Фотография не найдена.');
                    $headers['Content-Type'] = 'image/webp';
                    $headers['Cache-Control'] = 'private, max-age='.min(300, max(0, $claims['exp'] - time()));
                    $headers['Content-Length'] = (string) filesize($file);
                    $headers['Content-Disposition'] = 'inline; filename="photo.webp"';
                    return [200, $headers, null, $file];
                }
                if (($server['CONTENT_TYPE'] ?? '') !== 'image/webp') throw new ApiError(400, 'Ожидается изображение WebP.');
                if (isset($server['CONTENT_LENGTH']) && (int) $server['CONTENT_LENGTH'] !== ($claims['size'] ?? 0)) throw new ApiError(400, 'Некорректный размер фотографии.');
                $this->photos->put($claims, $bytes);
                return [200, $headers, ['uploaded' => true]];
            }
            if ($path !== '/api/photos') throw new ApiError(404, 'Не найдено.');
            if ($method !== 'POST') return [405, $headers + ['Allow' => 'POST'], ['error' => 'Метод не поддерживается.']];
            $authorization = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if (!is_string($authorization) || !preg_match('/\ABearer (\S+)\z/D', $authorization, $match)) throw new ApiError(401, 'Войдите в аккаунт.');
            try { $uid = ($this->authenticate)($match[1]); }
            catch (\Throwable) { throw new ApiError(401, 'Сессия истекла. Войдите в аккаунт ещё раз.'); }
            if (!is_string($uid) || $uid === '') throw new ApiError(401, 'Войдите в аккаунт.');
            if (strlen($bytes) > 32768) throw new ApiError(413, 'Слишком большой запрос.');
            try { $object = json_decode($bytes, false, 32, JSON_THROW_ON_ERROR); }
            catch (\Throwable) { throw new ApiError(400, 'Некорректный JSON.'); }
            if (!$object instanceof \stdClass) throw new ApiError(400, 'Некорректный запрос.');
            if (isset($object->fields) && $object->fields instanceof \stdClass
                && property_exists($object->fields, 'links') && !is_array($object->fields->links)) throw new ApiError(400, 'Некорректные данные вишлиста.');
            $body = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            return [200, $headers, $this->photos->run($uid, $body)];
        } catch (ApiError $error) { return [$error->status, $headers, ['error' => $error->getMessage()]]; }
        catch (\Throwable) { return [503, $headers, ['error' => 'Сервис фотографий временно недоступен. Попробуйте ещё раз.']]; }
    }

    private function diagnostic(array $server, array $headers): array
    {
        $token = $this->config['diagnostic_token'] ?? '';
        $until = $this->config['diagnostic_until'] ?? 0;
        if (!is_string($token) || strlen($token) < 32 || !is_int($until) || $until <= time() || $until > time() + 3600
            || ($server['REQUEST_METHOD'] ?? '') !== 'POST'
            || !hash_equals('Bearer '.$token, $server['HTTP_AUTHORIZATION'] ?? '')) throw new ApiError(404, 'Не найдено.');
        // No phpinfo, paths, env, account IDs, credential data or network response dumps.
        return [200, $headers, ['php84' => PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80500,
            'extensions' => array_combine(['curl', 'openssl', 'gd', 'fileinfo', 'mbstring', 'sodium', 'iconv'], array_map(extension_loaded(...), ['curl', 'openssl', 'gd', 'fileinfo', 'mbstring', 'sodium', 'iconv'])),
            'webp' => function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false),
            'privateStorageWritable' => is_writable($this->files->root), 'composerLoaded' => class_exists(\Kreait\Firebase\Factory::class),
            'errorsHidden' => !filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN),
            'automaticErrorLogDisabled' => !filter_var(ini_get('log_errors'), FILTER_VALIDATE_BOOLEAN)]];
    }
}
