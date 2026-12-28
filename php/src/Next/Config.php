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
        public ?string $unixSocket = null,
    ) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $database) || $port < 1 || $port > 65535
            || $idleSeconds < 1 || $absoluteSeconds < $idleSeconds
            || min($plantLimit, $uploadHourly, $uploadDaily, $parallelUploads) < 1
            || !preg_match('~^https://[a-zA-Z0-9.:-]+$~D', $origin)) {
            throw new \InvalidArgumentException('Invalid SQL API configuration');
        }
        if ($unixSocket !== null && ($host !== '' || $port !== 3306
            || !preg_match('~^/(?:[a-zA-Z0-9._-]+/)*[a-zA-Z0-9._-]+$~D', $unixSocket)
            || preg_match('~(?:^|/)\.\.?(?:/|$)~', $unixSocket))) {
            throw new \InvalidArgumentException('Invalid or ambiguous database socket configuration');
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
        $socket = getenv('FICUS_DB_SOCKET');
        if ($socket !== false && (getenv('FICUS_DB_HOST') !== false || getenv('FICUS_DB_PORT') !== false)) {
            throw new \InvalidArgumentException('Select only one database transport');
        }
        return new self($socket === false ? $required('FICUS_DB_HOST') : '', $number('FICUS_DB_PORT', 3306),
            $required('FICUS_DB_NAME'), $required('FICUS_DB_USER'), $required('FICUS_DB_PASSWORD'),
            $required('FICUS_API_ORIGIN'), $number('FICUS_SESSION_IDLE', 604800),
            $number('FICUS_SESSION_ABSOLUTE', 2592000), $number('FICUS_PLANT_LIMIT', 1000),
            $number('FICUS_UPLOAD_HOURLY', 60), $number('FICUS_UPLOAD_DAILY', 200),
            $number('FICUS_UPLOAD_PARALLEL', 2),
            $socket === false ? null : $socket);
    }

    public function dsn(): string
    {
        if ($this->unixSocket !== null) {
            return "mysql:unix_socket={$this->unixSocket};dbname={$this->database};charset=utf8mb4";
        }
        if (!preg_match('/^[a-zA-Z0-9.:-]+$/D', $this->host)) {
            throw new \InvalidArgumentException('Invalid database host');
        }
        // PDO treats localhost as a socket alias. Make the TCP selection explicit.
        $host = strcasecmp($this->host, 'localhost') === 0 ? '127.0.0.1' : $this->host;
        return "mysql:host={$host};port={$this->port};dbname={$this->database};charset=utf8mb4";
    }
}
