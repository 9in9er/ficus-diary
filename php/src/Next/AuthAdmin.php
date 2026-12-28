<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Operator commands. AdminApi exposes only explicit beta operations. */
final class AuthAdmin
{
    public function __construct(private AuthRepository $db,private MailQueue $mail,private Config $config,private AuthConfig $security,
        private ?\Closure $checkActor=null) {}

    private function mutation(\Closure $work): mixed
    {
        return Connection::transaction($this->db->pdo,function()use($work){
            $this->db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
            if($this->checkActor)($this->checkActor)();
            return $work();
        });
    }

    public function promoteOwner(string $id,string $email): void
    {
        Validation::id($id);
        $email=AuthRepository::email($email);
        $this->mutation(function()use($id,$email):void{
            if($this->db->execute("SELECT 1 FROM users WHERE role='admin' LIMIT 1")->fetchColumn())throw new HttpError(409,'bootstrap_unavailable');
            $user=$this->db->user($id,true);
            if(!$user||$user['email_normalized']!==$email||!$user['email_verified_at']||$user['status']!=='active'||!$user['password_hash']){
                throw new HttpError(409,'bootstrap_unavailable');
            }
            $this->db->invalidate($id);
            $this->db->execute("UPDATE users SET role='admin' WHERE id=?",[$id]);
            $this->audit('promote-owner',$id);
        });
    }

    public function firstAdmin(string $email,string $password): void
    {
        $email=AuthRepository::email($email);$hash=(new Passwords())->hash($password);
        $this->mutation(function()use($email,$hash):void{
            if($this->db->execute("SELECT 1 FROM users WHERE role='admin' LIMIT 1")->fetchColumn()||$this->db->byEmail($email))throw new HttpError(409,'bootstrap_unavailable');
            $id=Tokens::generate();$this->db->execute("INSERT INTO users(id,email,email_normalized,password_hash,status,role,email_verified_at,source_data) VALUES (?,?,?,?,'active','admin',UTC_TIMESTAMP(6),'{}')",[$id,$email,$email,$hash]);
            $this->db->defaults($id,$this->config);
            $this->audit('first-admin',$id);
        });
    }
    public function registration(bool $open,?int $limit=null): void
    {
        if($limit!==null&&($limit<1||$limit>10000))throw new \InvalidArgumentException('Invalid beta size');
        $this->mutation(function()use($open,$limit):void{
            $this->db->execute('UPDATE auth_policy SET registration_open=?,beta_limit=COALESCE(?,beta_limit) WHERE id=1',[(int)$open,$limit]);
            $this->audit($open?'registration-open':'registration-closed');
        });
    }
    public function invite(string $email,int $seconds=86400,bool $manual=false): string
    {
        $email=AuthRepository::email($email);$this->inviteLifetime($seconds);
        return $this->mutation(function()use($email,$seconds,$manual):string{
            $handle=$this->issueInvite($email,$seconds,$manual);
            $this->audit('invite');
            return $handle;
        });
    }

    private function inviteLifetime(int $seconds): void
    {
        if($seconds<1||$seconds>604800)throw new \InvalidArgumentException('Invalid invitation lifetime');
    }

    private function issueInvite(string $email,int $seconds,bool $manual): string
    {
        $existing=$this->db->byEmail($email);
        if($existing&&($manual||$existing['status']==='deleting'))throw new HttpError(409,'invitation_unavailable');
        $token=Tokens::generate();$hash=Tokens::digest($token);
        $this->db->execute('INSERT INTO invitations(token_hash,email_normalized,expires_at) VALUES (?,?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)))',[$hash,$email,$seconds]);
        if($manual)return $this->config->origin.'/auth/action#purpose=invitation&token='.$token;
        $this->mail->enqueue($email,'invitation',$token,null,$token,$seconds);
        return bin2hex($hash);
    }

