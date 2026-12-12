<?php
declare(strict_types=1);
namespace Ficus\Next;

final readonly class Config
{
    public function __construct(
        public string $host, public int $port, public string $database,
        public string $username, public string $password,
        public string $origin = 'https://localhost',
        public int $idleSeconds = 604800, public int $absoluteSeconds = 2592000,
        public int $plantLimit = 1000, public int $uploadHourly = 60,
        public int $uploadDaily = 200, public int $parallelUploads = 2,
    ) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $database) || $port < 1 || $port > 65535
            || $idleSeconds < 1 || $absoluteSeconds < $idleSeconds
            || min($plantLimit, $uploadHourly, $uploadDaily, $parallelUploads) < 1
            || !preg_match('~^https://[a-zA-Z0-9.:-]+$~D', $origin)) {
            throw new \InvalidArgumentException('Invalid SQL API configuration');
        }
    }

    public static function environment(): self
    {
        $required = static function (string $key): string {
            $v = getenv($key);
            if ($v === false || $v === '') throw new \RuntimeException('SQL API configuration is incomplete');
            return $v;
        };
        $number = static function (string $key, int $default): int {
            $v = getenv($key);
            if ($v === false) return $default;
            if (!ctype_digit($v)) throw new \InvalidArgumentException('Invalid numeric configuration');
            return (int)$v;
        };
        return new self($required('FICUS_DB_HOST'), $number('FICUS_DB_PORT', 3306),
            $required('FICUS_DB_NAME'), $required('FICUS_DB_USER'), $required('FICUS_DB_PASSWORD'),
            $required('FICUS_API_ORIGIN'), $number('FICUS_SESSION_IDLE', 604800),
            $number('FICUS_SESSION_ABSOLUTE', 2592000), $number('FICUS_PLANT_LIMIT', 1000),
            $number('FICUS_UPLOAD_HOURLY', 60), $number('FICUS_UPLOAD_DAILY', 200),
            $number('FICUS_UPLOAD_PARALLEL', 2));
    }
}
