<?php
declare(strict_types=1);
namespace Ficus\Next;
final class Api
{
    public function __construct(private AuthMiddleware $auth,private PlantService $plants,private RateLimiter $rates,private \Closure $logger) {}
    /** Pure HTTP adapter; no superglobal access and no production routing registration. */
    public function handle(string $method,string $path,array $headers,array $cookies,array $query=[],string $body=''): array
    {
        $requestId=bin2hex(random_bytes(16));$started=microtime(true);$route='unmatched';
        $responseHeaders=['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store','X-Request-ID'=>$requestId];
        try {
            if (strlen($body)>262144 || strlen($path)>2048) throw new HttpError(413,'request_too_large');
            if (!in_array($path,['/api/v1/session','/api/v1/plants'],true)) throw new HttpError(404,'not_found');
            $route=$path;
            // Authenticate and CSRF-check even unsupported mutation methods.
            $user=$this->auth->authorize($method,array_change_key_case($headers,CASE_LOWER),$cookies);
            $this->rates->consume(Tokens::digest('api-read:'.$user['id']),120,60);
            if ($method!=='GET') throw new HttpError(405,'method_not_allowed');
            if ($body!=='') throw new HttpError(400,'unexpected_body');
            $data=$path==='/api/v1/session'?['user'=>$user]:$this->plants->cards($user['id'],$query);
            $status=200;$payload=['data'=>$data,'meta'=>['requestId'=>$requestId]];
        } catch (HttpError $e) {
            $status=$e->status;$payload=['error'=>['code'=>$e->errorCode,'message'=>'Request could not be completed'],'requestId'=>$requestId];
            if ($status===429) $responseHeaders['Retry-After']='60';
            if ($status===405) $responseHeaders['Allow']='GET';
        } catch (\Throwable) {
            $status=503;$payload=['error'=>['code'=>'service_unavailable','message'=>'Service temporarily unavailable'],'requestId'=>$requestId];
        }
        // Whitelist only: no URL/query/body/cookie/upstream exception ever enters logs.
        try { ($this->logger)(['requestId'=>$requestId,'route'=>$route,'status'=>$status,'durationMs'=>(int)((microtime(true)-$started)*1000)]); } catch (\Throwable) { /* response must not expose logger failure */ }
        return ['status'=>$status,'headers'=>$responseHeaders,'body'=>$payload];
    }
}
