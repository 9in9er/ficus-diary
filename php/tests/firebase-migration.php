<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\{Firestore,LocalFiles};
use Ficus\Next\{AuthAdmin,AuthConfig,AuthRepository,CareHistory,CareProjection,CareStatistics,Connection,FinancialStatistics,
    FirebaseSnapshot,FirebaseSqlImport,HttpError,MailQueue,Migrations,ReadOnlyForecast,StatisticsRead,UserRepository,Validation};

if(getenv('FICUS_SQL_TESTS')!=='isolated')exit(1);
$database='ficus_migration_'.bin2hex(random_bytes(6));
$config=FirebaseSqlImport::config($database);
$admin=new PDO("mysql:host={$config->host};port={$config->port};charset=utf8mb4",$config->username,$config->password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$dirs=[];$assertions=0;
function confirmMigration(bool $ok,string $label): void
{
    global $assertions;
    if(!$ok)throw new RuntimeException($label);
    $assertions++;
    echo "PASS $label\n";
}
function fixtureDirectory(): string
{
    global $dirs;
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-migration-'.bin2hex(random_bytes(10));
    if(!mkdir($dir,0700))throw new RuntimeException('fixture root unavailable');
    chmod($dir,0700);$dirs[]=$dir;
    return $dir;
}
function fixtureWrite(string $path,string $content): void
{
    if(file_put_contents($path,$content)===false)throw new RuntimeException('fixture write failed');
    chmod($path,0600);
}
function fixtureDoc(string $path,array $fields): array
{
    return ['name'=>'projects/demo-ficus-stage9a/databases/(default)/documents/plants/'.$path,
        'createTime'=>'2026-01-01T10:00:00.012345678Z','updateTime'=>'2026-12-15T10:00:00.000000000Z',
        'fields'=>array_map(Firestore::encode(...),$fields)];
}
function fixtureCli(array $args): array
{
    $command=[PHP_BINARY];
    if(PHP_OS_FAMILY==='Windows')array_push($command,'-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql');
    array_push($command,dirname(__DIR__).'/bin/firebase-migration.php',...$args);
    $proc=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('CLI fixture could not start');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
    if($err!=='')throw new RuntimeException('unexpected CLI stderr');
    return [$exit,json_decode($out,true,40,JSON_THROW_ON_ERROR)];
}
function fixtureSnapshot(array $data,string $history='complete',?string $profiles=null): string
{
    $root=fixtureDirectory();
    $data+=array_fill_keys(['accounts','profiles','plants','care-events','photos'],[]);
    foreach($data as $name=>$rows){
        fixtureWrite($root.DIRECTORY_SEPARATOR.$name.'.ndjson',implode('',array_map(static fn(array $row)=>Validation::json($row)."\n",$rows)));
    }
    fixtureWrite($root.DIRECTORY_SEPARATOR.'source.json',Validation::json([
        'format'=>FirebaseSnapshot::FORMAT,'snapshotId'=>bin2hex(random_bytes(16)),'projectId'=>'demo-ficus-stage9a',
        'readTime'=>'2026-12-16T00:00:00Z','authCapturedAt'=>'2026-12-16T00:01:00Z',
        'coverage'=>['history'=>$history,'profiles'=>$profiles??($data['profiles']?'partial':'unavailable')],'counts'=>array_map('count',$data),
    ]));
    confirmMigration(fixtureCli(['seal',"--source=$root"])[0]===0,'sealed fixture creates the versioned manifest');
    return $root;
}
function fixtureAccount(string $uid,string $email,bool $verified=true,bool $disabled=false): array
{return ['uid'=>$uid,'email'=>$email,'emailVerified'=>$verified,'disabled'=>$disabled,'createdAt'=>'2026-01-01T00:00:00Z'];}
function fixtureEvent(string $uid,string $plant,string $kind,string $date,bool $deleted=false,array $extra=[]): array
{
    $id=$kind.'_'.preg_replace('/[^0-9]/','',$date);
    return fixtureDoc("$plant/careEvents/$id",['userId'=>$uid,'plantId'=>$plant,'type'=>$kind,'at'=>$date,'deleted'=>$deleted]+$extra);
}

try {
    $pdo=Connection::open($config);
    $migrations=new Migrations($pdo,dirname(__DIR__).'/migrations');
    $migrations->apply();$migrations->assertCompatible();
    $db=new AuthRepository($pdo);
    $databaseArg="--database=$database";
    $account=fixtureAccount('alpha','alpha@example.invalid');
    $foreign=fixtureAccount('бета','beta@example.invalid',false);
    $disabled=fixtureAccount('disabled','disabled@example.invalid',true,true);
    $long=str_repeat('Длинная заметка с 🌱. ',900);
    $main=['userId'=>'alpha','name'=>'Фикус','description'=>'Синтетическое описание','links'=>['https://example.invalid/fixture'],'price'=>0,'acquiredAt'=>'2026-11-30','pinned'=>true,'replanted'=>true,
        'createdAt'=>'2026-01-01T10:00:00.012345678Z','wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>2],
        'wateringLog'=>['2026-12-09','2026-12-10','2026-12-10'],'careHistoryVersion'=>1,'careHistoryRevision'=>4,
        'notes'=>[['id'=>'note-1','text'=>$long,'createdAt'=>'2026-12-11T00:00:00Z'],'старая заметка']];
    $second=['userId'=>'бета','name'=>'Скрытый','hidden'=>true,'wateringSettings'=>['mode'=>'off'],
        'wateringLog'=>['2026-12-01','не дата'],'legacyUnknown'=>['legacy'=>true]];
    $legacyPrefix='legacy/'.hash('sha256','alpha').'/ficus/photos/';
    $legacyKey=$legacyPrefix.LocalFiles::uuid().'.webp';
    $sourceKey='plants/'.substr($legacyKey,7);
    $image=imagecreatetruecolor(65,65);
    ob_start();imagewebp($image,null,85);$bytes=ob_get_clean();imagedestroy($image);
    $photo=['uid'=>'alpha','plantId'=>'ficus','variant'=>'original','key'=>$legacyKey,'size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
    $source=fixtureSnapshot([
        'accounts'=>[$account,$foreign,$disabled],
        'profiles'=>[['uid'=>'alpha','timezone'=>'Europe/Moscow','preferences'=>['plantsSortMode'=>'check','plantsGridColumns'=>8]]],
        'plants'=>[
            fixtureDoc('ficus',$main+['photoKey'=>$legacyKey]),
            fixtureDoc('фикус',$second),
            fixtureDoc('wish',['userId'=>'alpha','name'=>'Вишлист','isWishlisted'=>true,'price'=>'по договорённости','links'=>['https://example.invalid/item']]),
            fixtureDoc('sold',['userId'=>'alpha','name'=>'Продано','soldAt'=>'2026-12-10','salePrice'=>12.3,'price'=>0]),
            fixtureDoc('sold_no_cost',['userId'=>'alpha','name'=>'Продано без цены','soldAt'=>'2026-12-10','salePrice'=>0]),
            fixtureDoc('trash',['userId'=>'alpha','name'=>'Корзина','deletedAt'=>'2026-12-14T01:00:00Z','soldAt'=>'2026-12-01','salePrice'=>50]),
            fixtureDoc('wish_trash',['userId'=>'alpha','name'=>'Корзина вишлиста','deletedAt'=>'2026-12-14','isWishlisted'=>true]),
            fixtureDoc('feedback',['userId'=>'alpha','name'=>'Уход','acquiredAt'=>'2026-12-01T23:30:00.234567890Z',
                'wateringSettings'=>['mode'=>'smart'],'careHistoryVersion'=>1,
                'wateringCheckOverride'=>['reason'=>'postponed','createdAt'=>'2026-12-12T00:30:00.000Z','until'=>'2026-12-15','wateringAt'=>null],
                'photo'=>'https://photos.example.invalid/path.webp']),
        ],
        'care-events'=>[
            fixtureEvent('alpha','ficus','watering','2026-12-09',true),
            fixtureEvent('alpha','ficus','watering','2026-12-10'),
            fixtureEvent('alpha','feedback','fertilizing','2026-12-12T23:30:00.000Z'),
            fixtureEvent('alpha','feedback','soilCheck','2026-12-11T23:30:00.000Z',false,['condition'=>'wet','wateringAt'=>null]),
            fixtureEvent('alpha','feedback','checkPostponed','2026-12-12T00:30:00.000Z',false,['until'=>'2026-12-15','wateringAt'=>null]),
        ],
        'photos'=>[$photo],
    ]);
    $mock=$source.DIRECTORY_SEPARATOR.'source-photos';mkdir($mock,0700);
    $mockFiles=new LocalFiles($mock);
    $path=$mockFiles->path($sourceKey,true);
    $args=["--source=$source",$databaseArg];
    $missing=fixtureCli(['check-source',"--source=$source"])[1];
    confirmMigration($missing===['error'=>'photo_source_integrity','dataset'=>'photos','record'=>1],'missing photo reports the private inventory line');
    fixtureWrite($path,substr_replace($bytes,'bad bytes',12,9));
    confirmMigration(fixtureCli(['check-source',"--source=$source"])[1]['error']==='photo_source_integrity','corrupt photo blocks source check');
    fixtureWrite($path,$bytes);
    [$exit,$dry]=fixtureCli($args);
    confirmMigration($exit===0&&$dry['mode']==='dry-run'&&$dry['photos']['copyRequired']===1
        &&$dry['warnings']['history_incomplete']===1&&$dry['warnings']['archive_precedes_legacy']===1
        &&(int)$db->execute('SELECT COUNT(*) FROM users')->fetchColumn()===0,'default dry run verifies source without writing SQL or photos');
    confirmMigration(fixtureCli(['apply',...$args])[1]['error']==='photo_copy_required','apply requires verified target photo files');
    $target=fixtureDirectory();
    $targetArg="--photo-target=$target";
    [$exit,$copied]=fixtureCli(['copy-photos',"--source=$source",$targetArg]);
    confirmMigration($exit===0&&$copied['photos']['written']===2&&file_get_contents($path)===$bytes,'synthetic copy preserves the source and copies WebP bytes without recoding');
    confirmMigration(fixtureCli(['copy-photos',"--source=$source",$targetArg])[1]['photos']['written']===0,'repeating photo copy verifies and reuses both keys');

    [$exit,$partial]=fixtureCli(['apply',...$args,$targetArg,'--batch=1','--max-batches=1']);
    confirmMigration($exit===0&&$partial['inserted']===1&&!$partial['complete'],'bounded apply stops after one committed page');
    confirmMigration(fixtureCli(['verify',...$args,$targetArg])[0]===3,'verifier detects incomplete import');
    $pdo->exec("CREATE TRIGGER fixture_abort_note BEFORE INSERT ON notes FOR EACH ROW
        BEGIN IF NEW.ordinal=1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic page interruption'; END IF; END");
    try {
        confirmMigration(fixtureCli(['apply',...$args,$targetArg,'--batch=2'])[0]===1
            &&(int)$db->execute('SELECT COUNT(*) FROM notes')->fetchColumn()===0
            &&(int)$db->execute('SELECT COUNT(*) FROM plants')->fetchColumn()===8,'interrupted note batch rolls back and preserves committed plants');
    } finally {$pdo->exec('DROP TRIGGER fixture_abort_note');}
    [$exit,$full]=fixtureCli(['apply',...$args,$targetArg,'--batch=2']);
    confirmMigration($exit===0&&$full['complete']&&$full['tables']['plants']['actual']===8,'resume imports missing rows from the same sealed source');
    confirmMigration(fixtureCli(['apply',...$args,$targetArg])[1]['inserted']===0&&fixtureCli(['verify',...$args,$targetArg])[0]===0,'repeated import and independent verification are idempotent');
    $imported=$db->execute("SELECT * FROM plants WHERE id='ficus'")->fetch();
    confirmMigration($imported['name']==='Фикус'&&$imported['description']==='Синтетическое описание'
        &&json_decode($imported['links'],true)===['https://example.invalid/fixture']
        &&$db->execute("SELECT name FROM plants WHERE id='trash'")->fetchColumn()==='Корзина',
        'literal source names, description and links survive independently of migration plan');
    $card=(new \Ficus\Next\PlantRepository($pdo))->cards('alpha',50,0,'Фикус')[0];
    confirmMigration($card['id']==='ficus'&&$card['name']==='Фикус'&&$card['description']==='Синтетическое описание',
        'literal name survives SQL card hydration and search');
    $mapped=$db->byEmail('beta@example.invalid');
    $mappedPlant='fb_plant_'.hash('sha256',Validation::json(['plant','фикус']));
    confirmMigration($mapped['id']!==null&&$mapped['id']!=='бета'&&$db->execute('SELECT user_id FROM plants WHERE id=?',[$mappedPlant])->fetchColumn()===$mapped['id'],
        'deterministic UID and plant mapping preserve owner foreign key');
    confirmMigration($mapped['status']==='pending_activation'&&$mapped['email_verified_at']===null,'unverified identity stays pending');
    $owner=$db->user('alpha');
    confirmMigration($owner['password_hash']===null&&$owner['email_verified_at']===null&&$owner['status']==='pending_activation'
        &&json_decode($owner['source_data'],true)['firebaseEmailVerified']===true&&$db->user('disabled')['status']==='blocked','source verification stays informational and disabled accounts stay blocked');
    confirmMigration((int)$db->execute('SELECT COUNT(*) FROM sessions')->fetchColumn()===0
        &&(int)$db->execute('SELECT COUNT(*) FROM auth_tokens')->fetchColumn()===0
        &&(int)$db->execute('SELECT COUNT(*) FROM mail_outbox')->fetchColumn()===0,'migration imports no session, grant or mail');
    confirmMigration($db->execute("SELECT body FROM notes WHERE plant_id='ficus' ORDER BY ordinal LIMIT 1")->fetchColumn()===$long
        &&(int)$db->execute("SELECT COUNT(*) FROM notes WHERE plant_id='ficus'")->fetchColumn()===2,'note ordering, Unicode and long note are preserved');
    confirmMigration($imported['price']==='0.00'&&$db->execute("SELECT price FROM plants WHERE id='sold_no_cost'")->fetchColumn()===null
        &&json_decode($db->execute("SELECT price_raw FROM plants WHERE id='wish'")->fetchColumn(),true)==='по договорённости','zero, missing price and free-text wishlist price remain distinct');
    confirmMigration($db->execute("SELECT acquired_at FROM plants WHERE id='feedback'")->fetchColumn()==='2026-12-02'
        &&$imported['created_at']==='2026-01-01 10:00:00.012345'
        &&json_decode($imported['source_data'],true)['sourceDates']['createdAt']===$main['createdAt'],'calendar timezone and timestamp source precision are verifiable');
    confirmMigration((int)$imported['pinned']===1&&(int)$imported['replanted']===1
        &&(int)$db->execute("SELECT COUNT(*) FROM plants WHERE deleted_at IS NOT NULL AND is_wishlisted=1")->fetchColumn()===1
        &&(int)$db->execute("SELECT COUNT(*) FROM plants WHERE deleted_at IS NOT NULL AND is_wishlisted=0")->fetchColumn()===1,'flags, sales and both trash states survive');
    $projection=json_decode($imported['care_state'],true);
    confirmMigration($projection==(new CareProjection($db))->build('alpha','ficus')&&$projection['wateringLog']===['2026-12-10']
        &&(int)$db->execute("SELECT COUNT(*) FROM care_events WHERE plant_id='ficus' AND deleted=1")->fetchColumn()===1,'archive tombstone wins and verified projection preserves active event');
    $forecastFixture=json_decode(file_get_contents(__DIR__.'/fixtures/forecast-sort.json'),true);
    $expected=array_values(array_filter($forecastFixture,static fn(array $fixture)=>$fixture['zone']==='Europe/Moscow'
        &&($fixture['plant']['wateringLog']??null)===['2026-12-10']&&($fixture['plant']['wateringSettings']['fixedIntervalDays']??null)===2))[0];
    $clock=static fn()=>new DateTimeImmutable($expected['now'],new DateTimeZone('Europe/Moscow'));
    $forecast=ReadOnlyForecast::calculate($projection+['wateringSettings'=>json_decode($imported['watering_settings'],true)],$clock());
    confirmMigration($forecast===$expected['expected'],'SQL forecast matches the existing Firebase frontend fixture on identical dates');
    $security=new AuthConfig(random_bytes(32));
    $archive=(new CareHistory($db,$security))->page('alpha',['plantId'=>'feedback','from'=>'2026-12-01','to'=>'2026-12-16']);
    confirmMigration(count($archive['items'])===3&&$archive['historyIncomplete']===0&&$archive['items'][0]['day']==='2026-12-13','history keeps soil, postponement and fertilizing with local calendar day');
    $stats=(new CareStatistics($db,StatisticsRead::environment($db),$clock))->get('alpha',['from'=>'2026-12-01','to'=>'2026-12-16']);
    confirmMigration(($stats['counts']['watering']??null)===1&&($stats['counts']['fertilizing']??null)===1,'SQL care counters match source including deduplication and tombstones');
    $finance=(new FinancialStatistics($db,StatisticsRead::environment($db),$clock))->get('alpha',['period'=>'all']);
    confirmMigration($finance['count']===2&&$finance['revenue']==='12.30'&&$finance['purchase']==='0.00'
        &&$finance['incomplete']===1,'financial reconciliation excludes both trash states and preserves exact DECIMAL values');

    $db->execute("UPDATE notes SET plant_id='sold' WHERE plant_id='ficus' AND id='note-1'");
    $wrong=fixtureCli(['verify',...$args,$targetArg])[1]['tables']['notes'];
    confirmMigration($wrong['missing']===1&&$wrong['extra']===1,'verifier detects wrong parent and extra/missing note identity');
    $db->execute("UPDATE notes SET plant_id='ficus' WHERE plant_id='sold' AND id='note-1'");
    $db->execute("UPDATE plants SET name='fixture user edit' WHERE id='ficus'");
    confirmMigration(fixtureCli(['apply',...$args,$targetArg])[0]===3
        &&$db->execute("SELECT name FROM plants WHERE id='ficus'")->fetchColumn()==='fixture user edit','apply protects existing edits from overwrite');
    $operator=new AuthAdmin($db,new MailQueue($db,$config,$security),$config,$security);
    try {$operator->activation('alpha','alpha@example.invalid',false);throw new RuntimeException('identity confirmation missing');}
    catch(InvalidArgumentException){confirmMigration(true,'existing activation requires confirmed identity');}
    $activation=$operator->activation('alpha','alpha@example.invalid',true);
    confirmMigration($db->token($activation,'activation')['user_id']==='alpha','existing activation flow can issue grant for imported UID');

    // Synthetic authenticated traffic: photo fan-out must not consume list read budget.
    $db->execute("UPDATE users SET status='active' WHERE id='alpha'");
    $session=(new \Ficus\Next\SessionRepository($pdo,$config,$security))->issue('alpha');
    putenv('FICUS_AUTH_KEY_BASE64='.base64_encode($security->key));putenv('FICUS_PHOTO_STORAGE_ROOT='.$target);
    putenv('FICUS_DOMAIN_READ_PER_MINUTE=2');putenv('FICUS_PHOTO_FILES_PER_MINUTE=3');
    $api=(require dirname(__DIR__).'/next-bootstrap.php')($config);
    $cookie=[\Ficus\Next\SessionRepository::COOKIE=>$session['token']];
    $headers=['origin'=>$config->origin,'x-csrf-token'=>$session['csrf'],'content-type'=>'application/json'];
    $links=$api->handle('POST','/api/v1/photo-links',$headers,$cookie,[],Validation::json(['items'=>[
        ['plantId'=>'ficus','photoGeneration'=>1,'variant'=>'thumbnail']]]));
    $url=$links['body']['data']['items'][0]['url'];parse_str(parse_url($url,PHP_URL_QUERY),$query);
    for($i=0;$i<3;$i++){
        $image=$api->handle('GET','/api/v1/photo-files',[],$cookie,$query);
        confirmMigration($image['status']===200&&stream_get_contents($image['stream'])===$bytes,'synthetic thumbnail stream succeeds in independent budget');fclose($image['stream']);
    }
    $limited=$api->handle('GET','/api/v1/photo-files',[],$cookie,$query);$page=$api->handle('GET','/api/v1/plants',[],$cookie);
    confirmMigration($limited['status']===429&&isset($limited['headers']['Retry-After'])&&$page['status']===200,'exhausted photo budget preserves collection reads');
    confirmMigration($api->handle('GET','/api/v1/plants',[],$cookie)['status']===200&&$api->handle('GET','/api/v1/plants',[],$cookie)['status']===429,'collection rate limit is still enforced');
    confirmMigration($api->handle('GET','/api/v1/photo-files',[],[],$query)['status']===401,'photo capabilities still require authentication');
    // Keep originals capped at the existing read budget even with more thumbnail capacity.
    putenv('FICUS_PHOTO_FILES_PER_MINUTE=10');$api=(require dirname(__DIR__).'/next-bootstrap.php')($config);
    $originalLink=$api->handle('POST','/api/v1/photo-links',$headers,$cookie,[],Validation::json(['items'=>[
        ['plantId'=>'ficus','photoGeneration'=>1,'variant'=>'original']]]));
    parse_str(parse_url($originalLink['body']['data']['items'][0]['url'],PHP_URL_QUERY),$originalQuery);
    for($i=0;$i<2;$i++){$originalRead=$api->handle('GET','/api/v1/photo-files',[],$cookie,$originalQuery);confirmMigration($originalRead['status']===200,'synthetic original within original-specific budget');fclose($originalRead['stream']);}
    confirmMigration($api->handle('GET','/api/v1/photo-files',[],$cookie,$originalQuery)['status']===429,'full-size photo rate cap remains bounded');
    $thumbnail=$api->handle('GET','/api/v1/photo-files',[],$cookie,$query);confirmMigration($thumbnail['status']===200,'original cap does not block a thumbnail');fclose($thumbnail['stream']);
    putenv('FICUS_DOMAIN_READ_PER_MINUTE');putenv('FICUS_PHOTO_FILES_PER_MINUTE');putenv('FICUS_AUTH_KEY_BASE64');putenv('FICUS_PHOTO_STORAGE_ROOT');

    $broken=fixtureSnapshot(['accounts'=>[$account,fixtureAccount('duplicate','ALPHA@example.invalid')]]);
    confirmMigration(fixtureCli(["--source=$broken"])[1]['error']==='duplicate_normalized_email','duplicate normalized email is rejected');
    $broken=fixtureSnapshot(['accounts'=>[$account,$foreign],'profiles'=>[['uid'=>'alpha']]],'complete','complete');
    confirmMigration(fixtureCli(["--source=$broken"])[1]['error']==='profile_coverage_mismatch','declared complete profile coverage cannot hide missing records');
    $compatibleKeys=[LocalFiles::prefix('alpha','direct').'photos/'.LocalFiles::uuid().'.webp',
        LocalFiles::prefix('alpha','direct').'photos/'.LocalFiles::uuid().'.webp'];
    $compatible=fixtureSnapshot(['accounts'=>[$account],
        'plants'=>[fixtureDoc('direct',['userId'=>'alpha','name'=>'Fixture','photoKey'=>$compatibleKeys[0],'photoThumbKey'=>$compatibleKeys[1]])],
        'photos'=>array_map(static fn(string $key,string $variant)=>array_replace($photo,['plantId'=>'direct','variant'=>$variant,'key'=>$key]),
            $compatibleKeys,['original','thumbnail']),
    ]);
    $directRoot=$compatible.DIRECTORY_SEPARATOR.'source-photos';mkdir($directRoot,0700);
    $directFiles=new LocalFiles($directRoot);
    foreach($compatibleKeys as $key)fixtureWrite($directFiles->path($key,true),$bytes);
    $direct=fixtureCli(["--source=$compatible"])[1]['photos'];
    confirmMigration($direct['reuse']===2&&$direct['copyRequired']===0,'compatible original and thumbnail are verified in place');
    $broken=fixtureSnapshot(['accounts'=>[$account],'plants'=>[fixtureDoc('bad',['userId'=>'missing','name'=>'Fixture'])]]);
    confirmMigration(fixtureCli(["--source=$broken"])[1]['error']==='plant_owner_unresolved','orphan plant owner is rejected');
    $mapId='fb_plant_'.hash('sha256',Validation::json(['plant','фикус']));
    $broken=fixtureSnapshot(['accounts'=>[$account],'plants'=>[
        fixtureDoc('фикус',['userId'=>'alpha','name'=>'Fixture']),fixtureDoc($mapId,['userId'=>'alpha','name'=>'Collision']),
    ]]);
    confirmMigration(fixtureCli(["--source=$broken"])[1]['error']==='target_identity_collision','deterministic ID collision is rejected');
    $broken=fixtureSnapshot(['accounts'=>[$account],'plants'=>[fixtureDoc('ficus',['userId'=>'alpha','name'=>'Fixture'])],
        'care-events'=>[fixtureEvent('forged','ficus','watering','2026-12-09')]]);
    confirmMigration(fixtureCli(["--source=$broken"])[1]['error']==='care_owner_conflict','archive event cannot cross owner boundary');
    $empty=fixtureSnapshot(['accounts'=>[$account]],'unavailable');
    confirmMigration(fixtureCli(["--source=$empty"])[1]['targetCounts']['plants']===0,'empty collection passes source validation');
    fixtureWrite($empty.DIRECTORY_SEPARATOR.'plants.ndjson',Validation::json(fixtureDoc('extra',['userId'=>'alpha','name'=>'Extra']))."\n");
    confirmMigration(fixtureCli(["--source=$empty"])[1]['error']==='snapshot_integrity_mismatch','modified snapshot after sealing is rejected');
    confirmMigration(fixtureCli(['apply',"--source=$source",'--database=production',$targetArg])[1]['error']==='isolated_target_required','CLI refuses non-disposable target names');

    foreach([100,500,1000] as $size){
        $scaleDb='ficus_migration_'.bin2hex(random_bytes(6));
        $admin->exec("CREATE DATABASE `$scaleDb` CHARACTER SET utf8mb4");
        try {
            $scale=Connection::open(FirebaseSqlImport::config($scaleDb));
            (new Migrations($scale,dirname(__DIR__).'/migrations'))->apply();
            $plants=[];$care=[];
            for($i=0;$i<$size;$i++){
                $id='scale_'.$i;
                $plants[]=fixtureDoc($id,['userId'=>'alpha','name'=>'Синтетическое растение','price'=>0,'careHistoryVersion'=>1,
                    'notes'=>[['id'=>'note','text'=>'Синтетическая заметка']],'wateringLog'=>['2026-12-10']]);
                $care[]=fixtureEvent('alpha',$id,'watering','2026-12-10');
            }
            $data=fixtureSnapshot(['accounts'=>[$account],'plants'=>$plants,'care-events'=>$care]);
            $started=microtime(true);
            [$exit,$report]=fixtureCli(['apply',"--source=$data","--database=$scaleDb",'--batch=50']);
            confirmMigration($exit===0&&$report['complete']&&$report['tables']['plants']['actual']===$size
                &&$report['tables']['notes']['actual']===$size&&$report['tables']['care_events']['actual']===$size,
                "migration scale $size, {$report['batches']} pages, ".round((microtime(true)-$started)*1000).' ms');
        } finally {$admin->exec("DROP DATABASE `$scaleDb`");}
    }
    echo "Firebase migration: $assertions assertions passed.\n";
} finally {
    $admin->exec("DROP DATABASE `$database`");
    foreach($dirs as $dir){
        FirebaseSnapshot::privateRoot($dir);
        $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($entries as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}
        rmdir($dir);
    }
}
