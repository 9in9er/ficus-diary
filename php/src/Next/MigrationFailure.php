<?php
declare(strict_types=1);
namespace Ficus\Next;

final class MigrationFailure extends \RuntimeException
{
    public function __construct(
        public readonly string $stage,
        public readonly ?int $migration,
        public readonly ?int $operation,
        public readonly string $classification,
        public readonly ?string $sqlState = null,
        public readonly ?int $mysqlCode = null,
    ) {
        parent::__construct('SQL schema operation failed');
    }

    public static function fromThrowable(\Throwable $error, string $stage, ?int $migration = null, ?int $operation = null): self
    {
        if ($error instanceof self) return $error;
        $state = null;
        $code = null;
        if ($error instanceof \PDOException) {
            $candidate = $error->errorInfo[0] ?? $error->getCode();
            if (is_string($candidate) && preg_match('/^[A-Z0-9]{5}$/D', $candidate)) $state = $candidate;
            $candidate = $error->errorInfo[1] ?? null;
            if (is_int($candidate) && $candidate > 0) $code = $candidate;
            $classification = match ($code) {
                1044, 1045, 1142, 1143, 1227, 1370 => 'privilege_denied',
                1418, 1419 => 'binary_logging_restriction',
                1064 => 'sql_syntax',
                1050, 1060, 1061, 1359 => 'object_already_exists',
                1215, 1822, 3780 => 'foreign_key',
                1070, 1071, 1118 => 'index_or_row_limit',
                3819 => 'check_constraint',
                1644 => 'server_signal',
                1205, 1213 => 'lock_or_deadlock',
                1021, 1114 => 'storage_limit',
                1290 => 'server_restriction',
                2002, 2003, 2006, 2013 => 'connection_error',
                default => 'sql_error',
            };
        } else {
            $classification = 'operation_failed';
        }
        // Never retain an upstream exception: its message, trace or arguments may contain secrets.
        return new self($stage, $migration, $operation, $classification, $state, $code);
    }

    public function diagnostic(): array
    {
        return [
            'migration' => $this->migration,
            'stage' => $this->stage,
            'operation' => $this->operation,
            'sqlstate' => $this->sqlState,
            'mysql_code' => $this->mysqlCode,
            'classification' => $this->classification,
        ];
    }
}
