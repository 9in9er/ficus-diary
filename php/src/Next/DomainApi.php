<?php
declare(strict_types=1);
namespace Ficus\Next;
final class DomainApi
{
    public function __construct(private AuthMiddleware $auth,private SessionRepository $sessions,private RateLimiter $rates,private AuthConfig $security,private PlantDomainService $plants,private CollectionService $collection,private NoteService $notes,private SettingsService $settings,private ?DomainConfig $policy=null,private ?CareService $care=null,private ?CareHistory $history=null,private ?BulkCare $bulk=null,private ?CareDashboard $dashboard=null,private ?CareStatistics $statistics=null,private ?FinancialStatistics $financial=null) {}
    public function handles(string $path):bool{return in_array($path,['/api/v1/care','/api/v1/care/bulk','/api/v1/care/history','/api/v1/care/statistics'],true)||$path==='/api/v1/settings'||str_starts_with($path,'/api/v1/plants');}
    public function dispatch(string $method,string $path,array $headers,array $cookies,array $query,string $body):array
    {
        $user=$this->auth->authorize($method,$headers,$cookies);$owner=$user['id'];$sid=$cookies[SessionRepository::COOKIE];
        $read=$method==='GET';$this->rates->consume($this->security->bucket(($read?'domain-read:':'domain-write:').$owner),$read?($this->policy?->readPerMinute??120):($this->policy?->writePerMinute??60),60);
        if($read){
            if($body!=='')throw new HttpError(400,'unexpected_body');
            if($path==='/api/v1/care/statistics'&&$this->statistics)return ['data'=>$this->statistics->get($owner,$query)];
            if($this->statistics&&preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/statistics$~D',$path,$m)){if(isset($query['plantId']))throw new HttpError(422,'invalid_query');return ['data'=>$this->statistics->get($owner,[...$query,'plantId'=>$m[1]])];}
            if($path==='/api/v1/care'&&$this->dashboard)return ['data'=>$this->dashboard->get($owner,$query)];
            if($path==='/api/v1/care/history'&&$this->history)return ['data'=>$this->history->page($owner,$query)];
            if($path==='/api/v1/plants')return ['data'=>$this->collection->list($owner,$query)];
            if($path==='/api/v1/plants/quota'){PlantFields::keys($query,[]);return ['data'=>$this->plants->usage($owner)];}
            if($path==='/api/v1/plants/sales-summary'){if($this->financial)return ['data'=>$this->financial->get($owner,$query)];PlantFields::keys($query,[]);return ['data'=>$this->plants->sales($owner)];}
            if($path==='/api/v1/settings'){PlantFields::keys($query,[]);$data=$this->settings->get($owner);$data['preferences']=(object)$data['preferences'];return ['data'=>$data];}
            if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})(/notes)?$~D',$path,$m)){
                if(empty($m[2])){PlantFields::keys($query,[]);return ['data'=>$this->plants->get($owner,$m[1])];}
                PlantFields::keys($query,['limit','offset']);foreach($query as $value)if(!is_string($value)||!ctype_digit($value))throw new HttpError(422,'invalid_page');
                return ['data'=>$this->notes->list($owner,$m[1],(int)($query['limit']??50),(int)($query['offset']??0))];
            }
            throw new HttpError(404,'not_found');
        }
        PlantFields::keys($query,[]);
        if(strtolower(explode(';',$headers['content-type']??'')[0])!=='application/json')throw new HttpError(415,'json_required');
        try{$object=json_decode($body,false,32,JSON_THROW_ON_ERROR);$input=json_decode($body,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpError(400,'invalid_json');}
        if(!$object instanceof \stdClass)throw new HttpError(400,'invalid_json');
        if($path==='/api/v1/settings'&&property_exists($object,'preferences')&&!$object->preferences instanceof \stdClass)throw new HttpError(422,'invalid_preferences');
        $key=$headers['idempotency-key']??'';if(!is_string($key))throw new HttpError(422,'idempotency_key_required');
        $revision=null;if(isset($headers['if-match'])){
            $raw=$headers['if-match'];if(!is_string($raw))throw new HttpError(422,'invalid_revision');
            if(str_starts_with($raw,'"')&&str_ends_with($raw,'"'))$raw=substr($raw,1,-1);
            if(!preg_match('/^(0|[1-9][0-9]{0,15})$/D',$raw))throw new HttpError(422,'invalid_revision');$revision=(int)$raw;
        }
        $route=$method.' '.$path;
        if($method==='POST'&&$path==='/api/v1/care/bulk'&&$this->bulk)return $this->bulk->run($sid,$input);
        if($method==='POST'&&$this->care&&preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/care$~D',$path,$m))return $this->care->mutate($sid,$route,$key,$m[1],$input,$revision);
        if($method==='PATCH'&&$path==='/api/v1/settings')return $this->settings->patch($sid,$route,$key,$input,$revision);
        if($method==='POST'&&$path==='/api/v1/plants')return $this->plants->mutate($sid,$route,$key,'create',null,$input,null);
        if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/notes(?:/([^/]+))?$~D',$path,$m)){
            $note=isset($m[2])?rawurldecode($m[2]):null;$action=$method==='POST'&&$note===null?'add':($method==='PATCH'&&$note!==null?'edit':($method==='DELETE'&&$note!==null?'delete':null));
            if($action===null)throw new HttpError(404,'not_found');return $this->notes->mutate($sid,$route,$key,$action,$m[1],$note,$input,$revision);
        }
        if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})(?:/(acquire|sale|trash|restore))?$~D',$path,$m)){
            $tail=$m[2]??'';$action=match(true){$method==='PATCH'&&$tail===''=>'patch',$method==='DELETE'&&$tail===''=>'delete',$method==='DELETE'&&$tail==='sale'=>'cancel-sale',$method==='POST'&&in_array($tail,['acquire','sale','trash','restore'],true)=>$tail,default=>null};
            if($action!==null)return $this->plants->mutate($sid,$route,$key,$action,$m[1],$input,$revision);
        }
        throw new HttpError(404,'not_found');
    }
}
