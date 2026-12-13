<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthConfig,AuthRepository,Config,Connection,DomainConfig,DomainMutations,HttpError,NoteService,PlantDomainService,PlantRepository,SessionRepository};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    if(PHP_SAPI!=='cli'||getenv('FICUS_SQL_TESTS')!=='isolated'||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database']))throw new RuntimeException('Not isolated');
    $host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';if(!in_array($host,['127.0.0.1','localhost'],true))throw new RuntimeException('Not loopback');
    $config=new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));
    $security=new AuthConfig(base64_decode($job['key'],true));$pdo=Connection::open($config);$db=new AuthRepository($pdo);$sessions=new SessionRepository($pdo,$config,$security);$mutations=new DomainMutations($db,$sessions);$policy=new DomainConfig(permanentDelete:true);$plants=new PlantDomainService($db,new PlantRepository($pdo),$mutations,$config,$policy);
    if($job['action']==='repair')$result=['status'=>200,'data'=>(new \Ficus\Next\ProjectionMaintenance($db))->run($job['owner'],$job['id'],true)];
    elseif($job['action']==='care')$result=(new \Ficus\Next\CareService($db,new PlantRepository($pdo),$mutations))->mutate($job['sid'],$job['route'],$job['requestKey'],$job['id'],$job['input'],$job['revision']);
    elseif($job['action']==='bulk')$result=(new \Ficus\Next\BulkCare($db,new PlantRepository($pdo),$mutations,new \Ficus\Next\CareService($db,new PlantRepository($pdo),$mutations)))->run($job['sid'],$job['input']);
    elseif($job['action']==='note')$result=(new NoteService($db,$plants,$mutations,$policy))->mutate($job['sid'],$job['route'],$job['requestKey'],'add',$job['id'],null,$job['input'],null);
    else $result=$plants->mutate($job['sid'],$job['route'],$job['requestKey'],$job['action'],$job['id']??null,$job['input'],$job['revision']??null);
    echo json_encode(['status'=>$result['status']??200,'data'=>$result['data']],JSON_THROW_ON_ERROR);
}catch(Throwable $e){echo json_encode(['status'=>$e instanceof HttpError?$e->status:503,'dbCode'=>$e instanceof PDOException?(int)($e->errorInfo[1]??0):0]);}
