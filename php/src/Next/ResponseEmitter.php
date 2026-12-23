<?php
declare(strict_types=1);
namespace Ficus\Next;

final class ResponseEmitter
{
    public static function send(array $response):void
    {
        $stream=$response['stream']??null;$previous=ignore_user_abort(true);
        $guard=$response['guard']??null;
        try{
            if($guard!==null){
                ini_set('zlib.output_compression','0');
                while(ob_get_level()>0&&ob_end_clean()){}
            }
            http_response_code($response['status']);foreach($response['headers'] as $name=>$value)header($name.': '.$value);
            if(is_resource($stream)){
                $nextCheck=microtime(true)+1;
                while(!feof($stream)&&!connection_aborted()){
                    if($guard!==null&&microtime(true)>=$nextCheck){
                        try{$guard();}catch(\Throwable){break;}
                        $nextCheck=microtime(true)+1;
                    }
                    $chunk=fread($stream,65536);if($chunk===false)break;echo $chunk;flush();
                }
            }elseif($response['status']!==304) echo json_encode($response['body'],JSON_THROW_ON_ERROR);
        }finally{
            if(is_resource($stream))fclose($stream);
            try{if(isset($response['release']))($response['release'])();}catch(\Throwable){}
            ignore_user_abort((bool)$previous);
        }
    }
}
