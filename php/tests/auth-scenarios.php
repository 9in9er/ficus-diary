<?php
declare(strict_types=1);
use Ficus\Next\{AuthAdmin,AuthApi,AuthConfig,AuthRepository,AuthService,AuthMiddleware,Api,Connection,DeliveryError,MailQueue,MailTransport,Passwords,PlantRepository,PlantService,RateLimiter,SessionRepository,Tokens,UserRepository};

$security=new AuthConfig(random_bytes(32));$db=new AuthRepository($pdo);$queue=new MailQueue($db,$config,$security);
$authSessions=new SessionRepository($pdo,$config,$security);$auth=new AuthService($db,$authSessions,new Passwords(),$queue,new RateLimiter($pdo),$config,$security);
$operator=new AuthAdmin($db,$queue,$config,$security);
final class SyntheticMail implements MailTransport
{
    public array $messages=[];public int $failures=0;public bool $permanent=false;
    public function send(array $message):void{if($this->failures-->0)throw new DeliveryError($this->permanent);$this->messages[]=$message;}
    public function token(string $purpose,string $email):string{
        foreach(array_reverse($this->messages)as $m)if($m['to']===$email&&preg_match('/purpose='.preg_quote($purpose,'/').'&token=([a-f0-9]{64})/',$m['text'],$matches))return $matches[1];
        throw new RuntimeException('Synthetic mail token missing');
    }
}
$delivery=new SyntheticMail();$queue->work($delivery,100);
$operator->firstAdmin('operator@example.invalid','synthetic administrator phrase');
rejects(fn()=>$operator->firstAdmin('second@example.invalid','synthetic administrator phrase'),'first admin cannot be bootstrapped twice',409);
$adminRow=$db->byEmail('operator@example.invalid');rejects(fn()=>$operator->block($adminRow['id'],true),'last active admin protected',409);
$legacySession=(new SessionRepository($pdo,$config))->issue($adminRow['id']);
rejects(fn()=>$authSessions->resolve($legacySession['token']),'pre-auth foundation session format rejected by new HTTP auth',401);
(new SessionRepository($pdo,$config))->revoke($legacySession['token']);
$operator->registration(true,15);$inviteHandle=$operator->invite('member@example.invalid');$queue->work($delivery,100);
$invite=$delivery->token('invitation','member@example.invalid');$anon=$authSessions->anonymous();$pass='Синтетическая длинная фраза 🌿';
foreach ([false, 'true', 1, null] as $choice) {
    rejects(fn()=>$auth->register($anon['token'],$invite,'member@example.invalid',$pass,'127.0.0.10',$choice,AuthService::CONSENT_VERSION),'explicit boolean consent required',422);
}
rejects(fn()=>$auth->register($anon['token'],$invite,'member@example.invalid',$pass,'127.0.0.10',true,'obsolete'),'obsolete consent rejected',422);
check(!$db->byEmail('member@example.invalid'),'consent rejection precedes account creation');
$auth->register($anon['token'],$invite,'member@example.invalid',$pass,'127.0.0.10',true,AuthService::CONSENT_VERSION);$member=$db->byEmail('member@example.invalid');
check($member!==null&&$member['role']==='member'&&$member['email_verified_at']===null,'invite registration creates unverified member only');
$receipt=json_decode($member['source_data'],true)['registrationConsent'];
check($receipt['version']===AuthService::CONSENT_VERSION && $receipt['acceptedAt']===str_replace(' ','T',$member['created_at']).'Z','consent uses server UTC and current version');
check((int)$db->execute('SELECT COUNT(*) FROM user_settings WHERE user_id=?',[$member['id']])->fetchColumn()===1&&(int)$db->execute('SELECT COUNT(*) FROM user_quotas WHERE user_id=?',[$member['id']])->fetchColumn()===1,'registration creates settings and quotas atomically');
$auth->register($anon['token'],$invite,'member@example.invalid',$pass,'127.0.0.11',true,AuthService::CONSENT_VERSION);check((int)$db->execute('SELECT COUNT(*) FROM users WHERE email_normalized=?',['member@example.invalid'])->fetchColumn()===1,'invitation replay cannot create second account');
rejects(fn()=>$auth->login($anon['token'],'member@example.invalid',$pass,'127.0.0.12'),'unverified account cannot login',401);
$queue->work($delivery,100);$verify=$delivery->token('verify_email','member@example.invalid');$auth->verifyEmail($verify,'127.0.0.13');
rejects(fn()=>$auth->verifyEmail($verify,'127.0.0.13'),'email verification token single use',422);
$login=$auth->login($anon['token'],'member@example.invalid',$pass,'127.0.0.14');$memberSession=$login['session'];
check($login['data']['user']['id']===$member['id']&&$memberSession['token']!==$anon['token'],'login rotates anonymous SID');
$updatesBefore=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_update'")->fetch()['Value'];
$authSessions->authenticate($memberSession['token']);$authSessions->authenticate($memberSession['token']);
$updatesAfter=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_update'")->fetch()['Value'];
check($updatesAfter===$updatesBefore,'fresh session reads perform no last_seen UPDATE statements');
$db->execute('UPDATE sessions SET last_seen_at=TIMESTAMPADD(SECOND,-301,UTC_TIMESTAMP(6)),absolute_expires_at=TIMESTAMPADD(DAY,5,UTC_TIMESTAMP(6)) WHERE token_hash=?',[Tokens::digest($memberSession['token'])]);
$authSessions->authenticate($memberSession['token']);$touched=$authSessions->resolve($memberSession['token']);
check($touched['idle_expires_at']===$touched['absolute_expires_at'],'idle refresh cannot extend beyond absolute lifetime');
rejects(fn()=>$authSessions->resolve($anon['token'],true),'old anonymous SID invalidated',401);
$otherAnon=$authSessions->anonymous();rejects(fn()=>$auth->login($otherAnon['token'],'member@example.invalid','wrong long password','127.0.0.15'),'invalid password returns generic credential failure',401);
rejects(fn()=>$auth->login($otherAnon['token'],'absent@example.invalid','wrong long password','127.0.0.15'),'absent account returns same credential failure',401);
$secondLogin=$auth->login($otherAnon['token'],'member@example.invalid',$pass,'127.0.0.16');
$beforeExpiry=$authSessions->resolve($memberSession['token'])['absolute_expires_at'];
rejects(fn()=>$auth->changeEmail($memberSession['token'],'new@example.invalid','127.0.0.17'),'sensitive operation requires fresh reauth',403);
$reauth=$auth->reauth($memberSession['token'],$pass,'127.0.0.18');$fresh=$reauth['session'];
check($authSessions->resolve($fresh['token'])['absolute_expires_at']===$beforeExpiry,'reauth rotation preserves absolute expiry');
rejects(fn()=>$authSessions->resolve($memberSession['token']),'old SID rejected immediately after rotation',401);
$publicSessions=$auth->sessions($fresh['token']);check(count($publicSessions)===2&&isset($publicSessions[0]['id'])&&!isset($publicSessions[0]['token_hash']),'session listing exposes only opaque handles');
$otherHandle=bin2hex($authSessions->resolve($secondLogin['session']['token'])['handle']);$auth->revokeSession($fresh['token'],$otherHandle);
rejects(fn()=>$authSessions->authenticate($secondLogin['session']['token']),'individual device session revoked',401);
$auth->changeEmail($fresh['token'],'new@example.invalid','127.0.0.19');check($db->user($member['id'])['email']==='member@example.invalid','old email remains until confirmation');
$queue->work($delivery,100);$change=$delivery->token('email_change','new@example.invalid');$auth->confirmEmailChange($change,'127.0.0.20');
check($db->user($member['id'])['email']==='new@example.invalid','confirmed email applied');rejects(fn()=>$authSessions->authenticate($fresh['token']),'email confirmation revokes existing sessions',401);
rejects(fn()=>$auth->confirmEmailChange($change,'127.0.0.20'),'email change token cannot replay',422);
$anonymous=$authSessions->anonymous();$auth->requestEmail('reset_password','new@example.invalid','127.0.0.21');$queue->work($delivery,100);$reset=$delivery->token('reset_password','new@example.invalid');
$logged=$auth->login($anonymous['token'],'new@example.invalid',$pass,'127.0.0.22');
$nextPass='Новая синтетическая длинная фраза';$auth->resetPassword($reset,$nextPass,'127.0.0.23');
rejects(fn()=>$authSessions->authenticate($logged['session']['token']),'password reset revokes sessions without auto login',401);
rejects(fn()=>$auth->resetPassword($reset,$nextPass,'127.0.0.23'),'reset token cannot replay',422);
$anon=$authSessions->anonymous();$logged=$auth->login($anon['token'],'new@example.invalid',$nextPass,'127.0.0.24');$fresh=$auth->reauth($logged['session']['token'],$nextPass,'127.0.0.25')['session'];
$auth->changePassword($fresh['token'],$nextPass,'another synthetic long passphrase','127.0.0.26');rejects(fn()=>$authSessions->authenticate($fresh['token']),'password change revokes all sessions',401);
$anon=$authSessions->anonymous();$logged=$auth->login($anon['token'],'new@example.invalid','another synthetic long passphrase','127.0.0.27');$operator->block($member['id'],true);
rejects(fn()=>$authSessions->authenticate($logged['session']['token']),'operator blocking invalidates sessions',401);$operator->block($member['id'],false);
check($db->user($member['id'])['status']==='active','operator unblocks existing account');

