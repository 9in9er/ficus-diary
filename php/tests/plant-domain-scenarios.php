<?php
declare(strict_types=1);
use Ficus\Next\{Api,AuthMiddleware,CollectionService,DomainApi,DomainConfig,DomainMutations,NoteService,PlantDomainService,PlantRepository,RateLimiter,ReadOnlyForecast,SessionRepository,SettingsService,Tokens,UserRepository};

$startCount=$count;
foreach(json_decode(file_get_contents(__DIR__.'/fixtures/forecast-sort.json'),true,512,JSON_THROW_ON_ERROR)as $i=>$fixture){
    $now=(new DateTimeImmutable($fixture['now']))->setTimezone(new DateTimeZone($fixture['zone']));$forecast=ReadOnlyForecast::calculate($fixture['plant'],$now);
    if($forecast!==$fixture['expected'])throw new RuntimeException('Read-only forecast parity fixture '.$i);
}
check(true,'96 TS-derived deadline fixtures match across UTC Moscow Los Angeles and DST');
(new UserRepository($pdo))->create('domain_owner','domain@example.invalid');(new UserRepository($pdo))->create('domain_other','domain-other@example.invalid');
$db->execute("UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP(6) WHERE id IN ('domain_owner','domain_other')");
$domainSession=$authSessions->issue('domain_owner');$otherSession=$authSessions->issue('domain_other');
$domainPolicy=new DomainConfig(permanentDelete:true);$mutations=new DomainMutations($db,$authSessions);$repo=new PlantRepository($pdo);
$plantDomain=new PlantDomainService($db,$repo,$mutations,$config,$domainPolicy);$collection=new CollectionService($db,$repo,$plantDomain);$noteDomain=new NoteService($db,$plantDomain,$mutations,$domainPolicy);$settingDomain=new SettingsService($db,$mutations);
$domainApi=new DomainApi(new AuthMiddleware($authSessions,$config->origin),$authSessions,new RateLimiter($pdo),$security,$plantDomain,$collection,$noteDomain,$settingDomain);
$domainLogs=[];$domainApp=new Api(new AuthMiddleware($authSessions,$config->origin),new \Ficus\Next\PlantService($repo),new RateLimiter($pdo),function($entry)use(&$domainLogs){$domainLogs[]=$entry;},null,$domainApi);
function domainRequest(string $method,string $path,array $body=[],?int $revision=null,?string $key=null,?array $session=null,array $query=[],array $headers=[]):array{
    global $domainApp,$domainSession,$config;
    $session??=$domainSession;$h=['content-type'=>'application/json','origin'=>$config->origin,'x-csrf-token'=>$session['csrf'],'idempotency-key'=>$key??('test_'.bin2hex(random_bytes(12)))];if($revision!==null)$h['if-match']=(string)$revision;
    return $domainApp->handle($method,$path,array_replace($h,$headers),[SessionRepository::COOKIE=>$session['token']],$query,$method==='GET'?'':json_encode((object)$body,JSON_THROW_ON_ERROR));
}
$key='create_idempotency_001';$created=domainRequest('POST','/api/v1/plants',['name'=>'Фикус 🌿','price'=>'0','acquiredAt'=>'2024-02-29','description'=>"Описание\nдве строки",'links'=>['example.invalid/item']],null,$key);
check($created['status']===201,'plant create API succeeds');$id=$created['body']['data']['id'];$path='/api/v1/plants/'.$id;
$again=domainRequest('POST','/api/v1/plants',['links'=>['example.invalid/item'],'description'=>"Описание\nдве строки",'acquiredAt'=>'2024-02-29','price'=>'0','name'=>'Фикус 🌿'],null,$key);
check($again['status']===201&&$again['body']['data']===$created['body']['data'],'same create key reordered JSON returns same ID');
check(domainRequest('POST','/api/v1/plants',['name'=>'Different'],null,$key)['status']===409,'idempotency key cannot be reused with different body');
$plant=domainRequest('GET',$path)['body']['data'];check($plant['price']==='0.00'&&$plant['acquiredAt']==='2024-02-29'&&$plant['description']==="Описание\nдве строки"&&$plant['links']===['https://example.invalid/item'],'zero money date Unicode description links round-trip');
check(isset($plant['wateringLog'],$plant['soilCheckLog'])&&$plant['wateringLog']===[],'new plant DTO initializes bounded care projection');
foreach(['userId'=>'domain_other','photoKey'=>'untrusted','id'=>'untrusted','revision'=>20,'wateringLog'=>[],'soldAt'=>'2026-01-01','isWishlisted'=>true]as $field=>$value)check(domainRequest('PATCH',$path,[$field=>$value],1)['status']===422,'generic PATCH rejects protected '.$field);
check(domainRequest('POST','/api/v1/plants',['name'=>'No key'],null,null,null,[],['idempotency-key'=>''])['status']===422,'mutation requires idempotency key');
$patch=domainRequest('PATCH',$path,['name'=>'Новое имя','pinned'=>true,'hidden'=>true,'replanted'=>true,'price'=>null,'acquiredAt'=>''],1);
check($patch['status']===200&&$patch['body']['data']['revision']===2,'patch bumps revision');
check(domainRequest('PATCH',$path,['name'=>'Stale'],1)['status']===409,'stale plant revision conflicts');
$plant=domainRequest('GET',$path)['body']['data'];check($plant['price']===null&&$plant['acquiredAt']===null&&$plant['pinned']&&$plant['hidden']&&$plant['replanted'],'optional values and independent flags preserved');
check(domainRequest('GET',$path,[],null,null,$otherSession)['status']===404&&domainRequest('PATCH',$path,['name'=>'Foreign'],2,null,$otherSession)['status']===404,'foreign plant read/write indistinguishable from missing');
check(domainRequest('POST',$path.'/trash',[],2,null,null,[],['origin'=>'https://evil.invalid'])['status']===403,'domain mutation rejects foreign Origin');
check(domainRequest('POST',$path.'/trash',[],2,null,null,[],['x-csrf-token'=>''])['status']===403,'domain mutation rejects missing CSRF');
$noteKey='note_idempotency_001';$note=domainRequest('POST',$path.'/notes',['text'=>"Многострочная 🌱\n<script>alert(1)</script>"],null,$noteKey);$noteId=$note['body']['data']['id'];
check($note['status']===201&&domainRequest('POST',$path.'/notes',['text'=>"Многострочная 🌱\n<script>alert(1)</script>"],null,$noteKey)['body']['data']===$note['body']['data'],'note append idempotent');
$notePath=$path.'/notes/'.$noteId;$edit=domainRequest('PATCH',$notePath,['text'=>'Edited plain text'],1);check($edit['status']===200&&domainRequest('PATCH',$notePath,['text'=>'Stale note'],1)['status']===409,'note edit has independent revision fence');
check(domainRequest('DELETE',$notePath,[],2,null,$otherSession)['status']===404,'foreign note parent inaccessible');
for($i=0;$i<4;$i++)domainRequest('POST',$path.'/notes',['text'=>'Дополнительная '.$i]);
$notes=domainRequest('GET',$path.'/notes')['body']['data'];$plant=domainRequest('GET',$path)['body']['data'];
check($notes['total']===5&&count($plant['notes'])===3&&$plant['notesCount']===5,'full notes separate from latest-three card projection');
check($notes['items'][0]['id']===$noteId&&$notes['items'][0]['text']==='Edited plain text','note original ordinal and ID stable across edit');
check(domainRequest('DELETE',$notePath,[],2)['status']===200,'note delete succeeds');
check(domainRequest('GET',$path.'/notes',[],null,null,null,['limit'=>'2','offset'=>'1'])['body']['data']['total']===4,'notes pagination reports full total');
// Settings are deliberate preference opt-in, not an automatic localStorage dump.
$settings=domainRequest('GET','/api/v1/settings')['body']['data'];check($settings['revision']===0,'missing settings read has revision zero');
check(domainRequest('PATCH','/api/v1/settings',['timezone'=>'Europe/Moscow','preferences'=>['plantsGridColumns'=>8,'wishlistGridColumns'=>3,'plantsMobileCompact'=>true,'plantsSortMode'=>'check','plantsSortDirection'=>'desc','wishlistSortDirection'=>'asc']],0)['status']===200,'validated desktop and mobile preferences saved together');
$saved=(array)domainRequest('GET','/api/v1/settings')['body']['data']['preferences'];
check($saved['plantsSortDirection']==='desc'&&$saved['wishlistSortDirection']==='asc','separate collection and wishlist directions persist');
check(domainRequest('PATCH','/api/v1/settings',['preferences'=>['plantsGridColumns'=>7]],1)['status']===422,'invalid grid value rejected without reinterpretation');
check(domainRequest('PATCH','/api/v1/settings',['preferences'=>['sessionToken'=>'secret']],1)['status']===422,'local storage auth fields never become preferences');
check(domainRequest('PATCH','/api/v1/settings',['preferences'=>['plantsGridColumns'=>4]],0)['status']===409,'settings stale revision rejected');
// Wishlist acquisition keeps the same record and all non-reset fields.
$wish=domainRequest('POST','/api/v1/plants',['name'=>' Желание ','isWishlisted'=>true,'price'=>'1 234,50 ₽','description'=>' сорт ','links'=>['https://example.invalid/wish']]);$wishId=$wish['body']['data']['id'];$wishPath='/api/v1/plants/'.$wishId;
$db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,pinned=1,hidden=1,replanted=1 WHERE id=?',['synthetic/original.webp','synthetic/thumb.webp',$wishId]);
(new \Ficus\Next\EventRepository($pdo))->create('domain_owner',$wishId,'historical_watering','watering','2026-03-01');
$db->execute('UPDATE plants SET care_state=? WHERE id=?',['{"wateringLog":["2026-03-01"],"fertilizingLog":[],"soilCheckLog":[]}',$wishId]);
$wishNote=domainRequest('POST',$wishPath.'/notes',['text'=>'Сохранить заметку']);$rev=$wishNote['body']['data']['plantRevision'];
$acquire=domainRequest('POST',$wishPath.'/acquire',['acquiredAt'=>'2026-03-29'],$rev);$got=domainRequest('GET',$wishPath)['body']['data'];
check($acquire['status']===200&&!$got['isWishlisted']&&$got['acquiredAt']==='2026-03-29'&&$got['photoKey']==='synthetic/original.webp'&&$got['notesCount']===1,'acquire preserves ID photo notes and calendar day');
check($got['price']==='1 234,50 ₽'&&$got['description']==='сорт'&&count($got['links'])===1&&!$got['pinned']&&!$got['hidden']&&!$got['replanted'],'acquire preserves raw wishlist price and resets only existing flags');
$saleKey=Tokens::generate();$sale=domainRequest('POST',$wishPath.'/sale',['soldAt'=>'2026-12-13','salePrice'=>'2000.01'],$got['revision'],$saleKey);
check($sale['status']===200&&domainRequest('POST',$wishPath.'/sale',['soldAt'=>'2026-12-13','salePrice'=>'2000.01'],$got['revision'],$saleKey)['body']['data']===$sale['body']['data'],'sale retry changes state only once');
$summary=domainRequest('GET','/api/v1/plants/sales-summary')['body']['data'];check($summary['count']===1&&$summary['revenue']==='2000.01'&&$summary['purchase']==='1234.50'&&$summary['difference']==='765.51','sales exact DECIMAL aggregation includes parsed wishlist acquisition');
$sold=domainRequest('GET',$wishPath)['body']['data'];check($sold['acquiredAt']==='2026-03-29'&&$sold['notesCount']===1&&$sold['photoThumbKey']==='synthetic/thumb.webp'&&!$sold['pinned']&&!$sold['hidden'],'sale preserves purchase notes photo and clears flags');
check($sold['wateringLog']===['2026-03-01']&&count((new \Ficus\Next\EventRepository($pdo))->list('domain_owner',$wishId))===1,'sale and wishlist acquisition retain operative and archived care history');
$trashKey=Tokens::generate();$trashed=domainRequest('POST',$wishPath.'/trash',[],$sold['revision'],$trashKey);
check($trashed['status']===200&&domainRequest('POST',$wishPath.'/trash',[],$sold['revision'],$trashKey)['body']['data']===$trashed['body']['data'],'trash retry idempotent');
$restored=domainRequest('POST',$wishPath.'/restore',[],$trashed['body']['data']['revision']);$got=domainRequest('GET',$wishPath)['body']['data'];check($restored['status']===200&&$got['soldAt']==='2026-12-13'&&$got['deletedAt']===null,'restore returns sold plant to sold section');
$cancel=domainRequest('DELETE',$wishPath.'/sale',[],$got['revision']);$got=domainRequest('GET',$wishPath)['body']['data'];check($cancel['status']===200&&$got['soldAt']===null&&$got['salePrice']===null,'cancel sale restores unsold state without losing acquisition');
$againTrash=domainRequest('POST',$wishPath.'/trash',[],$got['revision']);$delete=domainRequest('DELETE',$wishPath,[],$againTrash['body']['data']['revision']);
check($delete['status']===200&&domainRequest('GET',$wishPath)['status']===404,'gated permanent delete works in synthetic environment');
$intent=$db->execute('SELECT * FROM file_cleanup_intents WHERE owner_id=? AND plant_id=?',['domain_owner',$wishId])->fetch();$refs=json_decode($intent['reference_snapshot'],true);
check($intent['state']==='held'&&$refs['photoKey']==='synthetic/original.webp'&&$refs['photoThumbKey']==='synthetic/thumb.webp','permanent delete preserves file ownership references in held queue');
check(count((new \Ficus\Next\EventRepository($pdo))->list('domain_owner',$wishId,true))===0,'archive rows removed only on explicit gated permanent deletion');
$newWish=domainRequest('POST','/api/v1/plants',['name'=>'Корзина желания','isWishlisted'=>true]);$wPath='/api/v1/plants/'.$newWish['body']['data']['id'];$tr=domainRequest('POST',$wPath.'/trash',[],1);$r=domainRequest('POST',$wPath.'/restore',[],$tr['body']['data']['revision']);
check(domainRequest('GET',$wPath)['body']['data']['isWishlisted']===true,'restore preserves wishlist status');
// Quota includes trash, wishlist and sold; editing existing rows is never blocked.
$used=$plantDomain->usage('domain_owner')['used'];$db->execute('UPDATE users SET plant_limit_override=? WHERE id=?',[$used,'domain_owner']);
check(domainRequest('POST','/api/v1/plants',['name'=>'Over quota'])['status']===429,'all-status plant quota enforced');
$current=domainRequest('GET',$path)['body']['data'];check(domainRequest('PATCH',$path,['description'=>'Allowed at quota'],$current['revision'])['status']===200,'quota does not block existing edits');
$db->execute("UPDATE users SET plant_limit_override=NULL WHERE id='domain_owner'");
$db->execute('UPDATE plants SET care_state=?,care_history_revision=7,watering_settings=?,watering_check_override=? WHERE id=?',[
    '{"wateringLog":["2026-03-01","2026-03-08"],"fertilizingLog":["2026-03-02"],"soilCheckLog":[]}',
    '{"mode":"smart"}','{"until":"2026-03-10","wateringAt":"2026-03-08","reason":"postponed","createdAt":"2026-03-09T12:00:00.000Z"}',$id]);
