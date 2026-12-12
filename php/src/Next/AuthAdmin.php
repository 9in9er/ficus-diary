<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Trusted server-operator API. Never registered as HTTP routes. */
final class AuthAdmin
{
    public function __construct(private AuthRepository $db,private MailQueue $mail,private Config $config,private AuthConfig $security) {}
    public function firstAdmin(string $email,string $password): void
    {
        $email=AuthRepository::email($email);$hash=(new Passwords())->hash($password);
        Connection::transaction($this->db->pdo,function()use($email,$hash):void{
            $this->db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
            if($this->db->execute("SELECT 1 FROM users WHERE role='admin' LIMIT 1")->fetchColumn()||$this->db->byEmail($email))throw new HttpError(409,'bootstrap_unavailable');
            $id=Tokens::generate();$this->db->execute("INSERT INTO users(id,email,email_normalized,password_hash,status,role,email_verified_at,source_data) VALUES (?,?,?,?,'active','admin',UTC_TIMESTAMP(6),'{}')",[$id,$email,$email,$hash]);
            $this->db->defaults($id,$this->config);
        });
    }
    public function registration(bool $open,?int $limit=null): void
    {
        if($limit!==null&&($limit<1||$limit>10000))throw new \InvalidArgumentException('Invalid beta size');
        Connection::transaction($this->db->pdo,function()use($open,$limit):void{
            $this->db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
            $this->db->execute('UPDATE auth_policy SET registration_open=?,beta_limit=COALESCE(?,beta_limit) WHERE id=1',[(int)$open,$limit]);
        });
    }
    public function invite(string $email,int $seconds=86400): string
    {
        $email=AuthRepository::email($email);if($seconds<1||$seconds>604800)throw new \InvalidArgumentException('Invalid invitation lifetime');
        return Connection::transaction($this->db->pdo,function()use($email,$seconds):string{
            $token=Tokens::generate();
            $this->db->execute('INSERT INTO invitations(token_hash,email_normalized,expires_at) VALUES (?,?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)))',[Tokens::digest($token),$email,$seconds]);
            $this->mail->enqueue($email,'invitation',$token,null,$token);return bin2hex(Tokens::digest($token));
        });
    }
    public function revokeInvite(string $handle): void
    {
        if(!Tokens::valid($handle))throw new \InvalidArgumentException('Invalid invitation handle');
        $this->db->execute('UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=? AND consumed_at IS NULL',[hex2bin($handle)]);
    }
    public function block(string $id,bool $block): void
    {
        Connection::transaction($this->db->pdo,function()use($id,$block):void{
            $this->db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');$user=$this->db->user($id,true);
            if(!$user||$user['status']==='deleting')throw new HttpError(404,'not_found');
            if($block&&$user['role']==='admin'&&$user['status']==='active'&&(int)$this->db->execute("SELECT COUNT(*) FROM users WHERE role='admin' AND status='active'")->fetchColumn()<=1)throw new HttpError(409,'last_admin');
            $this->db->invalidate($id);$this->db->execute('UPDATE users SET status=? WHERE id=?',[$block?'blocked':($user['password_hash']===null?'pending_activation':'active'),$id]);
        });
    }
    public function revokeSessions(string $id): void
    {
        Connection::transaction($this->db->pdo,function()use($id):void{if(!$this->db->user($id,true))throw new HttpError(404,'not_found');$this->db->invalidate($id);});
    }
    public function activation(string $id,string $email,bool $identityConfirmed): string
    {
        if(!$identityConfirmed)throw new \InvalidArgumentException('Independent identity confirmation required');$email=AuthRepository::email($email);
        return Connection::transaction($this->db->pdo,function()use($id,$email):string{
            $user=$this->db->user($id,true);if(!$user||$user['status']!=='pending_activation')throw new HttpError(409,'activation_unavailable');
            $this->db->execute("UPDATE auth_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE user_id=? AND purpose='activation_email' AND consumed_at IS NULL",[$id]);
            return $this->db->issueToken($id,'activation',$this->security->activationSeconds,$email);
        });
    }
    public function cleanup(): array
    {
        $counts=[];
        foreach([
            'sessions'=>'idle_expires_at<=UTC_TIMESTAMP(6) OR absolute_expires_at<=UTC_TIMESTAMP(6)',
            'auth_tokens'=>'expires_at<=UTC_TIMESTAMP(6) OR consumed_at IS NOT NULL',
            'invitations'=>'expires_at<=UTC_TIMESTAMP(6) OR consumed_at IS NOT NULL OR revoked_at IS NOT NULL',
            'rate_buckets'=>'expires_at<=UTC_TIMESTAMP(6)',
            'mail_outbox'=>"expires_at<=UTC_TIMESTAMP(6) OR (state IN ('sent','failed') AND created_at<TIMESTAMPADD(DAY,-1,UTC_TIMESTAMP(6)))",
        ] as $table=>$condition)$counts[$table]=$this->db->execute("DELETE FROM $table WHERE $condition LIMIT 1000")->rowCount();
        return $counts;
    }
    public function plantLimit(string $id,?int $limit):void
    {
        if($limit!==null&&($limit<1||$limit>1000000))throw new \InvalidArgumentException('Invalid individual plant limit');
        Connection::transaction($this->db->pdo,function()use($id,$limit):void{if(!$this->db->user($id,true))throw new HttpError(404,'not_found');$this->db->execute('UPDATE users SET plant_limit_override=? WHERE id=?',[$limit,$id]);});
    }
}
