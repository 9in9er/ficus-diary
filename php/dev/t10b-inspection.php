<?php
declare(strict_types=1);

// Private CLI-only inspection of the isolated 10B test schema.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

final class T10bInspection
{
    // Child tables precede their referenced parents. The manifest contains only the observed schema 13 tables.
    public const TABLES = [
        'photo_backup_items', 'photo_backups', 'photo_uploads', 'photo_file_jobs',
        'care_retired_events', 'care_events', 'notes', 'plants', 'file_cleanup_intents',
        'mail_outbox', 'auth_tokens', 'invitations', 'domain_operations', 'sessions',
        'user_quotas', 'user_settings', 'users', 'rate_buckets', 'auth_policy', 'schema_migrations',
    ];

    public static function prefix(string $database): string
    {
        if (!preg_match('/^([a-zA-Z0-9]+)_t10b$/D', $database, $matches)) {
            throw new RuntimeException('Unexpected test database name');
        }
        return $matches[1];
    }

    public static function verifyGrants(array $grants, string $database, string $role, bool $partialRevokes): void
    {
        $user = self::prefix($database).'_t10'.$role;
        $expected = match ($role) {
            'mig' => ['SELECT','INSERT','UPDATE','DELETE','CREATE','DROP','ALTER','INDEX','REFERENCES','TRIGGER'],
            'app' => ['SELECT','INSERT','UPDATE','DELETE'],
            'ro' => ['SELECT'],
            default => throw new RuntimeException('Unexpected test role'),
        };
        $optional = $role === 'mig' ? ['CREATE TEMPORARY TABLES'] : [];
        $scope = $partialRevokes ? $database : str_replace('_', '\_', $database);
        $actual = [];
        foreach ($grants as $grant) {
            if (!preg_match('/^GRANT (.+) ON (.+) TO `([^\x60]+)`@`([^\x60]+)`$/D', $grant, $matches) || $matches[3] !== $user) {
                throw new RuntimeException('Unexpected grant or role');
            }
            if ($matches[1] === 'USAGE' && $matches[2] === '*.*') continue;
            if ($matches[2] !== "`$scope`.*") throw new RuntimeException('Grant outside literal test schema');
            foreach (explode(', ', $matches[1]) as $privilege) $actual[] = $privilege;
        }
        if (count($actual) !== count(array_unique($actual)) || array_diff($expected, $actual) !== []
            || array_diff($actual, array_merge($expected, $optional)) !== []) {
            throw new RuntimeException('Privilege mismatch');
        }
    }

