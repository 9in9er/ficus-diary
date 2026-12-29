<?php
declare(strict_types=1);
namespace Ficus\Next;

final class AuthService
{
    public function __construct(
        private AuthRepository $db,private SessionRepository $sessions,private Passwords $passwords,
        private MailQueue $mail,private RateLimiter $rates,private Config $config,private AuthConfig $security,
    ) {}
    public function deletionEnabled(): bool { return AccountDeletion::enabled($this->config); }
    private function limit(string $action,string $ip,?string $account,int $perAccount,int $perIp,int $seconds): void
    {
        $this->rates->consume($this->security->bucket($action.':ip:'.$ip),$perIp,$seconds);
        if($account!==null)$this->rates->consume($this->security->bucket($action.':account:'.$account),$perAccount,$seconds);
    }
    public function bootstrap(string $sid,string $ip): array
    {
        $new=null;
        if($sid===''){
            $this->limit('anonymous',$ip,null,1,60,3600);$new=$this->sessions->anonymous();$sid=$new['token'];
        }
        $row=$this->sessions->resolve($sid,true);
        if($row['user_id']!==null)$this->sessions->authenticate($sid);
        return ['data'=>['user'=>$row['user_id']===null?null:$this->publicUser($this->db->user($row['user_id'])),'csrfToken'=>$this->security->csrf($sid),'expiresAt'=>AuthRepository::iso($row['absolute_expires_at'])], 'session'=>$new];
    }
    public function guard(string $sid,array $headers): array
    {
        $row=$this->sessions->resolve($sid,true);$csrf=$headers['x-csrf-token']??'';
        if(($headers['origin']??'')!==$this->config->origin||!is_string($csrf)||!Tokens::valid($csrf)||!hash_equals($row['csrf_hash'],Tokens::digest($csrf)))throw new HttpError(403,'csrf_rejected');
        return $row;
    }
    private function owner(string $sid): string { return $this->sessions->authenticate($sid)['user_id']; }
    private function lockedOwner(string $sid,bool $fresh=false): array
    {
        $owner=$this->sessions->resolve($sid)['user_id'];
        $user=$this->db->user($owner,true);
        if(!$user||$user['status']!=='active')throw new HttpError(401,'unauthorized');
        if($fresh)$this->sessions->requireFresh($sid);else $this->sessions->resolve($sid,false,true);
        return $user;
    }
    private function publicUser(array $user): array
    {
        return ['id'=>$user['id'],'email'=>$user['email'],'emailVerified'=>$user['email_verified_at']!==null,'status'=>$user['status'],'role'=>$user['role'],'revision'=>$user['revision']];
    }
    public function account(string $sid): array { return $this->publicUser($this->db->user($this->owner($sid))); }
    public function login(string $sid,string $email,string $password,string $ip): array
    {
        $email=AuthRepository::email($email);$this->limit('login',$ip,null,1,30,900);
        if($this->sessions->resolve($sid,true)['user_id']!==null)throw new HttpError(409,'already_authenticated');
        $user=$this->db->byEmail($email);
        // A valid synthetic hash with current default cost, generated once per worker.
        // Both existing and absent accounts perform one password_verify.
        static $dummy=null;$dummy??=$this->passwords->hash('synthetic dummy verification phrase');
        $valid=$this->passwords->verify($password,$user['password_hash']??$dummy);
        if(!$valid||!$user||$user['status']!=='active'||$user['email_verified_at']===null){
            // Failed-account throttling must not let knowledge of an email deny
            // a correct password on a different device indefinitely. Peer rate
            // still bounds work before verification; no account lock flag exists.
            $this->rates->consume($this->security->bucket('login:account:'.$email),5,900);
            throw new HttpError(401,'invalid_credentials');
        }
        $replacement=$this->passwords->needsRehash($user['password_hash'])?$this->passwords->hash($password):null;
        return Connection::transaction($this->db->pdo,function()use($sid,$user,$replacement):array{
            $current=$this->db->user($user['id'],true);$this->sessions->resolve($sid,true,true);
            if($current['status']!=='active'||$current['email_verified_at']===null||!hash_equals($current['password_hash']??'',$user['password_hash'])||$current['auth_version']!==$user['auth_version'])throw new HttpError(401,'invalid_credentials');
            if($replacement!==null)$this->db->execute('UPDATE users SET password_hash=? WHERE id=?',[$replacement,$current['id']]);
            $this->sessions->revoke($sid);$session=$this->sessions->issue($current['id']);
            return ['data'=>['user'=>$this->publicUser($current),'csrfToken'=>$session['csrf']],'session'=>$session];
        });
    }
    public const CONSENT_VERSION = 'beta-1';

