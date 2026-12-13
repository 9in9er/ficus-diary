<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthRepository,Config,Connection,Migrations,ProjectionMaintenance};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $options=[];foreach(array_slice($argv,1)as $arg){if(!preg_match('/^--(mode|owner|plant|all|apply|limit)(?:=(.*))?$/D',$arg,$m)||isset($options[$m[1]]))throw new RuntimeException();$options[$m[1]]=$m[2]??true;}
    $mode=$options['mode']??'check';if(!in_array($mode,['check','rebuild'],true))throw new RuntimeException();
    if(!isset($options['owner'])&&!isset($options['plant'])&&($options['all']??false)!==true)throw new RuntimeException();
    if(isset($options['all'])&&(isset($options['owner'])||isset($options['plant'])))throw new RuntimeException();
    foreach(['owner','plant']as $k)if(isset($options[$k])&&!is_string($options[$k]))throw new RuntimeException();
    $apply=isset($options['apply']);if($apply&&(($options['apply']!==true)||$mode!=='rebuild'||getenv('FICUS_CARE_REBUILD_ENABLED')!=='1'))throw new RuntimeException();
    $limit=$options['limit']??'2147483647';if(!is_string($limit)||!ctype_digit($limit)||(int)$limit<1||(int)$limit>2147483647)throw new RuntimeException();
    $pdo=Connection::open(Config::environment());(new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $report=(new ProjectionMaintenance(new AuthRepository($pdo)))->run($options['owner']??null,$options['plant']??null,$apply,(int)$limit);
    $report['reportVersion']=1;$report['mode']=$mode;$report['databaseSchema']=Migrations::MAX_VERSION;
    echo json_encode($report,JSON_THROW_ON_ERROR)."\n";exit($report['errors']?1:($report['remaining']?2:0));
}catch(Throwable){echo '{"error":"projection_maintenance_failed"}'."\n";exit(1);}
