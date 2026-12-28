<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Api,AuthMiddleware,Config,Connection,EventRepository,HttpError,Migrations,NoteRepository,Passwords,PlantRepository,PlantService,RateLimiter,SessionRepository,SettingsRepository,Tokens,UserRepository,Validation};

// Only explicitly opted-in, loopback, disposable test databases. No Firebase imports.
if (getenv('FICUS_SQL_TESTS')!=='isolated') { fwrite(STDERR,"Set FICUS_SQL_TESTS=isolated for a disposable MySQL test server.\n");exit(1); }
$host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';$port=(int)(getenv('FICUS_TEST_PORT')?:3306);
if (!in_array($host,['127.0.0.1','localhost'],true)) throw new RuntimeException('Tests require loopback MySQL');
$username=getenv('FICUS_TEST_USER')?:'root';$password=getenv('FICUS_TEST_PASSWORD');
if ($password===false || $password==='') throw new RuntimeException('Test password required');
$database='ficus_test_'.bin2hex(random_bytes(6));
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$username,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$config=new Config($host,$port,$database,$username,$password);
$count=0;
function check(bool $value,string $label): void { global $count;if (!$value) throw new RuntimeException($label);$count++;echo "PASS $label\n"; }
function rejects(callable $work,string $label,?int $status=null): void {
    try { $work(); } catch (Throwable $e) { if ($status!==null && (!$e instanceof HttpError || $e->status!==$status)) throw new RuntimeException('Unexpected rejection: '.$label);check(true,$label);return; }
    throw new RuntimeException('Expected rejection: '.$label);
}
try {
    $pdo=Connection::open($config);$second=Connection::open($config);
    $migrations=new Migrations($pdo,dirname(__DIR__).'/migrations');$migrations->apply();$migrations->apply();$migrations->assertCompatible();
    check((int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===Migrations::MAX_VERSION,'migrations apply twice without duplicates');
    check((int)$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)===0,'native prepares');
    check($pdo->query('SELECT @@session.time_zone')->fetchColumn()==='+00:00','UTC connection');
    $lockName='ficus_schema_'.substr(hash('sha256',$database),0,48);
    $q=$second->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lockName]);
    rejects(fn()=>$migrations->apply(),'parallel migration lock');
    $q=$second->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lockName]);
    $pdo->exec("UPDATE schema_migrations SET checksum=REPEAT('0',64) WHERE version=1");
    rejects(fn()=>$migrations->apply(),'checksum drift blocks apply');rejects(fn()=>$migrations->assertCompatible(),'checksum drift blocks API compatibility');
    $q=$pdo->prepare('UPDATE schema_migrations SET checksum=? WHERE version=1');$q->execute([hash_file('sha256',dirname(__DIR__).'/migrations/001_foundation.sql')]);
    $pdo->exec("UPDATE schema_migrations SET state='applying' WHERE version=2");rejects(fn()=>$migrations->apply(),'incomplete DDL fails closed');
    $pdo->exec("UPDATE schema_migrations SET state='applied' WHERE version=2");
    $pdo->exec("INSERT INTO schema_migrations VALUES(17,REPEAT('0',64),'applied',UTC_TIMESTAMP(6))");rejects(fn()=>$migrations->assertCompatible(),'future schema rejected');$pdo->exec('DELETE FROM schema_migrations WHERE version=17');
    $users=new UserRepository($pdo);$plants=new PlantRepository($pdo);$notes=new NoteRepository($pdo);$events=new EventRepository($pdo);$settings=new SettingsRepository($pdo);
    $users->create('alpha','alpha@example.invalid',['unmapped'=>'сохранено 🌿']);$users->create('beta','beta@example.invalid');
    check($users->get('alpha')['status']==='pending_activation','accounts remain pending by default');
    $settings->create('alpha','Europe/Moscow',['plantsGridColumns'=>8,'wishlistGridColumns'=>4,'plantsMobileCompact'=>true]);
    check($settings->get('alpha')['preferences']['plantsGridColumns']===8,'settings Unicode-capable JSON round trip');
    $plants->create('alpha','ficus','Фикус 🌿','1000000000000.00','2024-02-29',['legacyUnknown'=>['x'=>null]]);
    check($plants->get('alpha','ficus')['price']==='1000000000000.00','money upper bound preserved as DECIMAL string');
    check($plants->get('alpha','ficus')['acquired_at']==='2024-02-29','calendar leap day preserved');
    check($plants->get('beta','ficus')===null,'foreign plant invisible');
    rejects(fn()=>$plants->rename('beta','ficus',1,'чужое'),'foreign mutation rejected',404);
    rejects(fn()=>$notes->create('beta','ficus','n','foreign',0),'composite note FK rejects cross-account parent');
    rejects(fn()=>$events->create('beta','ficus','e','watering','2026-12-12'),'composite event FK rejects cross-account parent');
    for ($i=1;$i<=5;$i++) $notes->create('alpha','ficus','n'.$i,'Заметка '.$i,$i);
    check(count($notes->list('beta','ficus'))===0,'foreign notes invisible');
    $cards=$plants->cards('alpha');check(count($cards)===1 && array_column($cards[0]['notes'],'id')===['n5','n4','n3'] && $cards[0]['notesCount']===5,'cards include latest three notes and full count in stable order');
    check($cards[0]['name']==='Фикус 🌿','Unicode card round trip');
    check(count($plants->cards('alpha',50,0,'Фикус'))===1 && count($plants->cards('alpha',50,0,'%'))===0,'global search and escaped LIKE');
    $q=$pdo->prepare('UPDATE plants SET description=?,links=?,price_raw=?,care_state=?,watering_settings=?,watering_check_override=? WHERE id=?');
    $q->execute(['Описание','["https://example.invalid/plant"]','"до 1500 ₽"','{"wateringLog":["2026-12-12"],"fertilizingLog":[],"soilCheckLog":[]}','{"mode":"fixed","fixedIntervalDays":7}','null','ficus']);
    $card=$plants->cards('alpha')[0];check($card['description']==='Описание' && $card['price']==='до 1500 ₽' && count($card['links'])===1,'wishlist description links and raw price preserved');
    check($card['wateringSettings']['fixedIntervalDays']===7 && $card['wateringLog']===['2026-12-12'],'care projection DTO compatibility');
    $notes->create('alpha','ficus','dated','Latest by actual date',0,[],'2026-12-12T12:34:56.123456Z');
    $card=$plants->cards('alpha')[0];check($card['notes'][0]['id']==='dated' && $card['notes'][0]['createdAt']==='2026-12-12T12:34:56.123456Z','note date takes precedence over array ordinal');
    check(json_decode($plants->get('alpha','ficus')['source_data'],true)['legacyUnknown']['x']===null,'unmapped legacy fields retained without flattening null');
    $queryOwner = 'card_query_owner';
    $users->create($queryOwner, 'card-query@example.invalid');
    $settings->create($queryOwner, 'Europe/Moscow', []);
    $measureCards = static function (string $state = 'active') use ($pdo, $plants, $queryOwner): array {
        $selects = static fn(): int => (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
        $before = $selects();
        $cards = $plants->cards($queryOwner, 50, 0, '', $state);
        return [$cards, $selects() - $before];
    };
    [$empty, $emptySelects] = $measureCards();
    check($empty === [] && $emptySelects === 1, 'empty page only reads the plant list');
    $plants->create($queryOwner, 'probe_wish', 'Query wish');
    $pdo->exec("UPDATE plants SET is_wishlisted=1 WHERE user_id='card_query_owner' AND id='probe_wish'");
    [$wishes, $wishSelects] = $measureCards('wishlist');
    check(count($wishes) === 1 && $wishSelects === 2, 'wishlist reads plants and preview notes only');
    $plants->create($queryOwner, 'probe_0', 'Query card 0');
    [$unwatered, $unwateredSelects] = $measureCards();
    check(count($unwatered) === 1 && $unwateredSelects === 3 && $unwatered[0]['forecast']['state'] === 'empty',
        'active page without history also reads the account timezone for forecasts');
    $recordCare = $pdo->prepare('UPDATE plants SET care_state=? WHERE user_id=? AND id=?');
    for ($i = 0; $i < 50; $i++) {
        $id = 'probe_'.$i;
        if ($i > 0) $plants->create($queryOwner, $id, 'Query card '.$i);
        $notes->create($queryOwner, $id, 'preview', 'Synthetic preview', 0);
        $events->create($queryOwner, $id, 'watering_'.$i, 'watering', '2026-01-02');
        $recordCare->execute(['{"wateringLog":["2026-01-02"],"fertilizingLog":[],"soilCheckLog":[]}', $queryOwner, $id]);
        if ($i !== 0 && $i !== 49) continue;
        [$page, $selectCount] = $measureCards();
        check(count($page) === $i + 1 && $selectCount === 4, 'four batched SELECTs for a care page of '.($i+1).' cards');
        foreach ($page as $item) {
            $expected = 'watering_'.substr($item['id'], strlen('probe_'));
            if ($item['notesCount'] !== 1 || ($item['careEntries'][0]['id'] ?? null) !== $expected) {
                throw new RuntimeException('Each card must retain its note preview and owner-scoped event reference');
            }
        }
        check(true, 'note preview and operative event reference returned for every measured card');
    }
    $events->create('alpha','ficus','date_event','watering','2026-12-12');
    $events->create('alpha','ficus','instant_event','soilCheck','2026-12-12T23:59:59.123456Z',['condition'=>'wet','wateringAt'=>'2026-12-12']);
    $all=$events->list('alpha','ficus');check($all[0]['source_at']==='2026-12-12' && $all[0]['occurred_at']===null,'date-only event not converted to midnight instant');
    check($all[1]['occurred_at']==='2026-12-12 23:59:59.123456','timestamp microseconds preserved');
    $events->tombstone('alpha','ficus','date_event',1);check(count($events->list('alpha','ficus'))===1 && count($events->list('alpha','ficus',true))===2,'tombstones retain archive');
    check(count($events->list('beta','ficus',true))===0,'foreign history invisible');
    rejects(fn()=>$events->create('alpha','ficus','date_event','watering','2026-12-12'),'tombstone cannot be resurrected by duplicate create');
    rejects(fn()=>Validation::money('1000000000000.01'),'money overflow rejected',422);rejects(fn()=>Validation::day('2025-02-29'),'invalid calendar date rejected',422);
    rejects(fn()=>Validation::instant('2026-12-12T25:00:00Z'),'invalid clock rejected',422);
    rejects(fn()=>Connection::transaction($pdo,function()use($plants){$plants->create('alpha','rolledback','rollback');throw new RuntimeException('rollback');}),'transaction propagates failure');
    check($plants->get('alpha','rolledback')===null,'transaction actually rolls back inserted row');
    $plants->rename('alpha','ficus',1,'First edit');rejects(fn()=>(new PlantRepository($second))->rename('alpha','ficus',1,'Stale edit'),'second connection revision conflict',409);
    rejects(fn()=>$plants->get('alpha','ficus',true),'lock outside transaction rejected');
    $pdo->beginTransaction();$plants->get('alpha','ficus',true);$second->exec('SET innodb_lock_wait_timeout=1');
    try { (new PlantRepository($second))->rename('alpha','ficus',2,'blocked');throw new RuntimeException('Lock did not block'); }
    catch (PDOException $e) { check(($e->errorInfo[1]??0)===1205,'real second-connection row lock timeout'); } finally {$pdo->rollBack();}
    (new PlantRepository($second))->rename('alpha','ficus',2,'After unlock');check($plants->get('alpha','ficus')['revision']===3,'write succeeds after lock release');
    $passwords=new Passwords();$hash=$passwords->hash('synthetic long passphrase');check($passwords->verify('synthetic long passphrase',$hash) && !$passwords->verify('incorrect password',$hash),'standard password hashing and verification');
    rejects(fn()=>$passwords->hash('short'),'short password rejected',422);
    $sessions=new SessionRepository($pdo,$config);rejects(fn()=>$sessions->issue('alpha'),'pending account cannot receive active session',401);
    $pdo->exec("UPDATE users SET status='active' WHERE id='alpha'");$session=$sessions->issue('alpha');
    check($sessions->authenticate($session['token'])['user_id']==='alpha','session owner from database');
    $stored=$pdo->query('SELECT HEX(token_hash) FROM sessions')->fetchColumn();check(strtolower($stored)!==$session['token'] && strtolower($stored)===hash('sha256',$session['token']),'only session digest stored');
    check((int)$pdo->query('SELECT TIMESTAMPDIFF(DAY,created_at,idle_expires_at) FROM sessions')->fetchColumn()===7,'idle lifetime seven days');
    check((int)$pdo->query('SELECT TIMESTAMPDIFF(DAY,created_at,absolute_expires_at) FROM sessions')->fetchColumn()===30,'absolute lifetime thirty days');
    $auth=new AuthMiddleware($sessions,$config->origin);$cookies=[SessionRepository::COOKIE=>$session['token']];
    rejects(fn()=>$auth->authorize('POST',['origin'=>$config->origin],$cookies),'CSRF missing rejected',403);
    rejects(fn()=>$auth->authorize('POST',['origin'=>'https://evil.invalid','x-csrf-token'=>$session['csrf']],$cookies),'foreign Origin rejected',403);
    check($auth->authorize('POST',['origin'=>$config->origin,'x-csrf-token'=>$session['csrf']],$cookies)['id']==='alpha','owner authenticated with matching CSRF');
    $logs=[];$api=new Api($auth,new PlantService($plants),new RateLimiter($pdo),function(array $entry)use(&$logs){$logs[]=$entry;});
    $response=$api->handle('GET','/api/v1/plants',[],$cookies,['limit'=>'10']);check($response['status']===200 && count($response['body']['data'])===1,'API cards uses session owner');
    check($api->handle('GET','/api/v1/plants',[],$cookies,['userId'=>'beta'])['status']===422,'client cannot choose owner');
    check($api->handle('GET','/api/v1/plants',[],[])['status']===401,'anonymous API rejected');
    check($api->handle('GET','/api/v1/plants',[],[SessionRepository::COOKIE=>['malformed']])['status']===401,'malformed session cookie rejected without internal error');
    check($api->handle('POST','/api/v1/plants',[],$cookies)['status']===403,'API middleware applies CSRF');
    check($api->handle('GET','/api/v1/unknown',[],[])['status']===404,'unknown route rejected');
    check(count(array_diff(array_keys($logs[0]),['requestId','route','status','durationMs']))===0 && !str_contains(json_encode($logs),$session['token']),'logging whitelist excludes session and request body');
    check(strlen($response['headers']['X-Request-ID'])===32 && $response['headers']['Cache-Control']==='no-store','request ID and no-store response');
    $pdo->exec("UPDATE users SET auth_version=auth_version+1 WHERE id='alpha'");rejects(fn()=>$sessions->authenticate($session['token']),'auth_version revokes session',401);
    $session=$sessions->issue('alpha');$pdo->exec("UPDATE users SET status='blocked' WHERE id='alpha'");rejects(fn()=>$sessions->authenticate($session['token']),'blocked account rejected',401);
    $pdo->exec("UPDATE users SET status='active' WHERE id='alpha'");$pdo->exec('UPDATE sessions SET idle_expires_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6))');rejects(fn()=>$sessions->authenticate($session['token']),'idle expiry enforced',401);
    $session=$sessions->issue('alpha');$pdo->exec('UPDATE sessions SET absolute_expires_at=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6))');rejects(fn()=>$sessions->authenticate($session['token']),'absolute expiry enforced',401);
    $session=$sessions->issue('alpha');$sessions->revoke($session['token']);rejects(fn()=>$sessions->authenticate($session['token']),'explicit session revoke',401);
    $limiter=new RateLimiter($pdo);$bucket=Tokens::digest('synthetic-bucket');$limiter->consume($bucket,2,60);(new RateLimiter($second))->consume($bucket,2,60);rejects(fn()=>$limiter->consume($bucket,2,60),'DB-backed limiter across connections',429);
    require __DIR__.'/auth-scenarios.php';
    require __DIR__.'/auth-http.php';
    require __DIR__.'/plant-domain-scenarios.php';
    require __DIR__.'/care-scenarios.php';
    require __DIR__.'/plant-domain-concurrency.php';
    require __DIR__.'/care-extended.php';
    require __DIR__.'/plant-domain-performance.php';
    require __DIR__.'/care-dashboard-scale.php';
    require __DIR__.'/care-statistics.php';
    require __DIR__.'/projection-maintenance.php';
    require __DIR__.'/care-retention.php';
    require __DIR__.'/photo-tickets.php';
    require __DIR__.'/photo-preparation.php';
    require __DIR__.'/photo-drafts.php';
    require __DIR__.'/photo-references.php';
    require __DIR__.'/photo-http.php';
    require __DIR__.'/photo-cleanup.php';
    require __DIR__.'/photo-lifecycle.php';
    require __DIR__.'/photo-backup-integration.php';
    require __DIR__.'/account-export-scenarios.php';
    require __DIR__.'/statistics-performance.php';
    require __DIR__.'/plant-domain-http.php';
    (static function()use($db,$config,$authSessions,$security,$pdo,$repo,$users,$source,$mutations,$queue,$operator,$auth){
        require __DIR__.'/account-deletion-scenarios.php';
    })();
    // Exercise a genuinely interrupted DDL sequence in an isolated migration directory.
    $partial=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-migrations-'.bin2hex(random_bytes(6));mkdir($partial,0700);
    try {
        foreach (glob(dirname(__DIR__).'/migrations/*.sql') as $file) copy($file,$partial.'/'.basename($file));
        file_put_contents($partial.'/017_partial.sql','CREATE TABLE partial_probe(id INT PRIMARY KEY) ENGINE=InnoDB; INVALID DDL;');
        $runner=new Migrations($pdo,$partial);rejects(fn()=>$runner->apply(),'partial DDL failure reported');
        check($pdo->query("SELECT state FROM schema_migrations WHERE version=17")->fetchColumn()==='applying','partial DDL retains dirty marker');
        rejects(fn()=>$runner->apply(),'partial DDL never blindly reruns');
    } finally {
        foreach (glob($partial.'/*.sql') as $file) unlink($file);
        rmdir($partial);
    }
    echo "SQL integration: $count assertions passed.\n";
} finally {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if (isset($second) && $second->inTransaction()) $second->rollBack();
    // Name is generated here and never read from application configuration.
    $admin->exec("DROP DATABASE `$database`");
}
