<?php
declare(strict_types=1);
namespace Ficus\Next;
final class Api
{
    public function __construct(private AuthMiddleware $auth,private PlantService $plants,private RateLimiter $rates,private \Closure $logger,private ?AuthApi $authApi=null,private ?DomainApi $domainApi=null,private ?PhotoApi $photoApi=null,private ?AccountExportApi $exportApi=null,private bool $readOnly=false) {}
    /** Pure HTTP adapter; no superglobal access and no production routing registration. */
    public function handle(string $method,string $path,array $headers,array $cookies,array $query=[],string $body='',string $peer='127.0.0.1'): array
    {
        $requestId=bin2hex(random_bytes(16));$started=microtime(true);$route='unmatched';$stream=null;
        $responseHeaders=['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store','Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff','X-Request-ID'=>$requestId];
        try {
            $limit=$this->photoApi&&PhotoApi::isBinaryUpload($method,$path)?\Ficus\LocalFiles::MAX_BYTES:262144;
            if (strlen($body)>$limit || strlen($path)>2048) throw new HttpError(413,'request_too_large');
            if($this->readOnly&&$method!=='GET'&&!($method==='POST'&&in_array($path,[
                '/api/v1/auth/login','/api/v1/auth/logout',
                '/api/v1/auth/activation/start','/api/v1/auth/activation/finish',
            ],true)))throw new HttpError(503,'maintenance_read_only');
            if($this->exportApi&&$path===AccountExportApi::PATH){
                $route=AccountExportApi::PATH;
                $reply=$this->exportApi->dispatch($method,array_change_key_case($headers,CASE_LOWER),$cookies,$query,$body);
                $stream=$reply['stream'];$status=200;
                $responseHeaders=array_replace($responseHeaders,$reply['headers'],['Content-Length'=>(string)$reply['length']]);
            } elseif($this->photoApi?->handles($path)){
                $route='/api/v1/photo-domain';$reply=$this->photoApi->dispatch($method,$path,array_change_key_case($headers,CASE_LOWER),$cookies,$query,$body);
                $status=$reply['status']??200;
                if(isset($reply['stream'])){$stream=$reply['stream'];$responseHeaders=array_replace($responseHeaders,$reply['headers'],['Content-Length'=>(string)$reply['length']]);$payload=null;}
                elseif($status===304){$responseHeaders=array_replace($responseHeaders,$reply['headers']);$payload=null;}
                else $payload=['data'=>$reply['data'],'meta'=>['requestId'=>$requestId]];
            } elseif($this->domainApi?->handles($path)){
                $route='/api/v1/plant-domain';$reply=$this->domainApi->dispatch($method,$path,array_change_key_case($headers,CASE_LOWER),$cookies,$query,$body);
                $status=$reply['status']??200;$payload=['data'=>$reply['data'],'meta'=>['requestId'=>$requestId]];
            } elseif($this->authApi?->handles($path)){
                $route='/api/v1/auth-account';
                $reply=$this->authApi->dispatch($method,$path,array_change_key_case($headers,CASE_LOWER),$cookies,$body,$peer);
                if(isset($reply['cookie']))$responseHeaders['Set-Cookie']=$reply['cookie'];
                $status=$reply['status']??200;$payload=['data'=>$reply['data'],'meta'=>['requestId'=>$requestId]];
            } else {
            if (!in_array($path,['/api/v1/session','/api/v1/plants'],true)) throw new HttpError(404,'not_found');
            $route=$path;
            // Authenticate and CSRF-check even unsupported mutation methods.
            $user=$this->auth->authorize($method,array_change_key_case($headers,CASE_LOWER),$cookies);
            $this->rates->consume(Tokens::digest('api-read:'.$user['id']),120,60);
            if ($method!=='GET') throw new HttpError(405,'method_not_allowed');
            if ($body!=='') throw new HttpError(400,'unexpected_body');
            $data=$path==='/api/v1/session'?['user'=>$user]:$this->plants->cards($user['id'],$query);
            $status=200;$payload=['data'=>$data,'meta'=>['requestId'=>$requestId]];
            }
        } catch (HttpError $e) {
            $status=$e->status;$payload=['error'=>['code'=>$e->errorCode,'message'=>'Request could not be completed'],'requestId'=>$requestId];
            if(in_array($e->errorCode,['statistics_budget_exceeded','statistics_response_budget'],true))$payload['error']['message']='Statistics limit reached. Select a smaller period and retry.';
            if($e->errorCode==='collection_period_max_365_days')$payload['error']['message']='Collection care statistics supports periods up to 365 calendar days. Select 30, 90 or 365 days.';
            if($e->errorCode==='collection_actual_care_only')$payload['error']['message']='Collection statistics supports watering and fertilizing activity.';
            if ($status===429&&$e->retryAfter!==null) $responseHeaders['Retry-After']=(string)$e->retryAfter;
            if ($status===405) $responseHeaders['Allow']=$path===AccountExportApi::PATH?'POST':($this->photoApi?->handles($path)?implode(', ',$this->photoApi->allowed($path)):'GET');
        } catch (\Throwable) {
            $status=503;$payload=['error'=>['code'=>'service_unavailable','message'=>'Service temporarily unavailable'],'requestId'=>$requestId];
        }
        // Whitelist only: no URL/query/body/cookie/upstream exception ever enters logs.
        try { ($this->logger)(['requestId'=>$requestId,'route'=>$route,'status'=>$status,'durationMs'=>(int)((microtime(true)-$started)*1000)]); } catch (\Throwable) { /* response must not expose logger failure */ }
        return $stream===null?['status'=>$status,'headers'=>$responseHeaders,'body'=>$payload]:['status'=>$status,'headers'=>$responseHeaders,'stream'=>$stream]+array_intersect_key($reply,['guard'=>true,'release'=>true]);
    }
}
