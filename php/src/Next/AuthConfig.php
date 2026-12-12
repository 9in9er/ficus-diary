<?php
declare(strict_types=1);
namespace Ficus\Next;

final readonly class AuthConfig
{
    public function __construct(
        public string $key,
        public int $freshSeconds = 300,
        public int $anonymousSeconds = 900,
        public int $resetSeconds = 1800,
        public int $verifySeconds = 86400,
        public int $activationSeconds = 3600,
        public int $mailAttempts = 5,
        public int $publicMinMs = 600,
    ) {
        if (strlen($key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES || min($freshSeconds,$anonymousSeconds,$resetSeconds,$verifySeconds,$activationSeconds,$mailAttempts)<1 || $publicMinMs<100 || $publicMinMs>5000) {
            throw new \InvalidArgumentException('Invalid authentication configuration');
        }
    }
    public static function environment(): self
    {
        $key=base64_decode(getenv('FICUS_AUTH_KEY_BASE64')?:'',true);
        $number=static function(string $name,int $default): int {
            $v=getenv($name); if($v===false)return $default;
            if(!ctype_digit($v))throw new \InvalidArgumentException('Invalid authentication duration');
            return (int)$v;
        };
        return new self($key===false?'':$key,$number('FICUS_REAUTH_SECONDS',300),$number('FICUS_ANONYMOUS_SECONDS',900),
            $number('FICUS_RESET_SECONDS',1800),$number('FICUS_VERIFY_SECONDS',86400),$number('FICUS_ACTIVATION_SECONDS',3600),$number('FICUS_MAIL_ATTEMPTS',5),$number('FICUS_AUTH_PUBLIC_MIN_MS',600));
    }
    public function csrf(string $session): string { return hash_hmac('sha256','csrf:'.$session,$this->key); }
    public function bucket(string $value): string { return hash_hmac('sha256','rate:'.$value,$this->key,true); }
}
