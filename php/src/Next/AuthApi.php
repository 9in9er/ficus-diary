<?php
declare(strict_types=1);
namespace Ficus\Next;

final class AuthApi
{
    public function __construct(private AuthService $service,private Config $config,private ?AuthConfig $security=null,private ?AdminApi $admin=null) {}
    public function handles(string $path): bool { return $path===AdminApi::PATH||str_starts_with($path,'/api/v1/auth/')||str_starts_with($path,'/api/v1/account'); }
    public function dispatch(string $method,string $path,array $headers,array $cookies,string $body,string $ip): array
    {
        $start=hrtime(true);
        try{return $this->execute($method,$path,$headers,$cookies,$body,$ip);}
        finally{
            // Pad public account-dependent workflows to a shared budget; calibrate
            // above measured hashing/persistence cost on the target hosting.
            if($method==='POST'&&in_array($path,['/api/v1/auth/login','/api/v1/auth/register','/api/v1/auth/email/resend','/api/v1/auth/password/forgot'],true)){
                $remaining=(($this->security?->publicMinMs??600)+random_int(0,30))*1000-(int)((hrtime(true)-$start)/1000);
                if($remaining>0)usleep($remaining);
            }
        }
    }
    private function execute(string $method,string $path,array $headers,array $cookies,string $body,string $ip): array
    {
        $sid=$cookies[SessionRepository::COOKIE]??'';if(!is_string($sid))throw new HttpError(401,'unauthorized');
        if($path===AdminApi::PATH&&$this->admin){
            if($method==='POST'){
                $this->service->guard($sid,$headers);
                if(strtolower(explode(';',$headers['content-type']??'')[0])!=='application/json')throw new HttpError(415,'json_required');
            }
            return ['data'=>$this->admin->dispatch($sid,$method,$body)];
        }
        if($method==='GET'&&$path==='/api/v1/auth/session'){
            $reply=$this->service->bootstrap($sid,$ip);
            if($this->service->deletionEnabled())$reply['data']['accountDeletionEnabled']=true;
            return $this->result($reply);
        }
        if($method==='GET'&&$path==='/api/v1/account')return ['data'=>$this->service->account($sid)];
        if($method==='GET'&&$path==='/api/v1/account/sessions')return ['data'=>$this->service->sessions($sid)];
        $routes=[
            'POST /api/v1/auth/login'=>['email','password'], 'POST /api/v1/auth/register'=>['invitationToken','email','password','consentAccepted','consentVersion'],
            'POST /api/v1/auth/email/verify'=>['token'], 'POST /api/v1/auth/email/resend'=>['email'],
            'POST /api/v1/auth/password/forgot'=>['email'], 'POST /api/v1/auth/password/reset'=>['token','newPassword'],
            'POST /api/v1/auth/reauth'=>['password'], 'POST /api/v1/auth/logout'=>[],
            'POST /api/v1/auth/activation/start'=>['grant','email'], 'POST /api/v1/auth/activation/finish'=>['grant','emailToken','newPassword'],
            'PATCH /api/v1/account/password'=>['currentPassword','newPassword'], 'POST /api/v1/account/email-change'=>['newEmail'],
            'POST /api/v1/auth/email-change/confirm'=>['token'], 'POST /api/v1/account/sessions/revoke-all'=>[],
            'POST /api/v1/auth/reauth/account-deletion'=>['password'], 'POST /api/v1/account/deletion'=>['proof'],
        ];
        $key=$method.' '.$path;$delete=$method==='DELETE'&&preg_match('~^/api/v1/account/sessions/([0-9a-f]{32})$~D',$path,$matches);
        if(!$delete&&!isset($routes[$key]))throw new HttpError(404,'not_found');
        if(strtolower(explode(';',$headers['content-type']??'')[0])!=='application/json')throw new HttpError(415,'json_required');
        try{$input=json_decode($body,false,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpError(400,'invalid_json');}
        if(!$input instanceof \stdClass)throw new HttpError(400,'invalid_json');$input=(array)$input;
        $fields=$delete?[]:$routes[$key];
        if(array_diff(array_keys($input),$fields)||array_diff($fields,array_keys($input)))throw new HttpError(422,'invalid_fields');
        foreach($input as $field=>$value){
            if($field==='consentAccepted' && is_bool($value))continue;
            if(!is_string($value)||strlen($value)>2048)throw new HttpError(422,'invalid_fields');
        }
        // Expired logout may clear its cookie, but can never alter an active session without CSRF.
        if($path==='/api/v1/auth/logout'){
            if(($headers['origin']??'')!==$this->config->origin)throw new HttpError(403,'csrf_rejected');
            try{$this->service->guard($sid,$headers);}catch(HttpError $e){if($e->status!==401)throw $e;}
            $this->service->logout($sid);return ['data'=>['loggedOut'=>true],'cookie'=>$this->cookie('',0)];
        }
        $this->service->guard($sid,$headers);
        if($delete){$data=$this->service->revokeSession($sid,$matches[1]);return ['data'=>$data,'cookie'=>$data['current']?$this->cookie('',0):null];}
        $reply=match($path){
            '/api/v1/auth/login'=>$this->service->login($sid,$input['email'],$input['password'],$ip),
            '/api/v1/auth/register'=>['data'=>$this->service->register($sid,$input['invitationToken'],$input['email'],$input['password'],$ip,$input['consentAccepted'],$input['consentVersion']),'status'=>202],
            '/api/v1/auth/email/verify'=>['data'=>$this->service->verifyEmail($input['token'],$ip)],
            '/api/v1/auth/email/resend'=>['data'=>$this->service->requestEmail('verify_email',$input['email'],$ip),'status'=>202],
            '/api/v1/auth/password/forgot'=>['data'=>$this->service->requestEmail('reset_password',$input['email'],$ip),'status'=>202],
            '/api/v1/auth/password/reset'=>['data'=>$this->service->resetPassword($input['token'],$input['newPassword'],$ip)],
            '/api/v1/auth/reauth'=>$this->service->reauth($sid,$input['password'],$ip),
            '/api/v1/auth/reauth/account-deletion'=>$this->service->reauth($sid,$input['password'],$ip,true),
            '/api/v1/account/deletion'=>['data'=>$this->service->deleteAccount($sid,$input['proof']),'status'=>202,'cookie'=>$this->cookie('',0)],
            '/api/v1/auth/activation/start'=>['data'=>$this->service->startActivation($input['grant'],$input['email'],$ip),'status'=>202],
            '/api/v1/auth/activation/finish'=>['data'=>$this->service->finishActivation($input['grant'],$input['emailToken'],$input['newPassword'],$ip)],
            '/api/v1/account/password'=>['data'=>$this->service->changePassword($sid,$input['currentPassword'],$input['newPassword'],$ip),'cookie'=>$this->cookie('',0)],
            '/api/v1/account/email-change'=>['data'=>$this->service->changeEmail($sid,$input['newEmail'],$ip),'status'=>202],
            '/api/v1/auth/email-change/confirm'=>['data'=>$this->service->confirmEmailChange($input['token'],$ip)],
            '/api/v1/account/sessions/revoke-all'=>['data'=>$this->service->revokeAll($sid),'cookie'=>$this->cookie('',0)],
        };
        return $this->result($reply);
    }
    private function result(array $reply): array
    {
        if(isset($reply['session'])){
            $session=$reply['session'];
            $expires=(new \DateTimeImmutable($session['expiresAt'],new \DateTimeZone('UTC')))->getTimestamp();
            $reply['cookie']=$this->cookie($session['token'],$expires);
        }
        unset($reply['session']);return $reply;
    }
    private function cookie(string $token,int $expires): string
    {
        return SessionRepository::COOKIE.'='.$token.'; Path=/; Expires='.gmdate('D, d M Y H:i:s',$expires).' GMT; Secure; HttpOnly; SameSite=Lax';
    }
}