$p=$plantDomain->get('domain_owner',$id);$change=domainRequest('PATCH',$path,['wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>2]],$p['revision']);$p=$plantDomain->get('domain_owner',$id);
check($change['status']===200&&$p['wateringSettings']['fixedIntervalDays']===2&&$p['wateringCheckOverride']===null&&$p['wateringLog']===['2026-03-01','2026-03-08']&&$p['careHistoryRevision']===7,'care settings clear current override without changing operative logs or archive revision');
$db->execute('UPDATE plants SET watering_settings=?,watering_check_override=? WHERE id=?',['{"mode":"fixed","fixedIntervalDays":7.0}','{"until":"2026-03-10","wateringAt":"2026-03-08","reason":"postponed","createdAt":"2026-03-09T12:00:00.000Z"}',$id]);
$p=$plantDomain->get('domain_owner',$id);domainRequest('PATCH',$path,['wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>7]],$p['revision']);
check($plantDomain->get('domain_owner',$id)['wateringCheckOverride']!==null,'JSON 7.0 and integer 7 settings do not spuriously clear override');
$db->execute('DELETE FROM rate_buckets');
foreach(['0.10','0.20']as $i=>$amount){$new=domainRequest('POST','/api/v1/plants',['name'=>'Exact cents '.$i,'price'=>'0']);$newPath='/api/v1/plants/'.$new['body']['data']['id'];domainRequest('POST',$newPath.'/sale',['soldAt'=>'2026-12-13','salePrice'=>$amount,'fields'=>['description'=>'Edited with sale','price'=>'0']],1);}
$sum=$plantDomain->sales('domain_owner');check($sum['revenue']==='0.30'&&$sum['difference']==='0.30'&&$sum['incomplete']===0,'0.10 plus 0.20 sums exactly without floating point');
$quotaCli=cliAuth(['plant-quota','--uid=domain_owner','--limit=2000'],$environment);check($quotaCli['exit']===0&&$plantDomain->usage('domain_owner')['limit']===2000,'trusted CLI applies individual quota override');
$quotaCli=cliAuth(['plant-quota','--uid=domain_owner','--limit=default'],$environment);check($quotaCli['exit']===0&&$plantDomain->usage('domain_owner')['limit']===$config->plantLimit,'trusted CLI restores global quota policy');
$db->execute('DELETE FROM rate_buckets');
echo 'Plant-domain scenarios: '.($count-$startCount)." checks complete.\n";
