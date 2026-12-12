<?php
declare(strict_types=1);
namespace Ficus\Next;
final class UserRepository
{
    public function __construct(private \PDO $pdo) {}
    public function create(string $id, string $email, array $source = []): void
    {
        Validation::id($id);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email)>254) throw new HttpError(422, 'invalid_email');
        $q = $this->pdo->prepare('INSERT INTO users(id,email,email_normalized,source_data) VALUES (?,?,?,?)');
        $q->execute([$id,$email,mb_strtolower(trim($email)),Validation::json($source)]);
    }
    public function get(string $owner): ?array
    {
        $q=$this->pdo->prepare('SELECT id,email,status,role,auth_version,revision FROM users WHERE id=?'); $q->execute([$owner]);
        return $q->fetch() ?: null;
    }
}
