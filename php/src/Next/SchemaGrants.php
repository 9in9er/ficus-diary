<?php
declare(strict_types=1);
namespace Ficus\Next;

final class SchemaGrants
{
    public static function verify(array $grants, string $database, string $user, string $role, bool $partialRevokes): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $database) || !preg_match('/^[a-zA-Z0-9_]+$/D', $user)) {
            throw new \RuntimeException('Unexpected database or user');
        }
        $expected = match ($role) {
            'mig' => ['SELECT','INSERT','UPDATE','DELETE','CREATE','DROP','ALTER','INDEX','REFERENCES','TRIGGER'],
            'app' => ['SELECT','INSERT','UPDATE','DELETE'],
            'ro' => ['SELECT'],
            default => throw new \RuntimeException('Unexpected database role'),
        };
        $optional = $role === 'mig' ? ['CREATE TEMPORARY TABLES'] : [];
        $scope = $partialRevokes ? $database : str_replace('_', '\_', $database);
        $actual = [];
        foreach ($grants as $grant) {
            if (!preg_match('/^GRANT (.+) ON (.+) TO `([^\x60]+)`@`([^\x60]+)`$/D', $grant, $matches) || $matches[3] !== $user) {
                throw new \RuntimeException('Unexpected grant or role');
            }
            if ($matches[1] === 'USAGE' && $matches[2] === '*.*') continue;
            if ($matches[2] !== "`$scope`.*") throw new \RuntimeException('Grant outside literal schema');
            foreach (explode(', ', $matches[1]) as $privilege) $actual[] = $privilege;
        }
        if (count($actual) !== count(array_unique($actual)) || array_diff($expected, $actual) !== []
            || array_diff($actual, array_merge($expected, $optional)) !== []) {
            throw new \RuntimeException('Privilege mismatch');
        }
    }

}