    public function invitations(?string $handle=null): array
    {
        $where=$handle===null?'':' WHERE token_hash=?';
        $rows=$this->db->execute("SELECT LOWER(HEX(token_hash)) AS handle,email_normalized AS email,created_at,expires_at,consumed_at,revoked_at,reissued_at,
            CASE WHEN consumed_at IS NOT NULL THEN 'consumed' WHEN revoked_at IS NOT NULL THEN 'revoked'
                 WHEN expires_at<=UTC_TIMESTAMP(6) THEN 'expired' ELSE 'pending' END AS status
            FROM invitations".$where.' ORDER BY created_at DESC,token_hash', $handle===null?[]:[$this->inviteHash($handle)])->fetchAll();
        if($handle!==null&&!$rows)throw new HttpError(404,'not_found');
        foreach($rows as &$row)foreach(['created_at','expires_at','consumed_at','revoked_at','reissued_at'] as $date)$row[$date]=AuthRepository::iso($row[$date]);
        return $rows;
    }

    private function inviteHash(string $handle): string
    {
        if(!Tokens::valid($handle))throw new \InvalidArgumentException('Invalid invitation handle');
        return hex2bin($handle);
    }

    public function revokeInvite(string $handle): void
    {
        $hash=$this->inviteHash($handle);
        $this->mutation(function()use($hash):void{
            $count=$this->db->execute('UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=? AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6)',[$hash])->rowCount();
            if($count)$this->audit('revoke-invite');
        });
    }

    public function reissueInvite(string $handle,int $seconds=86400,bool $manual=false): string
    {
        $hash=$this->inviteHash($handle);$this->inviteLifetime($seconds);
        return $this->mutation(function()use($hash,$seconds,$manual):string{
            $old=$this->db->execute('SELECT email_normalized,consumed_at,revoked_at,reissued_at FROM invitations WHERE token_hash=? FOR UPDATE',[$hash])->fetch();
            if(!$old)throw new HttpError(404,'not_found');
            if($old['consumed_at']!==null||$old['reissued_at']!==null||$this->db->byEmail($old['email_normalized']))throw new HttpError(409,'reissue_unavailable');
            $this->db->execute('UPDATE invitations SET revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP(6)),reissued_at=UTC_TIMESTAMP(6) WHERE token_hash=?',[$hash]);
            $new=$this->issueInvite($old['email_normalized'],$seconds,$manual);
            $this->audit('reissue-invite');
            return $new;
        });
    }

    public function accounts(?string $id=null): array
    {
        $rows=$this->db->execute('SELECT id,email,status,role,created_at,email_verified_at FROM users'.
            ($id===null?'':' WHERE id=?').' ORDER BY created_at,id',$id===null?[]:[Validation::id($id)])->fetchAll();
        if($id!==null&&!$rows)throw new HttpError(404,'not_found');
        foreach($rows as &$row)foreach(['created_at','email_verified_at'] as $date)$row[$date]=AuthRepository::iso($row[$date]);
        return $rows;
    }
    public function block(string $id,bool $block): void
    {
        Validation::id($id);
        $this->mutation(function()use($id,$block):void{
            $user=$this->db->user($id,true);
            if(!$user||$user['status']==='deleting')throw new HttpError(404,'not_found');
            if($block===($user['status']==='blocked'))return;
            if($block&&$user['role']==='admin'&&$user['status']==='active'&&(int)$this->db->execute("SELECT COUNT(*) FROM users WHERE role='admin' AND status='active'")->fetchColumn()<=1)throw new HttpError(409,'last_admin');
            $this->db->invalidate($id);$this->db->execute('UPDATE users SET status=? WHERE id=?',[$block?'blocked':($user['password_hash']===null?'pending_activation':'active'),$id]);
            $this->audit($block?'block':'unblock',$id);
        });
    }
    public function revokeSessions(string $id): void
    {
        Validation::id($id);
        $this->mutation(function()use($id):void{
            if(!$this->db->user($id,true))throw new HttpError(404,'not_found');
            $this->db->invalidate($id);
            $this->audit('revoke-sessions',$id);
        });
    }
    public function activation(string $id,string $email,bool $identityConfirmed): string
    {
        if(!$identityConfirmed)throw new \InvalidArgumentException('Independent identity confirmation required');$email=AuthRepository::email($email);
        return $this->mutation(function()use($id,$email):string{
            $user=$this->db->user($id,true);if(!$user||$user['status']!=='pending_activation')throw new HttpError(409,'activation_unavailable');
            $this->db->execute("UPDATE auth_tokens SET consumed_at=UTC_TIMESTAMP(6) WHERE user_id=? AND purpose='activation_email' AND consumed_at IS NULL",[$id]);
            $grant=$this->db->issueToken($id,'activation',$this->security->activationSeconds,$email);
            $this->audit('activation',$id);
            return $grant;
        });
    }
    public function cleanup(int $limit=1000): array
    {
        if($limit<1||$limit>1000)throw new \InvalidArgumentException('Invalid cleanup batch');
        $counts=[];
        foreach([
            'sessions'=>'idle_expires_at<=UTC_TIMESTAMP(6) OR absolute_expires_at<=UTC_TIMESTAMP(6)',
            'auth_tokens'=>'expires_at<=UTC_TIMESTAMP(6) OR consumed_at IS NOT NULL',
            'invitations'=>'COALESCE(reissued_at,consumed_at,revoked_at,expires_at)<=UTC_TIMESTAMP(6)-INTERVAL 7 DAY',
            'rate_buckets'=>'expires_at<=UTC_TIMESTAMP(6)',
            'account_export_pins'=>'expires_at<=UTC_TIMESTAMP(6)',
            'mail_outbox'=>"expires_at<=UTC_TIMESTAMP(6) OR (state IN ('sent','failed') AND created_at<TIMESTAMPADD(DAY,-1,UTC_TIMESTAMP(6)))",
        ] as $table=>$condition)$counts[$table]=$this->db->execute("DELETE FROM $table WHERE $condition LIMIT $limit")->rowCount();
        return $counts;
    }
    public function plantLimit(string $id,?int $limit):void
    {
        $this->quotas($id,['plant-limit'=>$limit]);
    }

    public function quotas(string $id,array $changes): void
    {
        Validation::id($id);
        $uploads=['upload-hourly'=>'upload_hourly','upload-daily'=>'upload_daily','parallel-uploads'=>'parallel_uploads'];
        $defaults=['upload-hourly'=>$this->config->uploadHourly,'upload-daily'=>$this->config->uploadDaily,'parallel-uploads'=>$this->config->parallelUploads];
        if(!$changes||array_diff_key($changes,$uploads+['plant-limit'=>true]))throw new \InvalidArgumentException('Invalid quota fields');
        foreach($changes as $field=>$value){
            $value??=$defaults[$field]??null;
            if($value!==null&&(!is_int($value)||$value<1||$value>($field==='plant-limit'?1000000:4294967295)))throw new \InvalidArgumentException('Invalid quota value');
        }
        $this->mutation(function()use($id,$changes,$uploads,$defaults):void{
            $user=$this->db->user($id,true);
            if(!$user||$user['status']==='deleting')throw new HttpError(404,'not_found');
            $changed=false;
            if(array_key_exists('plant-limit',$changes)){
                $changed=$this->db->execute('UPDATE users SET plant_limit_override=? WHERE id=?',[$changes['plant-limit'],$id])->rowCount()>0;
            }
            $patch=array_intersect_key($changes,$uploads);
            if($patch){
                if(!$this->db->execute('SELECT 1 FROM user_quotas WHERE user_id=? FOR UPDATE',[$id])->fetchColumn())throw new HttpError(409,'quota_unprovisioned');
                $sets=[];$values=[];
                foreach($patch as $field=>$value){$sets[]=$uploads[$field].'=?';$values[]=$value??$defaults[$field];}
                $changed=$this->db->execute('UPDATE user_quotas SET '.implode(',',$sets).' WHERE user_id=?',[...$values,$id])->rowCount()>0||$changed;
            }
            if($changed)$this->audit('set-quotas',$id);
        });
    }

    private function audit(string $action,?string $id=null): void
    {
        $this->db->execute('INSERT INTO admin_actions(action,user_id) VALUES (?,?)',[$action,$id]);
    }
}
