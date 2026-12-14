<?php
declare(strict_types=1);
namespace Ficus\Next;

final class Migrations
{
    public const MIN_VERSION = 7;
    public const MAX_VERSION = 10;
    public function __construct(private \PDO $pdo, private string $directory) {}

    public function apply(): void
    {
        $version = (string)$this->pdo->query('SELECT VERSION()')->fetchColumn();
        if (str_contains($version, 'MariaDB') || version_compare($version, '8.0.16', '<') || !str_starts_with($version, '8.0.')) {
            throw new \RuntimeException('This migration set requires validated MySQL 8.0.16+');
        }
        $lockName = 'ficus_schema_'.substr(hash('sha256', (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 48);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 0)'); $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new \RuntimeException('Schema migration is already running');
        try {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version INT UNSIGNED PRIMARY KEY, checksum CHAR(64) CHARACTER SET ascii NOT NULL, state ENUM(\'applying\',\'applied\') NOT NULL, applied_at DATETIME(6) NULL) ENGINE=InnoDB');
            $known = [];
            $files = glob($this->directory.'/*.sql') ?: []; sort($files, SORT_STRING);
            foreach ($files as $file) {
                if (!preg_match('/^(\d+)_.*\.sql$/D', basename($file), $m)) throw new \RuntimeException('Invalid migration filename');
                $n = (int)$m[1];
                if (isset($known[$n])) throw new \RuntimeException('Duplicate migration version');
                $known[$n] = ['sql' => file_get_contents($file), 'hash' => hash_file('sha256', $file)];
            }
            $rows = $this->pdo->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll();
            $applied = [];
            foreach ($rows as $row) {
                $n = (int)$row['version'];
                if (!isset($known[$n]) || !hash_equals($known[$n]['hash'], $row['checksum'])) throw new \RuntimeException('Schema migration checksum mismatch or unknown version');
                if ($row['state'] !== 'applied') throw new \RuntimeException('Incomplete DDL migration: inspect and restore isolated database before retry');
                $applied[$n] = true;
            }
            $expected = 1;
            foreach ($known as $n => $entry) {
                if ($n !== $expected++) throw new \RuntimeException('Migration versions must be contiguous');
                if (isset($applied[$n])) continue;
                $q = $this->pdo->prepare("INSERT INTO schema_migrations(version,checksum,state) VALUES (?,?,'applying')");
                $q->execute([$n, $entry['hash']]);
                // Deliberately no transaction: MySQL DDL commits implicitly.
                // Current migration format permits plain DDL only, no procedures or ; in literals.
                foreach (explode(';', $entry['sql']) as $sql) if (trim($sql) !== '') $this->pdo->exec($sql);
                $q = $this->pdo->prepare("UPDATE schema_migrations SET state='applied',applied_at=UTC_TIMESTAMP(6) WHERE version=?"); $q->execute([$n]);
            }
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)'); $release->execute([$lockName]);
        }
    }

    public function assertCompatible(): void
    {
        $rows = $this->pdo->query('SELECT version,state,checksum FROM schema_migrations ORDER BY version')->fetchAll();
        $versions = array_map(static fn(array $r): int => (int)$r['version'], $rows);
        if ($versions !== range(1, self::MAX_VERSION)) throw new \RuntimeException('Unsupported schema version');
        foreach ($rows as $row) {
            $files = glob($this->directory.'/'.sprintf('%03d', $row['version']).'_*.sql') ?: [];
            if ($row['state'] !== 'applied' || count($files) !== 1 || !hash_equals(hash_file('sha256', $files[0]), $row['checksum'])) throw new \RuntimeException('Schema verification failed');
        }
    }
}
