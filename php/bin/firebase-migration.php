<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
ini_set('log_errors','0');
ini_set('zend.exception_ignore_args','1');
ini_set('memory_limit','384M');
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\LocalFiles;
use Ficus\Next\{AuthRepository,Config,Connection,FirebaseMigrationError,FirebaseMigrationPlan,FirebaseSnapshot,FirebaseSqlImport,Migrations};

try {
    if(getenv('FICUS_SQL_TESTS')!=='isolated')throw new FirebaseMigrationError('isolated_mode_required');
    $args=array_slice($argv,1);
    $mode=isset($args[0])&&!str_starts_with($args[0],'--')?array_shift($args):null;
    $real=in_array($mode,['seal-private','check-private','dry-run-private'],true);
    $options=[];
    foreach($args as $arg){
        if(!preg_match('/^--(source|database|photo-target|batch|max-batches|manifest-sha256)=(.+)$/D',$arg,$m)||isset($options[$m[1]]))
            throw new FirebaseMigrationError('invalid_arguments');
        $options[$m[1]]=$m[2];
    }
    if(!isset($options['source'])||(!$real&&!in_array($mode,[null,'seal','check-source','copy-photos','dry-run','apply','verify'],true)))
        throw new FirebaseMigrationError('invalid_arguments');
    $dbMode=in_array($mode,['dry-run','apply','verify'],true)||($mode===null&&isset($options['database']));
    $mode??=$dbMode?'dry-run':'check-source';
    $allowed=match($mode){
        'seal','seal-private'=>['source'],
        'check-private','dry-run-private'=>['source','manifest-sha256'],
        'check-source','copy-photos'=>['source','photo-target'],
        'apply'=>['source','database','photo-target','batch','max-batches'],
        default=>['source','database','photo-target'],
    };
    if(array_diff(array_keys($options),$allowed)||($dbMode&&!isset($options['database']))||($mode==='copy-photos'&&!isset($options['photo-target'])))
        throw new FirebaseMigrationError('invalid_arguments');
    if($real&&$mode!=='seal-private'&&!preg_match('/^[a-f0-9]{64}$/D',$options['manifest-sha256']??''))
        throw new FirebaseMigrationError('invalid_arguments');
    foreach(['batch'=>[100,500,1],'max-batches'=>[0,10000,0]] as $option=>[$default,$max,$min]){
        $value=$options[$option]??(string)$default;
        if(!ctype_digit($value)||strlen($value)>5||(int)$value>$max||(int)$value<$min)throw new FirebaseMigrationError('invalid_arguments');
        $options[$option]=(int)$value;
    }
    if($mode==='seal'||$mode==='seal-private'){
        FirebaseSnapshot::seal($options['source'],$real);
        echo '{"sealed":true}'."\n";exit;
    }
    $snapshot=new FirebaseSnapshot($options['source'],$real,$options['manifest-sha256']??null);
    $config=$dbMode?FirebaseSqlImport::config($options['database']):new Config('127.0.0.1',3306,'unconnected','','');
    $plan=new FirebaseMigrationPlan($snapshot,$config);
    $target=null;
    if(isset($options['photo-target'])){
        $root=FirebaseSnapshot::privateRoot($options['photo-target']);
        if($root===$snapshot->root)throw new FirebaseMigrationError('distinct_photo_destination_required');
        $target=new LocalFiles($root);
    }
    $photos=$plan->photos->check($target,in_array($mode,['apply','verify'],true),$mode==='copy-photos');
    $result=['snapshotId'=>$snapshot->manifest['snapshotId'],'sourceCounts'=>$snapshot->manifest['counts'],'coverage'=>$snapshot->manifest['coverage'],
        'targetCounts'=>array_map('count',$plan->rows),'warnings'=>$plan->warnings,'photos'=>$photos];
    if($real){
        unset($result['snapshotId']);
        $result['offline']=true;
    }
    if($dbMode){
        $pdo=Connection::open($config);
        (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
        $result+=(new FirebaseSqlImport(new AuthRepository($pdo),$plan))->run($mode,$options['batch'],$options['max-batches']);
    }
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    exit(!empty($result['conflict'])||($mode==='verify'&&!$result['complete'])?3:0);
} catch(FirebaseMigrationError $e){
    echo json_encode(array_filter(['error'=>$e->codeName,'dataset'=>$e->dataset,'record'=>$e->record],static fn($value)=>$value!==null),JSON_THROW_ON_ERROR)."\n";
    exit(2);
} catch(Throwable){
    echo '{"error":"migration_failed"}'."\n";exit(1);
}
