<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthConfig,AuthRepository,Config,Connection,Migrations,NoteRepository,PlantRepository,SessionRepository,Tokens,UserRepository};
if(getenv('FICUS_SQL_TESTS')!=='isolated'||getenv('FICUS_TEST_HOST')!=='127.0.0.1')throw new RuntimeException('Explicit isolated loopback test required');
$host='127.0.0.1';$port=(int)getenv('FICUS_TEST_PORT');$username=getenv('FICUS_TEST_USER');$password=getenv('FICUS_TEST_PASSWORD');
if(!$username||!$password||$port<1)throw new RuntimeException('Private test config required');
$database='ficus_test_'.bin2hex(random_bytes(6));$count=0;
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$config=new Config($host,$port,$database,$username,$password);
function check(bool $value,string $label):void{global $count;if(!$value)throw new RuntimeException($label);$count++;echo "PASS $label\n";}
try{
    $pdo=Connection::open($config);(new Migrations($pdo,dirname(__DIR__).'/migrations'))->apply();
    $security=new AuthConfig(random_bytes(32));putenv('FICUS_AUTH_KEY_BASE64='.base64_encode($security->key));putenv('FICUS_PERMANENT_DELETE_ENABLED=0');putenv('FICUS_SMTP_SEND_ENABLED=0');
    $users=new UserRepository($pdo);foreach(['collection_owner','other_owner']as $id)$users->create($id,$id.'@example.invalid');
    $pdo->exec("UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP(6)");$sessions=new SessionRepository($pdo,$config,$security);$session=$sessions->issue('collection_owner');$other=$sessions->issue('other_owner');
    $factory=require dirname(__DIR__).'/next-bootstrap.php';$app=$factory($config);
    $request=static function(string $method,string $path,array $body=[],?int $revision=null,array $query=[],?array $identity=null,array $extra=[])use($app,$session,$config):array{
        $identity??=$session;$headers=['origin'=>$config->origin,'content-type'=>'application/json','x-csrf-token'=>$identity['csrf'],'idempotency-key'=>'collection_'.bin2hex(random_bytes(12))];if($revision!==null)$headers['if-match']=(string)$revision;
        return $app->handle($method,$path,array_replace($headers,$extra),[SessionRepository::COOKIE=>$identity['token']],$query,$method==='GET'?'':json_encode((object)$body,JSON_THROW_ON_ERROR));
    };
    check((int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===Migrations::MAX_VERSION,'collection schema version');
    check($request('GET','/api/v1/plants')['body']['data']['total']===0,'new collection empty');
    $fields=['name'=>'Фикус','price'=>'0','acquiredAt'=>'2026-03-29','description'=>'Synthetic','links'=>['https://example.invalid/plant']];$key=['idempotency-key'=>'collection_create_replay'];
    $created=$request('POST','/api/v1/plants',$fields,null,[],null,$key);$id=$created['body']['data']['id'];$path='/api/v1/plants/'.$id;
    check($created['status']===201&&$request('POST','/api/v1/plants',$fields,null,[],null,$key)['body']['data']['id']===$id,'create replay same ID');
    $row=$request('GET',$path)['body']['data'];check($row['price']==='0.00'&&$row['acquiredAt']==='2026-03-29','zero money and calendar date DTO');
    check($request('POST','/api/v1/plants',['name'=>'No price'])['status']===201,'nullable price create');
    check($request('PATCH',$path,['name'=>'Other'],1,[],null,['origin'=>'https://foreign.invalid'])['status']===403,'foreign Origin rejected');
    check($request('PATCH',$path,['name'=>'Other'],1,[],null,['x-csrf-token'=>''])['status']===403,'CSRF required');
    check($request('GET',$path,[],null,[],$other)['status']===404,'foreign plant remains undisclosed');
    foreach(['photoKey'=>null,'photoGeneration'=>0,'userId'=>'other_owner','revision'=>99]as $key=>$value)check($request('PATCH',$path,[$key=>$value],1)['status']===422,'generic patch rejects '.$key);
    $db=new AuthRepository($pdo);$db->execute('UPDATE plants SET photo_key=?,photo_generation=7,care_state=? WHERE id=?',['synthetic/original.webp','{"wateringLog":["2026-03-28"],"fertilizingLog":[],"soilCheckLog":[]}',$id]);
    check($request('PATCH',$path,['description'=>'Changed'],1)['status']===200,'allowed PATCH succeeds');
    $row=$request('GET',$path)['body']['data'];check($row['photoKey']==='synthetic/original.webp'&&$row['photoGeneration']===7&&$row['wateringLog']===['2026-03-28'],'edit retains photo refs and care projection');
    check($request('PATCH',$path,['name'=>'stale'],1)['status']===409,'stale revision rejects overwrite');
    for($i=0;$i<4;$i++)check($request('POST',$path.'/notes',['text'=>'Note '.$i])['status']===201,'append individual note '.$i);
    $row=$request('GET',$path)['body']['data'];check(count($row['notes'])===3&&$row['notesCount']===4,'compact DTO only latest three notes');
    $notes=$request('GET',$path.'/notes',[],null,['limit'=>'2','offset'=>'0'])['body']['data'];check(count($notes['items'])===2&&$notes['total']===4,'notes pagination original order');$note=$notes['items'][0];$notePath=$path.'/notes/'.$note['id'];
    check($request('PATCH',$notePath,['text'=>'Edited'],1)['status']===200,'edit one note');check($request('PATCH',$notePath,['text'=>'stale'],1)['status']===409,'note revision conflict');
    check($request('DELETE',$notePath,[],2)['status']===200,'delete one note');
    (new NoteRepository($pdo))->create('collection_owner',$id,'legacy-note',str_repeat('x',5000),99,[],null,6000);
    $notes=$request('GET',$path.'/notes')['body']['data'];check(strlen(end($notes['items'])['text'])===5000,'legacy over-limit note is never truncated');
    check($request('PATCH',$path.'/notes/legacy-note',['text'=>'x'],1)['status']===200,'legacy note can be reduced explicitly');
    $row=$request('GET',$path)['body']['data'];check($request('PATCH',$path,['pinned'=>true,'hidden'=>true,'replanted'=>true],$row['revision'])['status']===200,'pin hide replant mutations');
    check($request('GET','/api/v1/plants',[],null,['hidden'=>'only','needsReplant'=>'true'])['body']['data']['total']===1,'combined global filters');
    $row=$request('GET',$path)['body']['data'];foreach([['mode'=>'fixed','fixedIntervalDays'=>365],['mode'=>'off'],['mode'=>'smart']]as $settings){check($request('PATCH',$path,['wateringSettings'=>$settings],$row['revision'])['status']===200,'watering mode '.$settings['mode']);$row=$request('GET',$path)['body']['data'];}
    check($request('PATCH',$path,['wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>366]],$row['revision'])['status']===422,'fixed interval bound enforced');
    $settings=$request('GET','/api/v1/settings')['body']['data'];check($settings['revision']===0,'missing settings use revision zero');
    check($request('PATCH','/api/v1/settings',['preferences'=>['plantsGridColumns'=>8,'plantsMobileCompact'=>true,'wishlistGridColumns'=>4]],0)['status']===200,'preferences revision zero initialization');
    check($request('PATCH','/api/v1/settings',['preferences'=>['plantsGridColumns'=>3]],0)['status']===409,'preferences concurrent revision conflict');
    $repo=new PlantRepository($pdo);for($i=0;$i<60;$i++)$repo->create('collection_owner','page_'.$i,'Page '.str_pad((string)$i,3,'0',STR_PAD_LEFT));
    $page=$request('GET','/api/v1/plants',[],null,['sort'=>'name','limit'=>'50'])['body']['data'];check(count($page['items'])===50&&$page['total']===61,'bounded global page');
    check($page['navigation']['attention'] === $request('GET','/api/v1/care')['body']['data']['counts']['attention'], 'collection badge matches dashboard across pages');
    check($page['navigation']['sold'] === 0 && $page['navigation']['trash'] === 0 && $page['navigation']['wishlistTrash'] === 0, 'archive counters scoped to owner');
    check($request('GET','/api/v1/plants',[],null,['search'=>'Page 059'])['body']['data']['total']===1,'search includes unloaded cards');
    check(count($request('GET','/api/v1/plants',[],null,['limit'=>'50','offset'=>'50'])['body']['data']['items'])===11,'second offset page');
    $quota=$request('GET','/api/v1/plants/quota')['body']['data'];check($quota['used']===62&&$quota['limit']===1000,'quota includes hidden plants');
    $db->execute('UPDATE users SET plant_limit_override=62 WHERE id=?',['collection_owner']);check($request('POST','/api/v1/plants',['name'=>'Over quota'])['status']===429,'plant quota exceeded');
    check(!Ficus\Next\DomainConfig::environment()->permanentDelete,'permanent delete gate stays off');
    if(getenv('FICUS_SQL_LIFECYCLE_TESTS')==='isolated')require __DIR__.'/plant-lifecycle-scenarios.php';
    if(getenv('FICUS_SQL_CARE_TESTS')==='isolated')require __DIR__.'/care-frontend-scenarios.php';
    if(getenv('FICUS_SQL_ANALYTICS_TESTS')==='isolated'){
        $second=Connection::open($config);
        function rejects(callable $work,string $label,int $status):void {
            try{$work();}catch(\Ficus\Next\HttpError $e){check($e->status===$status,$label);return;}
            throw new RuntimeException($label);
        }
        require __DIR__.'/care-statistics.php';
    }
    echo "PASS $count focused collection/domain assertions; HTTPS adapter separately covered by frontend smoke\n";
}finally{$pdo=null;$admin->exec("DROP DATABASE `$database`");}
