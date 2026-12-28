<?php
declare(strict_types=1);
namespace Ficus\Next;

final readonly class AdminApi
{
    public const PATH='/api/v1/admin';
    private const QUOTAS=['plant-limit','upload-hourly','upload-daily','parallel-uploads'];
    private const FIELDS=[
        'registration'=>['state','limit'], 'invite'=>['email','hours'], 'reissue'=>['handle','hours'],
        'revoke'=>['handle'], 'usage'=>['id'], 'block'=>['id'], 'unblock'=>['id'],
        'sessions'=>['id'], 'quotas'=>['id',...self::QUOTAS],
    ];

    public function __construct(private AuthRepository $db,private SessionRepository $sessions,
        private Config $config,private AuthConfig $security,private \Closure $storage) {}

    public function dispatch(string $sid,string $method,string $body): array
    {
        $actor=$this->sessions->authenticate($sid);
        if($actor['role']!=='admin')throw new HttpError(403,'forbidden');
        (new RateLimiter($this->db->pdo))->consume($this->security->bucket('admin:'.$actor['user_id']),120,60);
        $check=function()use($sid,$actor):void{
            $user=$this->db->user($actor['user_id'],true);
            if(!$user||$user['role']!=='admin')throw new HttpError(403,'forbidden');
            $this->sessions->resolve($sid,false,true);
        };
        $admin=new AuthAdmin($this->db,new MailQueue($this->db,$this->config,$this->security),$this->config,$this->security,$check);
        if($method==='GET'&&$body==='')return $this->overview($admin);
        if($method!=='POST')throw new HttpError(404,'not_found');

        try{$input=json_decode($body,false,4,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpError(400,'invalid_json');}
        if(!$input instanceof \stdClass)throw new HttpError(422,'invalid_fields');
        $data=(array)$input;
        foreach($data as $value)if(!is_string($value)||strlen($value)>254)throw new HttpError(422,'invalid_fields');
        $action=$data['action']??'';
        $fields=self::FIELDS[$action]??null;
        if(!$fields||array_diff([...$fields,'action'],array_keys($data))||count($data)!==count($fields)+1)throw new HttpError(422,'invalid_fields');
        $id=isset($data['id'])?Validation::id($data['id']):null;
        if(isset($data['handle'])&&!Tokens::valid($data['handle']))throw new HttpError(422,'invalid_fields');
        if($id===$actor['user_id']&&in_array($action,['block','sessions'],true))throw new HttpError(409,'own_account');
        if($action==='usage'){
            $report=(new AccountUsage($this->db,$this->config,($this->storage)()))->report($id);
            return ['bytes'=>$report['usage']['photo_bytes'],'missing'=>$report['usage']['unavailable_photo_files']];
        }

        try{
            switch($action){
                case 'registration':
                    if(!in_array($data['state'],['open','closed'],true))throw new HttpError(422,'invalid_fields');
                    $admin->registration($data['state']==='open',self::positive($data['limit']));
                    break;
                case 'invite':
                case 'reissue':
                    $hours=self::positive($data['hours']);
                    if($hours>168)throw new HttpError(422,'invalid_fields');
                    $link=$action==='invite'?$admin->invite($data['email'],$hours*3600,true)
                        :$admin->reissueInvite($data['handle'],$hours*3600,true);
                    return ['link'=>$link];
                case 'revoke': $admin->revokeInvite($data['handle']);break;
                case 'block':
                case 'unblock': $admin->block($id,$action==='block');break;
                case 'sessions': $admin->revokeSessions($id);break;
                case 'quotas':
                    $changes=[];
                    foreach(self::QUOTAS as $field)$changes[$field]=$data[$field]===''?null:self::positive($data[$field]);
                    $admin->quotas($id,$changes);
                    break;
            }
        }catch(\InvalidArgumentException){throw new HttpError(422,'invalid_fields');}
        return ['saved'=>true];
    }

    private static function positive(string $value): int
    {
        if(!preg_match('/^[1-9][0-9]{0,9}$/D',$value))throw new HttpError(422,'invalid_fields');
        return (int)$value;
    }

    private function overview(AuthAdmin $admin): array
    {
        $policy=$this->db->execute("SELECT registration_open,beta_limit,
            (SELECT COUNT(*) FROM users WHERE status<>'deleting') AS size FROM auth_policy WHERE id=1")->fetch();
        $users=$this->db->execute("SELECT u.id,u.email,u.status,u.role,u.created_at,u.email_verified_at,
            COALESCE(u.plant_limit_override,?) AS plant_limit,q.upload_hourly,q.upload_daily,q.parallel_uploads,
            (SELECT COUNT(*) FROM plants p WHERE p.user_id=u.id AND p.publication_state='published' AND p.is_wishlisted=0) AS plants,
            (SELECT COUNT(*) FROM plants p WHERE p.user_id=u.id AND p.draft_finalized_at IS NULL) AS used
            FROM users u LEFT JOIN user_quotas q ON q.user_id=u.id ORDER BY u.created_at DESC,u.id",[$this->config->plantLimit])->fetchAll();
        foreach($users as &$user){
            $user['created_at']=AuthRepository::iso($user['created_at']);
            $user['verified']=$user['email_verified_at']!==null;
            unset($user['email_verified_at']);
        }
        return ['open'=>(bool)$policy['registration_open'],'limit'=>(int)$policy['beta_limit'],'size'=>(int)$policy['size'],
            'users'=>$users,'invitations'=>$admin->invitations()];
    }
}
