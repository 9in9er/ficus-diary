<?php
declare(strict_types=1);
namespace Ficus\Next;

/** SQL HTTP adapter. Production Firebase routing is independent. */
final class PhotoApi
{
    public function __construct(private AuthMiddleware $auth,private SessionRepository $sessions,private RateLimiter $rates,private AuthConfig $security,private PhotoTickets $tickets,private PhotoDrafts $drafts,private PhotoReferences $references,private PhotoReads $reads,private \Closure $files,private ?DomainConfig $policy=null) {}
    public function handles(string $path):bool
    {
        return in_array($path,['/api/v1/photo-files','/api/v1/photo-links','/api/v1/photo-drafts','/api/v1/plants/external-photo'],true)
            ||str_starts_with($path,'/api/v1/photo-drafts/')||preg_match('~^/api/v1/plants/[^/]+/(?:photo|photo-uploads)(?:/.*)?$~D',$path)===1;
    }
    public function allowed(string $path):array
    {
        if($path==='/api/v1/photo-files')return ['GET','PUT'];
        if(in_array($path,['/api/v1/photo-drafts','/api/v1/photo-links','/api/v1/plants/external-photo'],true))return ['POST'];
        if(preg_match('~^/api/v1/photo-drafts/[A-Za-z0-9_-]{1,128}$~D',$path))return ['GET','DELETE'];
        if(preg_match('~^/api/v1/plants/[A-Za-z0-9_-]{1,128}/photo$~D',$path))return ['GET','PUT','DELETE'];
        if(preg_match('~^/api/v1/(?:plants|photo-drafts)/[A-Za-z0-9_-]{1,128}/photo-uploads$~D',$path)
            ||preg_match('~^/api/v1/plants/[A-Za-z0-9_-]{1,128}/photo-uploads/[a-f0-9-]{36}/(?:prepare|commit)$~D',$path))return ['POST'];
        return [];
    }
    public function dispatch(string $method,string $path,array $headers,array $cookies,array $query,string $body):array
    {
        $user=$this->auth->authorize($method,$headers,$cookies);$sid=$cookies[SessionRepository::COOKIE];
        $read=$method==='GET'||$path==='/api/v1/photo-links';
        // The image stream fan-out is independent of collection reads and link issuance.
        // All buckets remain authenticated, owner-bound and bounded.
        if($method==='GET'&&$path==='/api/v1/photo-files'){
            $bucket='photo-file-read:';$limit=$this->policy?->photoFilesPerMinute??600;
        }elseif($path==='/api/v1/photo-links'&&$method==='POST'){
            $bucket='photo-link-read:';$limit=$this->policy?->readPerMinute??120;
        }else{
            $bucket=$read?'domain-read:':'domain-write:';$limit=$read?($this->policy?->readPerMinute??120):($this->policy?->writePerMinute??60);
        }
        $this->rates->consume($this->security->bucket($bucket.$user['id']),$limit,60);
        $allowed=$this->allowed($path);if(!$allowed)throw new HttpError(404,'not_found');if(!in_array($method,$allowed,true))throw new HttpError(405,'method_not_allowed');
        if(isset($headers['x-http-method-override']))throw new HttpError(422,'method_override_not_supported');
        if($path==='/api/v1/photo-files'){
            if(!in_array($method,['GET','PUT'],true))throw new HttpError(405,'method_not_allowed');
            PlantFields::keys($query,['token']);if(!is_string($query['token']??null))throw new HttpError(403,'invalid_photo_capability');
            if($method==='GET'){
                if($body!=='')throw new HttpError(400,'unexpected_body');
                if(isset($headers['range']))throw new HttpError(416,'range_not_supported');
                return $this->reads->open($sid,$query['token'],($this->files)(),fn()=>$this->rates->consume(
                    $this->security->bucket('photo-original-read:'.$user['id']),$this->policy?->readPerMinute??120,60));
            }
            if(strtolower(trim(explode(';',$headers['content-type']??'')[0]))!=='image/webp')throw new HttpError(415,'webp_required');
            if(isset($headers['content-encoding']))throw new HttpError(415,'content_encoding_not_supported');
            if(strlen($body)>\Ficus\LocalFiles::MAX_BYTES)throw new HttpError(413,'request_too_large');
            if(isset($headers['content-length'])){
                if(!is_string($headers['content-length'])||!ctype_digit($headers['content-length']))throw new HttpError(400,'invalid_content_length');
                if((float)$headers['content-length']>\Ficus\LocalFiles::MAX_BYTES)throw new HttpError(413,'request_too_large');
                if((int)$headers['content-length']!==strlen($body))throw new HttpError(400,'invalid_content_length');
            }
            return $this->tickets->upload($sid,$query['token'],$body,($this->files)());
        }
        if($method==='GET'){
            if($body!=='')throw new HttpError(400,'unexpected_body');
            if(preg_match('~^/api/v1/photo-drafts/([A-Za-z0-9_-]{1,128})$~D',$path,$m)){PlantFields::keys($query,[]);return ['data'=>$this->drafts->get($sid,$m[1])];}
            if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/photo$~D',$path,$m)){
                PlantFields::keys($query,['variant','photoGeneration']);
                if(!is_string($query['variant']??'original'))throw new HttpError(422,'invalid_photo_read');
                return $this->reads->signed($sid,$m[1],$query['variant']??'original',$this->number($query['photoGeneration']??null));
            }
            throw new HttpError(405,'method_not_allowed');
        }
        if(!in_array($method,['POST','PUT','DELETE'],true))throw new HttpError(405,'method_not_allowed');
        PlantFields::keys($query,[]);
        if(strtolower(trim(explode(';',$headers['content-type']??'')[0]))!=='application/json')throw new HttpError(415,'json_required');
        try{$object=json_decode($body,false,32,JSON_THROW_ON_ERROR);$input=json_decode($body,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpError(400,'invalid_json');}
        if(!$object instanceof \stdClass)throw new HttpError(400,'invalid_json');
        if($path==='/api/v1/photo-links'&&$method==='POST'){PlantFields::keys($input,['items']);if(!is_array($input['items']??null))throw new HttpError(422,'invalid_photo_batch');return $this->reads->batch($sid,$input['items']);}
        $key=$headers['idempotency-key']??'';if(!is_string($key))throw new HttpError(422,'idempotency_key_required');
        $revision=isset($headers['if-match'])?$this->number($headers['if-match'],true):null;
        if($path==='/api/v1/photo-drafts'&&$method==='POST')return $this->drafts->create($sid,$key,$input);
        if($path==='/api/v1/plants/external-photo'&&$method==='POST'){
            PlantFields::keys($input,['plant','photo']);if(!isset($object->plant)||!$object->plant instanceof \stdClass)throw new HttpError(422,'invalid_fields');
            return $this->references->create($sid,$key,$input['plant'],$input['photo']??null);
        }
        if(preg_match('~^/api/v1/photo-drafts/([A-Za-z0-9_-]{1,128})$~D',$path,$m)&&$method==='DELETE'){PlantFields::keys($input,[]);return $this->drafts->cancel($sid,$key,$m[1]);}
        if(preg_match('~^/api/v1/photo-drafts/([A-Za-z0-9_-]{1,128})/photo-uploads$~D',$path,$m)&&$method==='POST')return $this->drafts->ticket($sid,$key,$m[1],$input,$revision);
        if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/photo-uploads$~D',$path,$m)&&$method==='POST')return $this->tickets->issue($sid,$key,$m[1],$input,$revision);
        if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/photo-uploads/([a-f0-9-]{36})/(prepare|commit)$~D',$path,$m)&&$method==='POST'){
            PlantFields::keys($input,[]);
            return $m[3]==='prepare'?$this->tickets->prepare($sid,$m[1],$m[2],($this->files)()):$this->drafts->publish($sid,$key,$m[1],$m[2],$revision,($this->files)());
        }
        if(preg_match('~^/api/v1/plants/([A-Za-z0-9_-]{1,128})/photo$~D',$path,$m)&&in_array($method,['PUT','DELETE'],true)){
            PlantFields::keys($input,$method==='PUT'?['photo','photoGeneration']:['photoGeneration']);$generation=$input['photoGeneration']??null;
            if(!is_int($generation)||$generation<0)throw new HttpError(422,'invalid_photo_generation');
            return $method==='PUT'?$this->references->external($sid,$key,$m[1],$input['photo']??null,$revision,$generation):$this->references->detach($sid,$key,$m[1],$revision,$generation);
        }
        throw new HttpError(405,'method_not_allowed');
    }
    private function number(mixed $value,bool $quoted=false):int
    {
        if(!is_string($value))throw new HttpError(422,'invalid_revision');
        if($quoted&&str_starts_with($value,'"')&&str_ends_with($value,'"'))$value=substr($value,1,-1);
        if(!preg_match('/^(0|[1-9][0-9]{0,15})$/D',$value))throw new HttpError(422,'invalid_revision');return (int)$value;
    }
}
