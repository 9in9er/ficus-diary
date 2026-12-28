<?php
declare(strict_types=1);
namespace Ficus\Next;

final readonly class AccountExportApi
{
    public const PATH='/api/v1/account/export';

    public function __construct(private AuthMiddleware $auth,private RateLimiter $rates,private AuthConfig $security,private AccountExport $export) {}

    public function dispatch(string $method,array $headers,array $cookies,array $query,string $body):array
    {
        if($method!=='POST')throw new HttpError(405,'method_not_allowed');
        $user=$this->auth->authorize($method,$headers,$cookies);
        if($query||isset($headers['x-http-method-override']))throw new HttpError(422,'invalid_fields');
        if(strtolower(trim(explode(';',$headers['content-type']??'')[0]))!=='application/json')throw new HttpError(415,'json_required');
        try{$request=json_decode($body,false,8,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpError(400,'invalid_json');}
        if(!$request instanceof \stdClass||array_keys((array)$request)!==['format']||!in_array($request->format,['json','zip'],true))throw new HttpError(422,'invalid_fields');
        $this->rates->consume($this->security->bucket('account-export:'.$user['id']),4,300);
        return $this->export->prepare($cookies[SessionRepository::COOKIE],$user['id'],$request->format==='zip');
    }
}
