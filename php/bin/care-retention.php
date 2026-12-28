<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthRepository,Config,Connection,Migrations,CareRetention,CareRetentionPolicy};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $options=[];foreach(array_slice($argv,1)as $arg){if(!preg_match('/^--(owner|all|apply|batch|after)(?:=(.*))?$/D',$arg,$m)||isset($options[$m[1]]))throw new RuntimeException();$options[$m[1]]=$m[2]??true;}
    if(isset($options['owner'])===isset($options['all']))throw new RuntimeException();
    if(isset($options['all'])&&$options['all']!==true)throw new RuntimeException();
    if(isset($options['owner'])&&!is_string($options['owner']))throw new RuntimeException();
    if(isset($options['apply'])&&$options['apply']!==true)throw new RuntimeException();
    $batch=$options['batch']??'100';if(!is_string($batch)||!ctype_digit($batch)||(int)$batch<1||(int)$batch>500)throw new RuntimeException();
    $after=$options['after']??'';if(!is_string($after))throw new RuntimeException();
    $pdo=Connection::open(Config::environment());(new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    echo json_encode((new CareRetention(new AuthRepository($pdo),CareRetentionPolicy::environment()))->run($options['owner']??null,isset($options['apply']),(int)$batch,$after),JSON_THROW_ON_ERROR)."\n";
}catch(Throwable){echo '{"error":"care_retention_failed"}'."\n";exit(1);}
