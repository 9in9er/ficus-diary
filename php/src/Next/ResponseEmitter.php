<?php
declare(strict_types=1);
namespace Ficus\Next;

final class ResponseEmitter
{
    public static function send(array $response):void
    {
        $stream=$response['stream']??null;$previous=ignore_user_abort(true);
        try{
            http_response_code($response['status']);foreach($response['headers'] as $name=>$value)header($name.': '.$value);
            if(is_resource($stream)){
                while(!feof($stream)&&!connection_aborted()){
                    $chunk=fread($stream,65536);if($chunk===false)break;echo $chunk;flush();
                }
            }else echo json_encode($response['body'],JSON_THROW_ON_ERROR);
        }finally{if(is_resource($stream))fclose($stream);ignore_user_abort((bool)$previous);}
    }
}
