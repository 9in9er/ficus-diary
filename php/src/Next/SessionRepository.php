<?php
declare(strict_types=1);
namespace Ficus\Next;
final class SessionRepository
{
    public const COOKIE = '__Host-ficus_session';
    public function __construct(private \PDO $pdo,private Config $config) {}
    /** Internal primitive only. No HTTP session/login issuance endpoint this stage. */
    public function issue(string $owner): array
    {
        $token=Tokens::generate();$csrf=Tokens::generate();
        $q=$this->pdo->prepare("INSERT INTO sessions(token_hash,user_id,auth_version,csrf_hash,created_at,last_seen_at,idle_expires_at,absolute_expires_at)
            SELECT ?,id,auth_version,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)) FROM users WHERE id=? AND status='active'");
        $q->execute([Tokens::digest($token),Tokens::digest($csrf),$this->config->idleSeconds,$this->config->absoluteSeconds,$owner]);
        if ($q->rowCount()!==1) throw new HttpError(401,'unauthorized');
        return ['token'=>$token,'csrf'=>$csrf];
    }
    public function authenticate(string $token): array
    {
        if (!Tokens::valid($token)) throw new HttpError(401,'unauthorized');
        $digest=Tokens::digest($token);
        $q=$this->pdo->prepare("SELECT s.user_id,s.csrf_hash,u.role FROM sessions s JOIN users u ON u.id=s.user_id AND u.auth_version=s.auth_version WHERE s.token_hash=? AND u.status='active' AND s.idle_expires_at>UTC_TIMESTAMP(6) AND s.absolute_expires_at>UTC_TIMESTAMP(6)");
        $q->execute([$digest]);$row=$q->fetch();if (!$row) throw new HttpError(401,'unauthorized');
        $touch=$this->pdo->prepare('UPDATE sessions SET last_seen_at=UTC_TIMESTAMP(6),idle_expires_at=LEAST(absolute_expires_at,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6))) WHERE token_hash=? AND last_seen_at<TIMESTAMPADD(SECOND,-300,UTC_TIMESTAMP(6)) AND idle_expires_at>UTC_TIMESTAMP(6) AND absolute_expires_at>UTC_TIMESTAMP(6)');
        $touch->execute([$this->config->idleSeconds,$digest]);return $row;
    }
    public function revoke(string $token): void
    {
        $q=$this->pdo->prepare('DELETE FROM sessions WHERE token_hash=?');$q->execute([Tokens::digest($token)]);
    }
    public static function cookieOptions(int $expires): array
    {
        return ['expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax'];
    }
}
