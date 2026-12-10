<?php
declare(strict_types=1);
namespace Ficus;

interface Database
{
    public function get(string $path): ?array;
    public function create(string $path, array $data): void;
    public function transaction(callable $callback): mixed;
    public function update(string $path, array $data): void;
    public function delete(string $path): void;
    public function deleteCareEvents(string $plantId): void;
}
