<?php
declare(strict_types=1);
namespace Ficus\Next;
final class SessionRepository
{
    public const COOKIE = '__Host-ficus_session';
    public function __construct(private \PDO $pdo,private Config $config,private ?AuthConfig $security=null) {}
    public function issue(string $owner): array
    {
        return $this->create($owner);
    }
    public function anonymous(): array { return $this->create(null); }
    private function create(?string $owner,?array $previous=null,bool $fresh=false): array
    {
        $token=Tokens::generate();$csrf=$this->security?->csrf($token)??Tokens::generate();
        $anonymous=$this->security?->anonymousSeconds??900;
        $idle=$owner===null?$anonymous:$this->config->idleSeconds;
        $absolute=$owner===null?$anonymous:$this->config->absoluteSeconds;
        $user=null;
        if($owner!==null){$q=$this->pdo->prepare("SELECT auth_version FROM users WHERE id=? AND status='active'");$q->execute([$owner]);$user=$q->fetch();if(!$user)throw new HttpError(401,'unauthorized');}
        $q=$this->pdo->prepare('INSERT INTO sessions(token_hash,user_id,auth_version,csrf_hash,created_at,last_seen_at,idle_expires_at,absolute_expires_at,handle,fresh_until)
            VALUES(?,?,?,?,COALESCE(?,UTC_TIMESTAMP(6)),UTC_TIMESTAMP(6),LEAST(TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),COALESCE(?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)))),COALESCE(?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6))),?,IF(?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),NULL))');
        $q->execute([Tokens::digest($token),$owner,$user['auth_version']??null,Tokens::digest($csrf),$previous['created_at']??null,$idle,
            $previous['absolute_expires_at']??null,$absolute,$previous['absolute_expires_at']??null,$absolute,random_bytes(16),(int)$fresh,$this->security?->freshSeconds??300]);
        $row=$this->resolve($token,true);
        return ['token'=>$token,'csrf'=>$csrf,'expiresAt'=>$row['absolute_expires_at']];
    }
    public function resolve(string $token,bool $allowAnonymous=false,bool $lock=false): array
    {
        if (!Tokens::valid($token)) throw new HttpError(401,'unauthorized');
        if($lock&&!$this->pdo->inTransaction())throw new \LogicException('Session lock requires transaction');
        $digest=Tokens::digest($token);
        $q=$this->pdo->prepare("SELECT s.*,u.role,(s.last_seen_at<TIMESTAMPADD(SECOND,-300,UTC_TIMESTAMP(6))) AS needs_touch FROM sessions s LEFT JOIN users u ON u.id=s.user_id
            WHERE s.token_hash=? AND (s.user_id IS NULL OR (u.status='active' AND u.auth_version=s.auth_version))
            AND s.idle_expires_at>UTC_TIMESTAMP(6) AND s.absolute_expires_at>UTC_TIMESTAMP(6)".($lock?' FOR UPDATE':''));
        $q->execute([$digest]);$row=$q->fetch();if (!$row) throw new HttpError(401,'unauthorized');
        if($this->security!==null&&($row['handle']===null||!hash_equals($row['csrf_hash'],Tokens::digest($this->security->csrf($token)))))throw new HttpError(401,'unauthorized');
        if(!$allowAnonymous&&$row['user_id']===null)throw new HttpError(401,'unauthorized');
        return $row;
    }
    public function authenticate(string $token): array
    {
        $row=$this->resolve($token);
        if(!(bool)$row['needs_touch'])return $row;
        $touch=$this->pdo->prepare('UPDATE sessions SET last_seen_at=UTC_TIMESTAMP(6),idle_expires_at=LEAST(absolute_expires_at,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6))) WHERE token_hash=? AND last_seen_at<TIMESTAMPADD(SECOND,-300,UTC_TIMESTAMP(6)) AND idle_expires_at>UTC_TIMESTAMP(6) AND absolute_expires_at>UTC_TIMESTAMP(6)');
        $touch->execute([$this->config->idleSeconds,Tokens::digest($token)]);return $row;
    }
    /** Caller locks user first, then current session. No grace alias for old SID. */
    public function rotate(string $token,bool $fresh): array
    {
        $old=$this->resolve($token,false,true);
        $new=$this->create($old['user_id'],$old,$fresh);$this->revoke($token);return $new;
    }
    public function requireFresh(string $token): array
    {
        $row=$this->resolve($token,false,true);
        $q=$this->pdo->prepare('SELECT fresh_until>UTC_TIMESTAMP(6) FROM sessions WHERE token_hash=?');$q->execute([Tokens::digest($token)]);
        if((int)$q->fetchColumn()!==1)throw new HttpError(403,'reauth_required');return $row;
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
