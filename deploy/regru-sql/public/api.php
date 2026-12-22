<?php
declare(strict_types=1);
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');
umask(0077);
try{
    $private=dirname(__DIR__).'/private';
    $config=require $private.'/config.php';
    if(!is_array($config)||!in_array($config['FICUS_SQL_READ_ONLY']??null,['0','1'],true))throw new RuntimeException('Invalid config');
    foreach($config as $key=>$value){
        if(!is_string($key)||!preg_match('/^FICUS_[A-Z0-9_]+$/D',$key)||!is_string($value)||!putenv($key.'='.$value))
            throw new RuntimeException('Invalid config');
    }
    putenv('FICUS_PUBLIC_ROOT='.__DIR__);
    require $private.'/php/next-http.php';
}catch(Throwable){
    if(headers_sent())exit;
    http_response_code(503);header('Content-Type: application/json');header('Cache-Control: no-store');
    echo '{"error":{"code":"service_unavailable","message":"Service temporarily unavailable"}}';
}