    public static function assertRole(PDO $pdo, string $database, string $role): void
    {
        $user = self::prefix($database).'_t10'.$role;
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $database
            || explode('@', (string)$pdo->query('SELECT CURRENT_USER()')->fetchColumn(), 2)[0] !== $user) {
            throw new RuntimeException('Unexpected database or user');
        }
        self::verifyGrants($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN), $database, $role,
            (bool)$pdo->query('SELECT @@global.partial_revokes')->fetchColumn());
        if (array_diff($pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), [$database, 'information_schema', 'performance_schema']) !== []) {
            throw new RuntimeException('Unexpected visible schema');
        }
    }

    public static function inspect(PDO $pdo, string $database, string $migrations): array
    {
        self::assertRole($pdo, $database, 'mig');
        $tables = $pdo->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($tables, 'TABLE_NAME');
        $known = array_values(array_intersect(self::TABLES, $names));
        $report = [
            'safe_to_reset'=>false,
            'table_count'=>count($names),
            'known_tables'=>$known,
            'unexpected_table_count'=>count(array_diff($names, self::TABLES)),
            'missing_tables'=>array_values(array_diff(self::TABLES, $names)),
        ];
        if (count($known) !== count(self::TABLES) || count($names) !== count(self::TABLES)) return $report;
        foreach ($tables as $table) {
            if ($table['TABLE_TYPE'] !== 'BASE TABLE' || $table['ENGINE'] !== 'InnoDB') return $report;
        }
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        }
        $report['row_counts'] = $counts;
        $expectedCounts = array_fill_keys(self::TABLES, 0);
        $expectedCounts['auth_policy'] = 1;
        $expectedCounts['schema_migrations'] = 13;
        $policy = (int)$pdo->query('SELECT COUNT(*) FROM auth_policy WHERE id=1 AND registration_open=0 AND beta_limit=15')->fetchColumn() === 1;
        $report['auth_policy_default'] = $policy;
        $history = $pdo->query('SELECT version,state,checksum,applied_at FROM schema_migrations ORDER BY version LIMIT 14')->fetchAll(PDO::FETCH_ASSOC);
        $historyOk = count($history) === 13;
        $report['history'] = [];
        foreach ($history as $index => $row) {
            $version = (int)$row['version'];
            $files = glob($migrations.'/'.sprintf('%03d', $version).'_*.sql') ?: [];
            $hash = count($files) === 1 ? @hash_file('sha256', $files[0]) : false;
            $checksumOk = $hash !== false && hash_equals($hash, (string)$row['checksum']);
            $timestamp = $row['applied_at'] !== null;
            $report['history'][] = ['version'=>$version, 'state'=>$row['state'], 'applied_at_present'=>$timestamp, 'checksum_ok'=>$checksumOk];
            $historyOk = $historyOk && $version === $index + 1 && $checksumOk
                && ($version === 13 ? $row['state'] === 'applying' && !$timestamp : $row['state'] === 'applied' && $timestamp);
        }
        $report['history_matches_interruption'] = $historyOk;
        $triggers = self::triggers($pdo);
        $report['trigger_count'] = count($triggers);
        $report['known_triggers'] = array_values(array_intersect(array_column($triggers, 'TRIGGER_NAME'), array_keys(self::expectedTriggers())));
        $report['foreign_key_checks'] = (int)$pdo->query('SELECT @@session.foreign_key_checks')->fetchColumn();
        $report['binary_logging'] = (int)$pdo->query('SELECT @@global.log_bin')->fetchColumn();
        $report['safe_to_reset'] = $counts === $expectedCounts && $policy && $historyOk && $triggers === []
            && $report['foreign_key_checks'] === 1 && $report['binary_logging'] === 0;
        return $report;
    }

    public static function resetTargets(PDO $pdo, string $database, string $migrations): array
    {
        if (!self::inspect($pdo, $database, $migrations)['safe_to_reset']) {
            throw new RuntimeException('Unexpected partial schema state');
        }
        return array_map(static fn(string $table): string => "`$database`.`$table`", self::TABLES);
    }

    private static function triggers(PDO $pdo): array
    {
        return $pdo->query('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function expectedTriggers(): array
    {
        return [
            'photo_backup_header_immutable'=>['photo_backups', 'UPDATE'],
            'photo_backup_header_retained'=>['photo_backups', 'DELETE'],
            'photo_backup_item_immutable'=>['photo_backup_items', 'UPDATE'],
            'photo_backup_item_retained'=>['photo_backup_items', 'DELETE'],
            'photo_backup_item_sealed'=>['photo_backup_items', 'INSERT'],
        ];
    }

    public static function assertCompleteTriggers(PDO $pdo, string $database): void
    {
        self::assertRole($pdo, $database, 'mig');
        $expected = self::expectedTriggers();
        $definer = $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        foreach (self::triggers($pdo) as $trigger) {
            $name = $trigger['TRIGGER_NAME'];
            if (($expected[$name] ?? null) !== [$trigger['EVENT_OBJECT_TABLE'], $trigger['EVENT_MANIPULATION']]
                || $trigger['ACTION_TIMING'] !== 'BEFORE' || $trigger['DEFINER'] !== $definer) {
                throw new RuntimeException('Unexpected trigger metadata');
            }
            unset($expected[$name]);
        }
        if ($expected !== []) throw new RuntimeException('Missing trigger metadata');
    }
}