    public function register(string $sid,string $invite,string $email,string $password,string $ip,mixed $consentAccepted,string $consentVersion): array
    {
        if ($consentAccepted !== true || $consentVersion !== self::CONSENT_VERSION) {
            throw new HttpError(422, 'invalid_consent');
        }
        $email=AuthRepository::email($email);$this->limit('register',$ip,$email,3,6,3600);
        if($this->sessions->resolve($sid,true)['user_id']!==null)throw new HttpError(409,'already_authenticated');
        $hash=$this->passwords->hash($password);
        try { return Connection::transaction($this->db->pdo,function()use($sid,$invite,$email,$hash):array{
            $policy=$this->db->execute('SELECT * FROM auth_policy WHERE id=1 FOR UPDATE')->fetch();
            $this->sessions->resolve($sid,true,true);
            $invitation=Tokens::valid($invite)?$this->db->execute('SELECT * FROM invitations WHERE token_hash=? AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6) FOR UPDATE',[Tokens::digest($invite)])->fetch():false;
            $size=(int)$this->db->execute("SELECT COUNT(*) FROM users WHERE status<>'deleting'")->fetchColumn();
            if(!$policy['registration_open']||!$invitation||$invitation['email_normalized']!==$email||$size>=(int)$policy['beta_limit']||$this->db->byEmail($email))return ['accepted'=>true];
            $id=Tokens::generate();
            $this->db->execute(
                "INSERT INTO users(id,email,email_normalized,password_hash,status,source_data)
                 VALUES (?,?,?,?,'active',JSON_OBJECT('registrationConsent',JSON_OBJECT(
                    'version',?, 'acceptedAt',DATE_FORMAT(UTC_TIMESTAMP(6),'%Y-%m-%dT%H:%i:%s.%fZ')
                 )))",
                [$id,$email,$email,$hash,self::CONSENT_VERSION]
            );
            $this->db->defaults($id,$this->config);
            $this->db->execute('UPDATE invitations SET consumed_at=UTC_TIMESTAMP(6) WHERE token_hash=?',[Tokens::digest($invite)]);
            $token=$this->db->issueToken($id,'verify_email',$this->security->verifySeconds,$email);$this->mail->enqueue($email,'verify_email',$token,$id);
            return ['accepted'=>true];
        }); } catch(\PDOException $e){if(($e->errorInfo[1]??0)===1062)return ['accepted'=>true];throw $e;}
    }
    public function requestEmail(string $purpose,string $email,string $ip): array
    {
        $email=AuthRepository::email($email);$this->limit('email-'.$purpose,$ip,$email,3,10,3600);
        $this->rates->consume($this->security->bucket('all-public-mail'),100,3600);
        $snapshot=$this->db->byEmail($email);
        if($snapshot)Connection::transaction($this->db->pdo,function()use($snapshot,$purpose):void{
            $user=$this->db->user($snapshot['id'],true);
            if(!$user||$user['status']!=='active'||($purpose==='reset_password'&&$user['email_verified_at']===null)||($purpose==='verify_email'&&$user['email_verified_at']!==null))return;
            $token=$this->db->issueToken($user['id'],$purpose,$purpose==='reset_password'?$this->security->resetSeconds:$this->security->verifySeconds,$user['email_normalized']);
            $this->mail->enqueue($user['email'],$purpose,$token,$user['id']);
        });
        return ['accepted'=>true];
    }
    /** Peek identifies lock scope; then user->token locks and revalidation prevent concurrent consume. */
    private function withToken(string $token,string $purpose,callable $work): array
    {
        $snapshot=$this->db->token($token,$purpose);if(!$snapshot)throw new HttpError(422,'invalid_token');
        return Connection::transaction($this->db->pdo,function()use($snapshot,$token,$purpose,$work):array{
            $user=$this->db->user($snapshot['user_id'],true);$grant=$this->db->token($token,$purpose,true);
            if(!$grant||!$user)throw new HttpError(422,'invalid_token');return $work($user,$grant);
        });
    }
    public function verifyEmail(string $token,string $ip): array
    {
        $this->limit('token',$ip,null,1,10,60);
        return $this->withToken($token,'verify_email',function(array $user,array $grant)use($token):array{
            if($user['status']!=='active'||$user['email_normalized']!==$grant['target_email'])throw new HttpError(422,'invalid_token');
            $this->db->consume($token);$this->db->execute('UPDATE users SET email_verified_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE id=?',[$user['id']]);return ['confirmed'=>true];
        });
    }
    public function resetPassword(string $token,string $password,string $ip): array
    {
        $this->limit('token',$ip,null,1,10,60);$hash=$this->passwords->hash($password);
        return $this->withToken($token,'reset_password',function(array $user,array $grant)use($hash):array{
            if($user['status']!=='active'||$user['email_verified_at']===null||$grant['target_email']!==$user['email_normalized'])throw new HttpError(422,'invalid_token');
            $this->db->invalidate($user['id']);$this->db->execute('UPDATE users SET password_hash=? WHERE id=?',[$hash,$user['id']]);
            $this->mail->enqueue($user['email'],'password_changed',null,$user['id']);return ['reset'=>true];
        });
    }
    public function reauth(string $sid,string $password,string $ip,bool $deletion=false): array
    {
        if($deletion&&!$this->deletionEnabled())throw new HttpError(404,'not_found');
        $owner=$this->owner($sid);$this->limit('reauth',$ip,$owner,5,30,900);$snapshot=$this->db->user($owner);
        if(!$this->passwords->verify($password,$snapshot['password_hash']??''))throw new HttpError(401,'invalid_credentials');
        return Connection::transaction($this->db->pdo,function()use($sid,$snapshot,$deletion):array{
            $user=$this->lockedOwner($sid);
            if(!hash_equals($user['password_hash']??'',$snapshot['password_hash']??''))throw new HttpError(401,'invalid_credentials');
            $session=$this->sessions->rotate($sid,true);
            $current=$this->sessions->resolve($session['token']);
            $data=['reauthenticated'=>true,'csrfToken'=>$session['csrf'],'validUntil'=>AuthRepository::iso($current['fresh_until'])];
            if($deletion){
                $proof=$this->db->issueToken($user['id'],'delete_account',$this->security->freshSeconds);
                $this->db->execute('UPDATE auth_tokens SET session_handle=? WHERE token_hash=?',[$current['handle'],Tokens::digest($proof)]);
                $data['proof']=$proof;
            }
            return ['data'=>$data,'session'=>$session];
        });
    }
    public function deleteAccount(string $sid,string $proof): array
    {
        if(!$this->deletionEnabled())throw new HttpError(404,'not_found');
        return Connection::transaction($this->db->pdo,function()use($sid,$proof):array{
            $this->db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
            $user=$this->lockedOwner($sid,true);
            $session=$this->sessions->resolve($sid,false,true);
            $grant=$this->db->token($proof,'delete_account',true);
            if(!$grant||$grant['user_id']!==$user['id']||$grant['session_handle']!==$session['handle'])throw new HttpError(422,'invalid_token');
            AccountDeletion::request($this->db,$user['id']);
            return ['accepted'=>true];
        });
    }
    public function changePassword(string $sid,string $oldPassword,string $password,string $ip): array
    {
        $this->limit('password-change',$ip,$this->owner($sid),5,20,3600);
        $snapshot=$this->db->user($this->owner($sid));
        if(!$this->passwords->verify($oldPassword,$snapshot['password_hash']??''))throw new HttpError(401,'invalid_credentials');
        $hash=$this->passwords->hash($password);
        return Connection::transaction($this->db->pdo,function()use($sid,$snapshot,$hash):array{
            $user=$this->lockedOwner($sid,true);if(!hash_equals($user['password_hash']??'',$snapshot['password_hash']??''))throw new HttpError(401,'invalid_credentials');
            $this->db->invalidate($user['id']);$this->db->execute('UPDATE users SET password_hash=? WHERE id=?',[$hash,$user['id']]);
            $this->mail->enqueue($user['email'],'password_changed',null,$user['id']);return ['changed'=>true];
        });
    }
    public function changeEmail(string $sid,string $email,string $ip): array
    {
        $this->limit('email-change',$ip,$this->owner($sid),3,20,86400);
        $email=AuthRepository::email($email);
        return Connection::transaction($this->db->pdo,function()use($sid,$email):array{
            $user=$this->lockedOwner($sid,true);
            if($email!==$user['email_normalized']&&!$this->db->byEmail($email)){
                $token=$this->db->issueToken($user['id'],'email_change',$this->security->verifySeconds,$email);
                $this->mail->enqueue($email,'email_change',$token,$user['id']);$this->mail->enqueue($user['email'],'email_change_requested',null,$user['id']);
            }
            return ['accepted'=>true];
        });
    }
    public function confirmEmailChange(string $token,string $ip): array
    {
        $this->limit('token',$ip,null,1,10,60);
        try { return $this->withToken($token,'email_change',function(array $user,array $grant):array{
            if($user['status']!=='active'||$this->db->byEmail($grant['target_email']))throw new HttpError(422,'invalid_token');
            $this->db->invalidate($user['id']);
            $this->db->execute('UPDATE users SET email=?,email_normalized=?,email_verified_at=UTC_TIMESTAMP(6) WHERE id=?',[$grant['target_email'],$grant['target_email'],$user['id']]);
            $this->mail->enqueue($user['email'],'email_changed',null,$user['id']);return ['changed'=>true];
        }); } catch(\PDOException $e){if($e->getCode()==='23000')throw new HttpError(422,'invalid_token');throw $e;}
    }
    public function sessions(string $sid): array
    {
        $row=$this->sessions->authenticate($sid);
        $rows=$this->db->execute('SELECT LOWER(HEX(handle)) AS id,created_at,last_seen_at,absolute_expires_at FROM sessions WHERE user_id=? AND auth_version=? AND idle_expires_at>UTC_TIMESTAMP(6) AND absolute_expires_at>UTC_TIMESTAMP(6)',[$row['user_id'],$row['auth_version']])->fetchAll();
        return array_map(static fn(array $session):array=>['id'=>$session['id'],'createdAt'=>AuthRepository::iso($session['created_at']),
            'lastSeenAt'=>AuthRepository::iso($session['last_seen_at']),'expiresAt'=>AuthRepository::iso($session['absolute_expires_at']),
            'current'=>hash_equals($session['id'],bin2hex($row['handle']))],$rows);
    }
    public function revokeSession(string $sid,string $handle): array
    {
        if(!preg_match('/^[0-9a-f]{32}$/D',$handle))throw new HttpError(422,'invalid_session');
        return Connection::transaction($this->db->pdo,function()use($sid,$handle):array{
            $user=$this->lockedOwner($sid,true);$current=$this->sessions->resolve($sid);
            $this->db->execute('DELETE FROM sessions WHERE user_id=? AND handle=?',[$user['id'],hex2bin($handle)]);
            return ['revoked'=>true,'current'=>hash_equals(bin2hex($current['handle']),$handle)];
        });
    }
    public function revokeAll(string $sid): array
    {
        return Connection::transaction($this->db->pdo,function()use($sid):array{
            $user=$this->lockedOwner($sid,true);$this->db->invalidate($user['id']);return ['revoked'=>true];
        });
    }
    public function logout(string $sid): void { $this->sessions->revoke($sid); }
    public function startActivation(string $grant,string $email,string $ip): array
    {
        $email=AuthRepository::email($email);$this->limit('activation',$ip,hash('sha256',$grant),5,10,900);
        return $this->withToken($grant,'activation',function(array $user,array $token)use($email):array{
            if($user['status']!=='pending_activation'||$token['target_email']!==$email)throw new HttpError(422,'invalid_token');
            $proof=$this->db->issueToken($user['id'],'activation_email',$this->security->activationSeconds,$email);$this->mail->enqueue($email,'activation_email',$proof,$user['id']);return ['accepted'=>true];
        });
    }
    public function finishActivation(string $grant,string $emailToken,string $password,string $ip): array
    {
        $this->limit('activation',$ip,hash('sha256',$grant),5,10,900);$hash=$this->passwords->hash($password);
        try { return $this->withToken($grant,'activation',function(array $user,array $identity)use($emailToken,$hash):array{
            $proof=$this->db->token($emailToken,'activation_email',true);
            if($user['status']!=='pending_activation'||!$proof||$proof['user_id']!==$user['id']||$proof['target_email']!==$identity['target_email'])throw new HttpError(422,'invalid_token');
            $other=$this->db->byEmail($proof['target_email']);if($other&&$other['id']!==$user['id'])throw new HttpError(422,'invalid_token');
            $this->db->invalidate($user['id']);
            $this->db->execute("UPDATE users SET status='active',email=?,email_normalized=?,email_verified_at=UTC_TIMESTAMP(6),password_hash=? WHERE id=?",[$proof['target_email'],$proof['target_email'],$hash,$user['id']]);
            $this->db->execute("INSERT IGNORE INTO user_settings(user_id,timezone,preferences) VALUES (?,'UTC','{}')",[$user['id']]);
            $this->db->execute('INSERT IGNORE INTO user_quotas VALUES (?,?,?,?,?)',[$user['id'],$this->config->plantLimit,$this->config->uploadHourly,$this->config->uploadDaily,$this->config->parallelUploads]);
            $this->mail->enqueue($proof['target_email'],'password_changed',null,$user['id']);return ['activated'=>true];
        }); } catch(\PDOException $e){if($e->getCode()==='23000')throw new HttpError(422,'invalid_token');throw $e;}
    }
}
