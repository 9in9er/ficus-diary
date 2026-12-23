<?php
declare(strict_types=1);
// Shared SQL HTTP entry. Deploy only the separate next-public webroot with private server configuration.
if (!in_array(PHP_SAPI,['cli-server','fpm-fcgi','cgi-fcgi','apache2handler'],true)) { http_response_code(404); exit; }
ini_set('display_errors','0');ini_set('log_errors','0');
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if($_SERVER['REQUEST_METHOD']==='GET'&&in_array($path,['/auth/action','/dev/auth-action.js'],true)){
    header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    header('Content-Type: '.($path==='/auth/action'?'text/html; charset=utf-8':'text/javascript; charset=utf-8'));
    readfile(__DIR__.'/dev'.($path==='/auth/action'?'/auth-action.html':'/auth-action.js'));exit;
}
try {
    $factory=require __DIR__.'/next-bootstrap.php';
    $app=$factory(\Ficus\Next\Config::environment());
    $limit=is_string($path)&&\Ficus\Next\PhotoApi::isBinaryUpload($_SERVER['REQUEST_METHOD'],$path)?\Ficus\LocalFiles::MAX_BYTES:262144;
    $body=file_get_contents('php://input',false,null,0,$limit+1);
    $result=$app->handle($_SERVER['REQUEST_METHOD'],parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),getallheaders(),$_COOKIE,$_GET,$body,$_SERVER['REMOTE_ADDR']);
    \Ficus\Next\ResponseEmitter::send($result);
} catch (Throwable) {
    if(headers_sent())exit;
    http_response_code(503);header('Content-Type: application/json');header('Cache-Control: no-store');
    $requestId=bin2hex(random_bytes(16));header('X-Request-ID: '.$requestId);
    echo json_encode(['error'=>['code'=>'service_unavailable','message'=>'Service temporarily unavailable'],'requestId'=>$requestId],JSON_THROW_ON_ERROR);
}
