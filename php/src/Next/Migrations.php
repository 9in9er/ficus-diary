<?php
declare(strict_types=1);
namespace Ficus\Next;

final class Migrations
{
    public const MIN_VERSION = 7;
    public const MAX_VERSION = 16;
    public function __construct(private \PDO $pdo, private string $directory) {}

    public function apply(): void
    {
        $stage = 'server_version';
        $migration = $operation = null;
        $locked = false;
        $failure = null;
        try {
            $version = (string)$this->pdo->query('SELECT VERSION()')->fetchColumn();
            if (str_contains($version, 'MariaDB') || version_compare($version, '8.0.16', '<') || !str_starts_with($version, '8.0.')) {
                throw new MigrationFailure($stage, null, null, 'unsupported_server');
            }
            $stage = 'acquire_lock';
            $lockName = 'ficus_schema_'.substr(hash('sha256', (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 48);
            $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 0)'); $lock->execute([$lockName]);
            if ((int)$lock->fetchColumn() !== 1) throw new MigrationFailure($stage, null, null, 'lock_unavailable');
            $locked = true;
            $stage = 'metadata_table';
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version INT UNSIGNED PRIMARY KEY, checksum CHAR(64) CHARACTER SET ascii NOT NULL, state ENUM(\'applying\',\'applied\') NOT NULL, applied_at DATETIME(6) NULL) ENGINE=InnoDB');
            $stage = 'load_files';
            $known = [];
            $files = glob($this->directory.'/*.sql') ?: []; sort($files, SORT_STRING);
            foreach ($files as $file) {
                if (!preg_match('/^(\d+)_.*\.sql$/D', basename($file), $m)) throw new MigrationFailure($stage, null, null, 'invalid_migration_file');
                $n = (int)$m[1];
                $migration = $n;
                if (isset($known[$n])) throw new MigrationFailure($stage, $n, null, 'duplicate_migration');
                $sql = @file_get_contents($file);
                if ($sql === false) throw new MigrationFailure($stage, $n, null, 'unreadable_migration_file');
                $known[$n] = ['sql' => $sql, 'hash' => hash('sha256', $sql)];
            }
            $stage = 'validate_history';
            $migration = null;
            $rows = $this->pdo->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll();
            $applied = [];
            foreach ($rows as $row) {
                $n = (int)$row['version'];
                $migration = $n;
                if (!isset($known[$n]) || !hash_equals($known[$n]['hash'], $row['checksum'])) throw new MigrationFailure($stage, $n, null, 'checksum_or_version_mismatch');
                if ($row['state'] !== 'applied') throw new MigrationFailure($stage, $n, null, 'incomplete_migration');
                $applied[$n] = true;
            }
            $expected = 1;
            foreach ($known as $n => $entry) {
                $migration = $n;
                $stage = 'validate_sequence';
                $operation = null;
                if ($n !== $expected++) throw new MigrationFailure($stage, $n, null, 'noncontiguous_migrations');
                if (isset($applied[$n])) continue;
                $stage = 'mark_applying';
                $q = $this->pdo->prepare("INSERT INTO schema_migrations(version,checksum,state) VALUES (?,?,'applying')");
                $q->execute([$n, $entry['hash']]);
                // Deliberately no transaction: MySQL DDL commits implicitly.
                // Current migration format permits plain DDL only, no procedures or ; in literals.
                $stage = 'execute_sql';
                $operation = 0;
                foreach (explode(';', $entry['sql']) as $sql) {
                    if (trim($sql) === '') continue;
                    ++$operation;
                    $this->pdo->exec($sql);
                }
                $stage = 'mark_applied';
                $operation = null;
                $q = $this->pdo->prepare("UPDATE schema_migrations SET state='applied',applied_at=UTC_TIMESTAMP(6) WHERE version=?"); $q->execute([$n]);
            }
        } catch (\Throwable $error) {
            $failure = MigrationFailure::fromThrowable($error, $stage, $migration, $operation);
            throw $failure;
        } finally {
            if ($locked) {
                try {
                    $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)'); $release->execute([$lockName]);
                    if ((int)$release->fetchColumn() !== 1) throw new MigrationFailure('release_lock', null, null, 'lock_release_failed');
                } catch (\Throwable $error) {
                    // Report the original failing statement even if the connection is lost during cleanup.
                    if ($failure === null) throw MigrationFailure::fromThrowable($error, 'release_lock');
                }
            }
        }
    }

    public function assertCompatible(): void
    {
        $migration = null;
        try {
            $rows = $this->pdo->query('SELECT version,state,checksum FROM schema_migrations ORDER BY version')->fetchAll();
            $versions = array_map(static fn(array $r): int => (int)$r['version'], $rows);
            foreach ($rows as $row) {
                $migration = (int)$row['version'];
                if ($row['state'] !== 'applied') throw new MigrationFailure('verify_schema', $migration, null, 'incomplete_migration');
                $files = glob($this->directory.'/'.sprintf('%03d', $migration).'_*.sql') ?: [];
                $hash = count($files) === 1 ? @hash_file('sha256', $files[0]) : false;
                if ($hash === false || !hash_equals($hash, $row['checksum'])) throw new MigrationFailure('verify_schema', $migration, null, 'checksum_or_version_mismatch');
            }
            if ($versions !== range(1, self::MAX_VERSION)) throw new MigrationFailure('verify_schema', null, null, 'unsupported_schema_version');
        } catch (\Throwable $error) {
            throw MigrationFailure::fromThrowable($error, 'verify_schema', $migration);
        }
    }
}