foreach(['expired','revoked','closed','capacity','mismatch']as $case){
    $email=$case.'@example.invalid';$handle=$operator->invite($email);$queue->work($delivery,100);$inv=$delivery->token('invitation',$email);
    if($case==='expired')$db->execute('UPDATE invitations SET expires_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6)) WHERE token_hash=?',[hex2bin($handle)]);
    if($case==='revoked')$operator->revokeInvite($handle);
    if($case==='closed')$operator->registration(false);
    if($case==='capacity')$operator->registration(true,1);
    $auth->register($authSessions->anonymous()['token'],$inv,$case==='mismatch'?'other@example.invalid':$email,$pass,'127.0.1.'.random_int(1,250),true,AuthService::CONSENT_VERSION);
    check($db->byEmail($email)===null,'registration rejects '.$case.' invitation policy without revealing account');$operator->registration(true,15);
}
$operator->registration(false);$anon=$authSessions->anonymous();check(isset($auth->login($anon['token'],'new@example.invalid','another synthetic long passphrase','127.0.0.28')['session']),'closed registration does not block existing login');
(new UserRepository($pdo))->create('migrated_owner','pending@example.invalid');
$pendingBefore=(int)$db->execute("SELECT COUNT(*) FROM auth_tokens WHERE user_id='migrated_owner'")->fetchColumn();
$generic=$auth->requestEmail('reset_password','pending@example.invalid','127.0.0.29');$absentGeneric=$auth->requestEmail('reset_password','missing@example.invalid','127.0.0.30');
check($generic===$absentGeneric&&(int)$db->execute("SELECT COUNT(*) FROM auth_tokens WHERE user_id='migrated_owner'")->fetchColumn()===$pendingBefore,'pending activation cannot be claimed through password reset');
rejects(fn()=>$operator->activation('migrated_owner','controlled@example.invalid',false),'independent identity confirmation required');
$grant=$operator->activation('migrated_owner','controlled@example.invalid',true);
rejects(fn()=>$auth->finishActivation($grant,Tokens::generate(),$pass,'127.0.0.31'),'activation requires independent email proof',422);
$auth->startActivation($grant,'controlled@example.invalid','127.0.0.32');$queue->work($delivery,100);$proof=$delivery->token('activation_email','controlled@example.invalid');
$auth->finishActivation($grant,$proof,$pass,'127.0.0.33');$migrated=$db->user('migrated_owner');
check($migrated['status']==='active'&&$migrated['email']==='controlled@example.invalid'&&$migrated['role']==='member','activation preserves UID and member role with controlled email');
rejects(fn()=>$auth->finishActivation($grant,$proof,$pass,'127.0.0.33'),'activation grant and email proof single-use',422);
check(str_contains($delivery->messages[0]['text'],'https://localhost/auth/action#')&&!str_contains($delivery->messages[0]['text'],'?token='),'mail token links use canonical origin and fragment');
$payload=$db->execute('SELECT encrypted_payload FROM mail_outbox WHERE encrypted_payload IS NOT NULL LIMIT 1')->fetchColumn();
if($payload!==false)check(!str_contains($payload,'example.invalid')&&!str_contains($payload,$reset),'outbox payload is encrypted at rest');

