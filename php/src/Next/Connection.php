<?php
declare(strict_types=1);
namespace Ficus\Next;

final class Connection
{
    public static function open(Config $config): \PDO
    {
        // Host is a separate field, never an arbitrary caller-supplied DSN.
        if (!preg_match('/^[a-zA-Z0-9.:-]+$/D', $config->host)) throw new \InvalidArgumentException('Invalid database host');
        $pdo = new \PDO("mysql:host={$config->host};port={$config->port};dbname={$config->database};charset=utf8mb4",
            $config->username, $config->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_PERSISTENT => false,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        return $pdo;
    }

    public static function transaction(\PDO $pdo, callable $work): mixed
    {
        if ($pdo->inTransaction()) throw new \LogicException('Nested transactions are not supported');
        $pdo->beginTransaction();
        try { $result = $work(); $pdo->commit(); return $result; }
        catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
}
