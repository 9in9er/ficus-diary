<?php
declare(strict_types=1);
use Ficus\Next\{SessionRepository,UserRepository};
foreach([100,500,1000]as $size){
    $owner='bench_'.$size;(new UserRepository($pdo))->create($owner,$owner.'@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id=?",[$owner]);
    $insert=$pdo->prepare("INSERT INTO plants(id,user_id,name,price,acquired_at,created_at,pinned,hidden,replanted,links,care_state,watering_settings,source_data) VALUES (?,?,?,?,'2026-01-01','2026-01-01 00:00:00',?,?,?,'[]',?,? ,?)");
    $noteInsert=$pdo->prepare("INSERT INTO notes(user_id,plant_id,id,body,ordinal,created_at,source_data) VALUES (?,?,?,?,?,'2026-01-01 00:00:00','{}')");
    $pdo->beginTransaction();
    try{for($i=0;$i<$size;$i++){
        $pid=$owner.'_'.str_pad((string)$i,4,'0',STR_PAD_LEFT);$log=$i%3===0?['2026-11-01','2026-11-08','2026-11-15','2026-11-22']:[];
        $insert->execute([$pid,$owner,'Растение '.str_pad((string)$i,4,'0',STR_PAD_LEFT),'0.10',(int)($i===$size-1),(int)($i%10===0),(int)($i%7===0),json_encode(['wateringLog'=>$log,'fertilizingLog'=>[],'soilCheckLog'=>[]]),'{"mode":"smart"}',json_encode(['legacyBlob'=>str_repeat('x',4096)])]);
        for($n=0;$n<5;$n++)$noteInsert->execute([$owner,$pid,'n_'.$n,'Синтетическая заметка '.$n,$n]);
    }$pdo->commit();}catch(Throwable $e){$pdo->rollBack();throw $e;}
    $session=$authSessions->issue($owner);$times=[];$selects=[];$bytes=0;
    for($run=0;$run<3;$run++){
        $before=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];$tick=hrtime(true);
        $response=domainRequest('GET','/api/v1/plants',[],null,null,$session,['limit'=>'100','hidden'=>'all','sort'=>'date']);
        $times[]=(hrtime(true)-$tick)/1000000;$after=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];$selects[]=$after-$before;$bytes=strlen(json_encode($response['body'],JSON_UNESCAPED_UNICODE));
        check($response['status']===200&&$response['body']['data']['total']===$size&&count($response['body']['data']['items'])===100,'collection '.$size.' returns paginated DTO and full total');
    }
    sort($times);echo 'BENCH '.json_encode(['plants'=>$size,'selects'=>$selects,'responseBytes'=>$bytes,'medianMs'=>round($times[1],2)],JSON_THROW_ON_ERROR)."\n";
    // Collection: filtered total and rows, notes, operative references, quota (two),
    // account timezone, archive totals and one scan of active care projections.
    $before = (int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    $direct = $collection->list($owner, ['limit'=>'100','hidden'=>'all','sort'=>'date']);
    $after = (int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    check($after - $before === 9 && isset($direct['navigation']['attention']), 'collection '.$size.' uses nine batched reads');
    // Route adds one session lookup and two rate-limit SELECTs.
    check($selects === [12,12,12], 'collection '.$size.' route adds only fixed session and rate-limit reads');
    $last=$size-1;$search=domainRequest('GET','/api/v1/plants',[],null,null,$session,['search'=>str_pad((string)$last,4,'0',STR_PAD_LEFT),'hidden'=>'all']);
    check($search['body']['data']['total']===1&&$search['body']['data']['items'][0]['pinned'],'global search finds pinned match outside an initial page');
    $first=$collection->list($owner,['limit'=>'1','hidden'=>'all','sort'=>'name']);check($first['items'][0]['pinned'],'pin precedence preserved before name sorting');
    $hidden=$collection->list($owner,['limit'=>'100','hidden'=>'only']);check($hidden['total']===(int)ceil($size/10),'hidden filter works before pagination');
    $offset=$collection->list($owner,['limit'=>'1','offset'=>'100','hidden'=>'all']);check(($size===100&&count($offset['items'])===0)||($size>100&&count($offset['items'])===1),'offset boundary stable');
    $selectBefore=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];$tick=hrtime(true);
    $dueResponse=domainRequest('GET','/api/v1/plants',[],null,null,$session,['sort'=>'check','due'=>'true','hidden'=>'all','asOf'=>'2026-12-12T12:00:00.000Z','timezone'=>'Europe/Moscow']);$due=$dueResponse['body']['data'];
    $dueMs=(hrtime(true)-$tick)/1000000;$selectAfter=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    echo 'BENCH_DUE '.json_encode(['plants'=>$size,'selects'=>$selectAfter-$selectBefore,'responseBytes'=>strlen(json_encode($dueResponse['body'],JSON_UNESCAPED_UNICODE)),'elapsedMs'=>round($dueMs,2)],JSON_THROW_ON_ERROR)."\n";
    check($due['total']===(int)ceil($size/3)&&count($due['items'])<=50,'global check-date sort and due filter use complete operative projection');
    check(!str_contains(json_encode($response['body']),'legacyBlob')&&!str_contains(json_encode($response['body']),'source_data'),'compact DTO excludes preserved migration envelopes');
}
(new UserRepository($pdo))->create('locale_owner','locale@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id='locale_owner'");
foreach(['Zebra','Ясень','Азалия','Ель','Ёлка']as $i=>$name)$repo->create('locale_owner','locale_'.$i,$name);
$locale=$collection->list('locale_owner',['sort'=>'name']);
check(array_column($locale['items'],'name')===['Азалия','Ёлка','Ель','Ясень','Zebra'],'Russian collation preserves Cyrillic-first mixed-name ordering');
$db->execute("UPDATE plants SET deleted_at='2026-03-01 00:00:00' WHERE id='locale_1'");$db->execute("UPDATE plants SET deleted_at='2026-03-02 00:00:00' WHERE id='locale_2'");
$trash=$collection->list('locale_owner',['state'=>'trash','sort'=>'check']);check(array_column($trash['items'],'id')===['locale_2','locale_1'],'trash keeps deletion ordering when an active-view check sort remains selected');

$ascending=$collection->list('locale_owner',['state'=>'trash','direction'=>'asc']);
check(array_column($ascending['items'],'id')===['locale_1','locale_2'],'trash direction');
rejects(fn()=>$collection->list('locale_owner',['direction'=>'other']),'direction allowlist',422);
foreach(['asc','desc'] as $direction){
    $query=['sort'=>'name','direction'=>$direction,'hidden'=>'all','search'=>'Растение'];
    $all=$collection->list('bench_100',$query+['limit'=>'100']);
    $ids=array_column($all['items'],'id');
    $paged=[];
    for($offset=0;$offset<$all['total'];$offset+=13){
        $part=$collection->list('bench_100',$query+['limit'=>'13','offset'=>(string)$offset]);
        array_push($paged,...array_column($part['items'],'id'));
    }
    check($ids===$paged&&$ids[0]==='bench_100_0099'&&$ids[1]===($direction==='asc'?'bench_100_0000':'bench_100_0098'),'global search, pin and page order '.$direction);
    $ranked=$collection->list('bench_100',['sort'=>'check','direction'=>$direction,'hidden'=>'all','limit'=>'100']);
    $deadlines=array_column(array_column($ranked['items'],'forecast'),'daysUntilCheck');
    check($deadlines[1]!==null&&end($deadlines)===null,'missing forecasts last '.$direction);
}

$db->execute("UPDATE plants SET is_wishlisted=1 WHERE id IN ('locale_0','locale_3')");
$wish=$collection->list('locale_owner',['state'=>'wishlist','sort'=>'name','direction'=>'desc']);
check(array_column($wish['items'],'id')===['locale_0','locale_3'],'wishlist reverse collation');
$db->execute("UPDATE plants SET deleted_at=NULL,sold_at='2026-03-01',sale_price=50 WHERE id='locale_1'");
$db->execute("UPDATE plants SET deleted_at=NULL,sold_at='2026-03-02',sale_price=100 WHERE id='locale_2'");
foreach(['priceAsc','recent'] as $criterion){
    foreach(['asc','desc'] as $direction){
        $sold=$collection->list('locale_owner',['state'=>'sold','sort'=>$criterion,'direction'=>$direction]);
        check(array_column($sold['items'],'id')===($direction==='asc'?['locale_1','locale_2']:['locale_2','locale_1']),'sale order '.$criterion.' '.$direction);
    }
}
