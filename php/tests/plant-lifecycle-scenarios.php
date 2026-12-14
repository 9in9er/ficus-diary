<?php
declare(strict_types=1);
// Reuses the isolated collection harness, sessions, API factory and disposable DB.
$lifecycleStart=$count;$db->execute('UPDATE users SET plant_limit_override=NULL WHERE id=?',['collection_owner']);$db->execute('DELETE FROM rate_buckets');
$repo->create('collection_owner','life_matrix','Lifecycle matrix','0.10','2026-03-29');
(new Ficus\Next\NoteRepository($pdo))->create('collection_owner','life_matrix','life_note','Retained note',0);
(new Ficus\Next\EventRepository($pdo))->create('collection_owner','life_matrix','life_archive','watering','2026-03-28');
for($flags=0;$flags<32;$flags++){
    $wish=(int)(bool)($flags&1);$sold=($flags&2)?'2026-03-30':null;$pin=(int)(bool)($flags&4);$hidden=(int)(bool)($flags&8);$replant=(int)(bool)($flags&16);
    $db->execute('DELETE FROM rate_buckets');
    $db->execute('UPDATE plants SET is_wishlisted=?,sold_at=?,sale_price=?,pinned=?,hidden=?,replanted=?,deleted_at=NULL,photo_key=?,photo_thumb_key=?,photo_generation=9,care_state=?,revision=revision+1 WHERE id=?',[$wish,$sold,$sold===null?null:'0.30',$pin,$hidden,$replant,'synthetic/life.webp','synthetic/life-thumb.webp','{"wateringLog":["2026-03-28"],"fertilizingLog":[],"soilCheckLog":[]}','life_matrix']);
    $before=$request('GET','/api/v1/plants/life_matrix')['body']['data'];
    $trash=$request('POST','/api/v1/plants/life_matrix/trash',[],$before['revision']);
    $trashed=$request('GET','/api/v1/plants/life_matrix')['body']['data'];
    check($trash['status']===200&&$trashed['deletedAt']!==null&&!$trashed['pinned']&&!$trashed['hidden'],'trash clears pin/hidden combination '.$flags);
    $restore=$request('POST','/api/v1/plants/life_matrix/restore',[],$trashed['revision']);$after=$request('GET','/api/v1/plants/life_matrix')['body']['data'];
    check($restore['status']===200&&$after['deletedAt']===null&&$after['isWishlisted']===(bool)$wish&&$after['soldAt']===$sold&&$after['replanted']===(bool)$replant,'restore preserves independent business flags '.$flags);
    check($after['photoKey']==='synthetic/life.webp'&&$after['photoGeneration']===9&&$after['notes'][0]['text']==='Retained note'&&$after['wateringLog']===['2026-03-28']&&$after['price']==='0.10'&&count((new Ficus\Next\EventRepository($pdo))->list('collection_owner','life_matrix'))===1,'restore preserves assets/notes/care/archive/acquisition '.$flags);
    $page=$request('GET','/api/v1/plants',[],null,['state'=>$wish?'wishlist':($sold?'sold':'active'),'hidden'=>'all','search'=>'Lifecycle matrix'])['body']['data'];
    check(count($page['items'])===1&&$page['items'][0]['id']==='life_matrix','restored membership priority '.$flags);
}
$db->execute('DELETE FROM rate_buckets');
$created=$request('POST','/api/v1/plants',['name'=>'Lifecycle wish','isWishlisted'=>true,'price'=>'0.10','description'=>'Retain description','links'=>['https://example.invalid/plant']]);
$lifeId=$created['body']['data']['id'];$lifePath='/api/v1/plants/'.$lifeId;
$db->execute('UPDATE plants SET photo_key=?,photo_generation=7 WHERE id=?',['synthetic/original.webp',$lifeId]);
$request('POST',$lifePath.'/notes',['text'=>'Lifecycle retained note']);$before=$request('GET',$lifePath)['body']['data'];$used=$request('GET','/api/v1/plants/quota')['body']['data']['used'];
(new Ficus\Next\EventRepository($pdo))->create('collection_owner',$lifeId,'life_sale_archive','watering','2026-03-28');
$acquire=$request('POST',$lifePath.'/acquire',['acquiredAt'=>'2026-03-29'],$before['revision']);$acquired=$request('GET',$lifePath)['body']['data'];
check($acquire['status']===200&&$acquired['id']===$lifeId&&!$acquired['isWishlisted']&&$acquired['price']==='0.10'&&$acquired['acquiredAt']==='2026-03-29','acquire keeps ID/raw price and exact acquisition day');
check($acquired['description']==='Retain description'&&$acquired['links']===['https://example.invalid/plant']&&$acquired['notesCount']===1&&$acquired['photoKey']==='synthetic/original.webp','acquire retains user content and photo refs');
check($request('GET','/api/v1/plants/quota')['body']['data']['used']===$used,'acquire does not create an extra resource');
$saleKey=['idempotency-key'=>'lifecycle_sale_replay'];$saleBody=['soldAt'=>'2026-03-30','salePrice'=>'0.30'];
$sale=$request('POST',$lifePath.'/sale',$saleBody,$acquired['revision'],[],null,$saleKey);$again=$request('POST',$lifePath.'/sale',$saleBody,$acquired['revision'],[],null,$saleKey);
check($sale['status']===200&&$again['body']['data']===$sale['body']['data'],'sale replay returns original revision without duplicate change');
$summary=$request('GET','/api/v1/plants/sales-summary')['body']['data'];check($summary['count']===1&&$summary['revenue']==='0.30'&&$summary['purchase']==='0.10'&&$summary['difference']==='0.20','finance exact decimal aggregates without client sums');
$current=$request('GET',$lifePath)['body']['data'];$request('POST',$lifePath.'/trash',[],$current['revision']);$summary=$request('GET','/api/v1/plants/sales-summary')['body']['data'];check($summary['count']===0&&$summary['revenue']==='0.00','trash excludes sold item from financial totals');
$current=$request('GET',$lifePath)['body']['data'];$request('POST',$lifePath.'/restore',[],$current['revision']);$restored=$request('GET',$lifePath)['body']['data'];
check($restored['soldAt']==='2026-03-30'&&$restored['salePrice']==='0.30','restore is not cancel-sale');
check($request('GET','/api/v1/plants/sales-summary')['body']['data']['revenue']==='0.30','restore restores financial membership');
$cancel=$request('DELETE',$lifePath.'/sale',[],$restored['revision']);$current=$request('GET',$lifePath)['body']['data'];
check($cancel['status']===200&&$current['id']===$lifeId&&$current['soldAt']===null&&$current['salePrice']===null&&$current['price']==='0.10'&&$current['acquiredAt']==='2026-03-29','cancel-sale clears only sale data and retains acquisition');
check($current['notesCount']===1&&$current['photoGeneration']===7&&$current['photoKey']==='synthetic/original.webp'&&count((new Ficus\Next\EventRepository($pdo))->list('collection_owner',$lifeId))===1,'cancel-sale retains notes/photo references/care archive');
check($request('GET','/api/v1/plants/sales-summary')['body']['data']['count']===0,'cancel-sale invalidates financial totals');
check($request('POST',$lifePath.'/trash',[],$current['revision'],[],$other)['status']===404,'foreign lifecycle operation is not disclosed');
check($request('DELETE',$lifePath,[],$current['revision'])['body']['error']['code']==='permanent_delete_disabled','permanent delete remains gated');
check((int)$db->execute('SELECT COUNT(*) FROM file_cleanup_intents')->fetchColumn()===0,'trash/restore/sale never enqueue physical cleanup');
echo 'Plant lifecycle scenarios: '.($count-$lifecycleStart)." assertions passed.\n";