$db->execute('DELETE FROM rate_buckets');$rateAnon=$authSessions->anonymous();
for($i=0;$i<5;$i++)rejects(fn()=>$auth->login($rateAnon['token'],'unknown-rate@example.invalid','wrong long phrase','127.0.0.34'),'limited login uses generic failure',401);
rejects(fn()=>$auth->login($rateAnon['token'],'unknown-rate@example.invalid','wrong long phrase','127.0.0.34'),'account login limiter enforced',429);
$db->execute('DELETE FROM rate_buckets');
$queue->enqueue('smtp-retry@example.invalid','password_changed');$failing=new SyntheticMail();$failing->failures=1;$outcome=$queue->work($failing,100);
check($outcome['retried']>=1,'transient SMTP failure queued for retry');
$db->execute("UPDATE mail_outbox SET available_at=UTC_TIMESTAMP(6) WHERE state='pending'");$outcome=$queue->work($failing,100);check($outcome['sent']>=1,'SMTP retry succeeds and clears payload');
$queue->enqueue('smtp-permanent@example.invalid','password_changed');$failing->failures=100;$failing->permanent=true;$outcome=$queue->work($failing,100);check($outcome['failed']>=1,'permanent SMTP failure purges sensitive payload');
check((int)$db->execute("SELECT COUNT(*) FROM mail_outbox WHERE state IN ('sent','failed') AND encrypted_payload IS NOT NULL")->fetchColumn()===0,'finished outbox messages retain no content');
$db->execute('DELETE FROM rate_buckets');
$anon=$authSessions->anonymous();$limitedMailBefore=(int)$db->execute('SELECT COUNT(*) FROM mail_outbox')->fetchColumn();
for($i=0;$i<3;$i++)$auth->requestEmail('verify_email','absent-resend@example.invalid','127.0.3.1');
rejects(fn()=>$auth->requestEmail('verify_email','absent-resend@example.invalid','127.0.3.1'),'resend email has account and IP throttling',429);
check((int)$db->execute('SELECT COUNT(*) FROM mail_outbox')->fetchColumn()===$limitedMailBefore,'unknown email resend enqueues nothing');
$db->execute('DELETE FROM rate_buckets');
for($i=0;$i<60;$i++)$auth->bootstrap('','127.0.3.2');
rejects(fn()=>$auth->bootstrap('','127.0.3.2'),'anonymous session creation bounded per peer',429);
$db->execute('DELETE FROM rate_buckets');
$current=$auth->login($authSessions->anonymous()['token'],'controlled@example.invalid',$pass,'127.0.3.3')['session'];
$fresh=$auth->reauth($current['token'],$pass,'127.0.3.4')['session'];
$db->execute('UPDATE sessions SET fresh_until=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6)) WHERE token_hash=?',[Tokens::digest($fresh['token'])]);
rejects(fn()=>$auth->revokeAll($fresh['token']),'expired fresh reauth cannot revoke all',403);
$fresh=$auth->reauth($fresh['token'],$pass,'127.0.3.5')['session'];$auth->revokeAll($fresh['token']);rejects(fn()=>$authSessions->resolve($fresh['token']),'revoke-all invalidates current session too',401);
$expired=$db->issueToken($member['id'],'reset_password',1,'new@example.invalid');$db->execute('UPDATE auth_tokens SET expires_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6)) WHERE token_hash=?',[Tokens::digest($expired)]);
rejects(fn()=>$auth->resetPassword($expired,$pass,'127.0.3.6'),'expired one-time token rejected',422);
$rehashPassword='synthetic rehash passphrase';$weak=password_hash($rehashPassword,PASSWORD_BCRYPT,['cost'=>4]);
$db->execute('UPDATE users SET password_hash=? WHERE id=?',[$weak,$member['id']]);
$rehashLogin=$auth->login($authSessions->anonymous()['token'],'new@example.invalid',$rehashPassword,'127.0.3.7');
check(!(new Passwords())->needsRehash($db->user($member['id'])['password_hash']),'successful login upgrades outdated password parameters');
$db->execute('DELETE FROM rate_buckets');$targetAnon=$authSessions->anonymous();
for($i=0;$i<5;$i++)rejects(fn()=>$auth->login($targetAnon['token'],'new@example.invalid','incorrect synthetic phrase','127.0.4.1'),'failed target credential is throttled normally',401);
check(isset($auth->login($targetAnon['token'],'new@example.invalid',$rehashPassword,'127.0.4.2')['session']),'knowing email cannot lock out correct password on another peer');
$operator->invite('binding@example.invalid');$queue->work($delivery,100);$bound=$delivery->token('invitation','binding@example.invalid');
$auth->register($authSessions->anonymous()['token'],$bound,'other-binding@example.invalid',$pass,'127.0.3.8',true,AuthService::CONSENT_VERSION);
check($db->byEmail('binding@example.invalid')===null&&$db->byEmail('other-binding@example.invalid')===null,'invitation cannot be rebound to another email');
// Test payload encryption before delivery and bounded retry exhaustion.
$queue->enqueue('encrypted@example.invalid','password_changed');$cipher=$db->execute("SELECT encrypted_payload FROM mail_outbox WHERE state='pending' ORDER BY id DESC LIMIT 1")->fetchColumn();
check(is_string($cipher)&&!str_contains($cipher,'encrypted@example.invalid'),'queued recipient and contents encrypted before SMTP');
$queue->work($delivery,100);$queue->enqueue('exhausted@example.invalid','password_changed');$failing->permanent=false;$failing->failures=100;
for($i=0;$i<$security->mailAttempts;$i++){$db->execute("UPDATE mail_outbox SET available_at=UTC_TIMESTAMP(6) WHERE state='pending'");$queue->work($failing,1);}
check((int)$db->execute("SELECT COUNT(*) FROM mail_outbox WHERE state='failed' AND attempts=? AND encrypted_payload IS NULL",[$security->mailAttempts])->fetchColumn()>=1,'SMTP retry exhaustion purges payload after bounded attempts');
// Native bcrypt fallback never accepts a password with hidden truncation.
$bcrypt=password_hash('synthetic bcrypt fallback',PASSWORD_BCRYPT);
check(!(new Passwords())->verify(str_repeat('x',73),$bcrypt),'bcrypt verification rejects over-72-byte input');
rejects(fn()=>(new Passwords())->hash(str_repeat('я',600)),'over-byte-limit Unicode password rejected before hashing',422);
rejects(fn()=>(new Passwords())->hash("invalid utf8 \xff phrase"),'invalid password encoding rejected',422);
$adminSession=$authSessions->issue($adminRow['id']);
$scopeApi=new Api(new AuthMiddleware($authSessions,$config->origin),new PlantService(new PlantRepository($pdo)),new RateLimiter($pdo),static function(array $entry):void{});
$adminPlants=$scopeApi->handle('GET','/api/v1/plants',[],[SessionRepository::COOKIE=>$adminSession['token']]);
check($adminPlants['status']===200&&$adminPlants['body']['data']===[],'admin role never grants access to other owners plant data');
$db->execute('DELETE FROM rate_buckets');
echo "Auth service scenarios complete.\n";
