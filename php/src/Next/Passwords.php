<?php
declare(strict_types=1);
namespace Ficus\Next;
final class Passwords
{
    private function algorithm(): string { return in_array('argon2id',password_algos(),true)?PASSWORD_ARGON2ID:PASSWORD_BCRYPT; }
    public function hash(string $password): string
    {
        if (!mb_check_encoding($password,'UTF-8') || mb_strlen($password)<12 || strlen($password)>1024 || str_contains($password,"\0")
            || ($this->algorithm()===PASSWORD_BCRYPT && strlen($password)>72)) throw new HttpError(422,'invalid_password');
        return password_hash($password,$this->algorithm());
    }
    public function verify(string $password,string $hash): bool
    {
        if (!mb_check_encoding($password,'UTF-8') || strlen($password)>1024 || str_contains($password,"\0") ||
            (password_get_info($hash)['algoName']==='bcrypt' && strlen($password)>72)) return false;
        return password_verify($password,$hash);
    }
    public function needsRehash(string $hash): bool { return password_needs_rehash($hash,$this->algorithm()); }
}
