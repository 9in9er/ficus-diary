<?php
declare(strict_types=1);
// Dedicated loopback development server only. Never copy into public document root.
if (PHP_SAPI!=='cli-server' || !in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)) { http_response_code(404); exit; }
ini_set('display_errors','0');ini_set('log_errors','0');
try {
    $factory=require dirname(__DIR__).'/next-bootstrap.php';
    $app=$factory(\Ficus\Next\Config::environment());
    $body=file_get_contents('php://input',false,null,0,262145);
    $result=$app->handle($_SERVER['REQUEST_METHOD'],parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),getallheaders(),$_COOKIE,$_GET,$body);
    http_response_code($result['status']);foreach ($result['headers'] as $name=>$value) header($name.': '.$value);
    echo json_encode($result['body'],JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);header('Content-Type: application/json');header('Cache-Control: no-store');
    $requestId=bin2hex(random_bytes(16));header('X-Request-ID: '.$requestId);
    echo json_encode(['error'=>['code'=>'service_unavailable','message'=>'Service temporarily unavailable'],'requestId'=>$requestId],JSON_THROW_ON_ERROR);
}
