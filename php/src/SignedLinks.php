<?php
declare(strict_types=1);
namespace Ficus;

final class SignedLinks
{
    public function __construct(private string $key, private string $origin, private mixed $clock = null)
    {
        if (strlen($key) < 32 || !preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]+)?\z~D', $origin)) throw new \RuntimeException('Invalid signing configuration');
        $this->clock ??= time(...);
    }

    private static function b64(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }

    public function issue(string $purpose, array $claims, int $seconds): string
    {
        $payload = self::b64(json_encode(['purpose' => $purpose, 'exp' => ($this->clock)() + $seconds] + $claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = self::b64(hash_hmac('sha256', $payload, $this->key, true));
        // Keep capabilities on the requesting origin, including the www alias.
        // The signature binds the operation and object; no Host header is trusted.
        return '/api/files?token='.$payload.'.'.$signature;
    }

    public function verify(mixed $token, string $purpose): array
    {
        if (!is_string($token) || strlen($token) > 4096 || !preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})\z/D', $token, $m)
            || !hash_equals(self::b64(hash_hmac('sha256', $m[1], $this->key, true)), $m[2])) throw new ApiError(403, 'Ссылка недействительна.');
        try { $claims = json_decode(base64_decode(strtr($m[1], '-_', '+/'), true), true, 16, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new ApiError(403, 'Ссылка недействительна.'); }
        $now = ($this->clock)();
        if (!is_array($claims) || ($claims['purpose'] ?? null) !== $purpose || !is_int($claims['exp'] ?? null)
            || $claims['exp'] <= $now || $claims['exp'] > $now + ($purpose === 'read' ? LocalFiles::READ_SECONDS : LocalFiles::UPLOAD_SECONDS)
            || !is_string($claims['uid'] ?? null) || !Rules::id($claims['plantId'] ?? null)
            || !LocalFiles::owns($claims['uid'], $claims['plantId'], $claims['key'] ?? null, $purpose === 'read' ? 'photos' : 'uploads')) {
            throw new ApiError(403, 'Ссылка недействительна или истекла.');
        }
        return $claims;
    }
}
