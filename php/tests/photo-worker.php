<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthConfig,AuthRepository,Config,Connection,DomainMutations,HttpError,PhotoTickets,SessionRepository};
ini_set('display_errors','0');ini_set('log_errors','0');
try{
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    if(PHP_SAPI!=='cli'||getenv('FICUS_SQL_TESTS')!=='isolated'||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database']))throw new RuntimeException('Not isolated');
    $host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';if(!in_array($host,['127.0.0.1','localhost'],true))throw new RuntimeException('Not loopback');
    $config=new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));
    $pdo=Connection::open($config);$db=new AuthRepository($pdo);$sessions=new SessionRepository($pdo,$config,new AuthConfig(base64_decode($job['key'],true)));
    $tickets=new PhotoTickets($db,$sessions,new DomainMutations($db,$sessions),str_repeat('x',32),'https://localhost');$files=new \Ficus\LocalFiles($job['root']);
    if($job['action']==='upload'){
        $result=$tickets->upload($job['sid'],$job['token'],base64_decode($job['bytes'],true),$files);
    }elseif(in_array($job['action'],['draft-cancel','draft-renew'],true)){
        $mutations=new DomainMutations($db,$sessions);$plants=new \Ficus\Next\PlantDomainService($db,new \Ficus\Next\PlantRepository($pdo),$mutations,$config,new \Ficus\Next\DomainConfig());
        $drafts=new \Ficus\Next\PhotoDrafts($db,$sessions,$mutations,$plants,$tickets);
        $result=$job['action']==='draft-cancel'?$drafts->cancel($job['sid'],$job['requestKey'],$job['plant']):$drafts->ticket($job['sid'],$job['requestKey'],$job['plant'],['size'=>$job['size']],$job['revision']);
    }elseif($job['action']==='read'){
        $reads=new \Ficus\Next\PhotoReads($db,$sessions,str_repeat('x',32),'https://localhost');
        $link=$reads->signed($job['sid'],$job['plant'],'original',$job['generation'])['data'];
        $opened=$reads->open($job['sid'],substr($link['url'],strpos($link['url'],'token=')+6),$files);
        try{$result=['data'=>['length'=>strlen(stream_get_contents($opened['stream']))]];}finally{fclose($opened['stream']);}
    }elseif($job['action']==='draft-create'){
        $mutations=new DomainMutations($db,$sessions);$plants=new \Ficus\Next\PlantDomainService($db,new \Ficus\Next\PlantRepository($pdo),$mutations,$config,new \Ficus\Next\DomainConfig());
        $result=(new \Ficus\Next\PhotoDrafts($db,$sessions,$mutations,$plants,$tickets))->create($job['sid'],$job['requestKey'],$job['input']);
    }elseif(in_array($job['action'],['external','detach'],true)){
        $mutations=new DomainMutations($db,$sessions);$repository=new \Ficus\Next\PlantRepository($pdo);$plants=new \Ficus\Next\PlantDomainService($db,$repository,$mutations,$config,new \Ficus\Next\DomainConfig());
        $references=new \Ficus\Next\PhotoReferences($db,$mutations,$plants,$repository);
        $result=$job['action']==='external'?$references->external($job['sid'],$job['requestKey'],$job['plant'],$job['url'],$job['revision'],$job['generation']):$references->detach($job['sid'],$job['requestKey'],$job['plant'],$job['revision'],$job['generation']);
    }else $result=$job['action']==='prepare'?$tickets->prepare($job['sid'],$job['plant'],$job['uploadId'],$files):$tickets->commit($job['sid'],$job['requestKey'],$job['plant'],$job['uploadId'],$job['revision'],$files);
    echo json_encode(['status'=>$result['status']??200,'data'=>$result['data']],JSON_THROW_ON_ERROR);
}catch(Throwable $e){echo json_encode(['status'=>$e instanceof HttpError?$e->status:503]);}
