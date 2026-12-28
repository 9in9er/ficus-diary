<?php
declare(strict_types=1);
namespace Ficus\Next;

final class AuthRepository
{
    public function __construct(public readonly \PDO $pdo) {}
    public static function iso(?string $value): ?string { return $value===null?null:(new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'); }
    public static function email(string $email): string
    {
        $email=mb_strtolower(trim($email));
        if(strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL))throw new HttpError(422,'invalid_email');
        return $email;
    }
    public function execute(string $sql,array $args=[]): \PDOStatement
    {
        $q=$this->pdo->prepare($sql);$q->execute($args);return $q;
    }
    public function user(string $id,bool $lock=false): ?array
    {
        return $this->execute('SELECT * FROM users WHERE id=?'.($lock?' FOR UPDATE':''),[$id])->fetch()?:null;
    }
    public function byEmail(string $email): ?array { return $this->execute('SELECT * FROM users WHERE email_normalized=?',[$email])->fetch()?:null; }
    public function token(string $token,string $purpose,bool $lock=false): ?array
    {
        if(!Tokens::valid($token))return null;
        return $this->execute('SELECT * FROM auth_tokens WHERE token_hash=? AND purpose=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP(6)'.($lock?' FOR UPDATE':''),[Tokens::digest($token),$purpose])->fetch()?:null;
    }
    /** Caller holds the user lock. Revoke prior grants and queued deliveries of this purpose. */
    public function issueToken(string $user,string $purpose,int $seconds,?string $email=null): string
    {
        $this->execute('UPDATE auth_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE user_id=? AND purpose=? AND consumed_at IS NULL',[$user,$purpose]);
        $token=Tokens::generate();
        $this->execute('INSERT INTO auth_tokens(token_hash,user_id,purpose,target_email,expires_at) VALUES (?,?,?,?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)))',
            [Tokens::digest($token),$user,$purpose,$email,$seconds]);
        return $token;
    }
    public function consume(string $token): void { $this->execute('UPDATE auth_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE token_hash=?',[Tokens::digest($token)]); }
    public function invalidate(string $owner): void
    {
        $this->execute('UPDATE users SET auth_version=auth_version+1,revision=revision+1 WHERE id=?',[$owner]);
        $this->execute('DELETE FROM sessions WHERE user_id=?',[$owner]);
        $this->execute('UPDATE auth_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE user_id=? AND consumed_at IS NULL',[$owner]);
    }
    public function defaults(string $owner,Config $config): void
    {
        $this->execute("INSERT INTO user_settings(user_id,timezone,preferences) VALUES (?,'UTC','{}')",[$owner]);
        $this->execute('INSERT INTO user_quotas VALUES (?,?,?,?,?)',[$owner,$config->plantLimit,$config->uploadHourly,$config->uploadDaily,$config->parallelUploads]);
    }
}
