<?php
declare(strict_types=1);
namespace Ficus\Next;
final class Tokens
{
    public static function generate(): string { return bin2hex(random_bytes(32)); }
    public static function digest(string $token): string { return hash('sha256',$token,true); }
    public static function valid(string $token): bool { return preg_match('/^[0-9a-f]{64}$/D',$token)===1; }
}
