<?php
declare(strict_types=1);
$history=new \Ficus\Next\CareHistory($db,$security);$budget=new \Ficus\Next\StatisticsRead($db);$stats=new \Ficus\Next\CareStatistics($db,$budget);
$fixtures=json_decode(file_get_contents(__DIR__.'/fixtures/care-statistics.json'),true,512,JSON_THROW_ON_ERROR);
function closeStats(mixed $actual,mixed $expected):bool{
    if(is_numeric($actual)&&is_numeric($expected))return abs((float)$actual-(float)$expected)<1e-8;
    if(is_object($actual))$actual=(array)$actual;if(is_object($expected))$expected=(array)$expected;
    if(is_array($actual)&&is_array($expected)){if(count($actual)!==count($expected))return false;foreach($expected as $k=>$v)if(!array_key_exists($k,$actual)||!closeStats($actual[$k],$v))return false;return true;}return $actual===$expected;
}
foreach($fixtures as $n=>$fixture){
    $batchOwner='stat_batch_'.$n;(new \Ficus\Next\UserRepository($pdo))->create($batchOwner,$batchOwner.'@example.invalid');(new \Ficus\Next\SettingsRepository($pdo))->create($batchOwner,$fixture['zone'],[]);
    $pdo->beginTransaction();try{foreach($fixture['batch']['plants']as $p)$repo->create($batchOwner,$batchOwner.'_'.$p['id'],'Synthetic batched statistics');foreach($fixture['batch']['events']as $e)(new \Ficus\Next\EventRepository($pdo))->create($batchOwner,$batchOwner.'_'.$e['plantId'],$e['id'],$e['type'],$e['at'],$e['type']==='soilCheck'?['condition'=>$e['condition'],'wateringAt'=>null]:[]);$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    $batched=$stats->get($batchOwner,$fixture['batch']['query']);
    foreach(['watering','fertilizing'] as $type)check($batched['counts'][$type]===$fixture['batch']['expected']['counts'][$type],'collection multi-parent actual care counts '.$n.' '.$type);
    check(!array_key_exists('median',$batched)&&!array_key_exists('intervalChart',$batched),'collection omits removed interval aggregates '.$n);
    $owner='stat_owner_'.$n;(new \Ficus\Next\UserRepository($pdo))->create($owner,$owner.'@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id=?",[$owner]);(new \Ficus\Next\SettingsRepository($pdo))->create($owner,$fixture['zone'],[]);
    $ids=[];foreach($fixture['plants']as $p){$id=$owner.'_'.$p['id'];$ids[$p['id']]=$id;$price=$p['price']??null;if($p['id']==='b')$price='1234.50';if($p['id']==='wish')$price=null;
        $repo->create($owner,$id,'Synthetic statistics',$price===null?null:number_format((float)$price,2,'.',''),$p['acquiredAt']??null);
        $db->execute('UPDATE plants SET price_raw=?,sale_price=?,sold_at=?,deleted_at=?,is_wishlisted=?,hidden=? WHERE id=?',[json_encode($p['price']??null),$p['salePrice']??null,$p['soldAt']??null,$p['deletedAt']??null,(int)($p['isWishlisted']??false),(int)($p['hidden']??false),$id]);
    }
    foreach($fixture['events']as $e){$valid=\Ficus\Next\ReadOnlyForecast::validWater($e['at']);$date=strlen($e['at'])===10;$day=$valid?(new DateTimeImmutable($e['at'],new DateTimeZone($fixture['zone'])))->setTimezone(new DateTimeZone($fixture['zone']))->format('Y-m-d'):'2026-02-28';
        $db->execute("INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,occurred_at,event_day,payload,deleted,source_data) VALUES (?,?,?,?,?,?,?,?,?,?,'{}')",[$owner,$ids[$e['plantId']],$e['id'],$e['type'],$e['at'],$valid&&!$date?'instant':'date',$valid&&!$date?\Ficus\Next\Validation::instant($e['at']):null,$day,json_encode(array_intersect_key($e,array_flip(['condition']))),(int)($e['deleted']??false)]);
    }
    $service=new \Ficus\Next\CareStatistics($db,new \Ficus\Next\StatisticsRead($db),static fn()=>new DateTimeImmutable($fixture['now']));
    foreach($fixture['cases']as $i=>$case){$query=$case['query'];if(isset($query['plantId']))$query['plantId']=$ids[$query['plantId']];
        $unsupported=!isset($query['plantId'])&&isset($query['from'],$query['to'])&&(new DateTimeImmutable($query['from']))->diff(new DateTimeImmutable($query['to']))->days>365;
        if($unsupported){rejects(fn()=>$service->get($owner,$query),'collection rejects over-year fixture '.$n.' '.$i,422);}
        else{
        $actual=$service->get($owner,$query);
        $expectedFields=$case['expected'];
        if(!isset($query['plantId']))$expectedFields=['counts'=>array_intersect_key($expectedFields['counts'],array_flip(['watering','fertilizing']))];
        foreach($expectedFields as $key=>$expected)if(!closeStats($actual[$key],$expected))throw new RuntimeException('Statistics parity '.$n.' case '.$i.' field '.$key);
        check(true,'TS statistics parity '.$n.' '.$i);
        }
        if(isset($case['history'])){$seen=[];$cursor=null;do{$page=$history->page($owner,[...$query,'limit'=>'7',...($cursor?['cursor'=>$cursor]:[])]);foreach($page['items']as $e)$seen[]=[substr($e['plantId'],strlen($owner)+1),$e['id']];$cursor=$page['cursor'];}while($cursor!==null);check($seen===$case['history'],'TS filtered keyset history parity '.$n.' '.$i);}
    }
    $financial=new \Ficus\Next\FinancialStatistics($db,new \Ficus\Next\StatisticsRead($db));foreach($fixture['finances']as $case){$actual=$financial->get($owner,$case['query']);foreach($case['expected']as $key=>$expected)check($actual[$key]===$expected,'TS financial parity '.$n.' '.$key);}
    $first=$history->page($owner,['limit'=>'2']);$cursor=$first['cursor'];check($cursor!==null,'statistics fixture has next history page');
    rejects(fn()=>$history->page($owner,['cursor'=>$cursor,'state'=>'visible']),'cursor filter binding',422);
    rejects(fn()=>$history->page('domain_owner',['cursor'=>$cursor]),'cursor owner binding',422);
    rejects(fn()=>$history->page($owner,['cursor'=>$cursor.'bad']),'cursor signature validation',422);
    rejects(fn()=>$service->get('domain_other',['plantId'=>$ids['a']]),'foreign statistics is same 404 as absent',404);
    $before=$service->get($owner,['period'=>'365']);$db->execute('UPDATE user_settings SET timezone=? WHERE user_id=?',[$fixture['zone']==='UTC'?'America/Los_Angeles':'UTC',$owner]);$after=$service->get($owner,['from'=>$before['from'],'to'=>$before['to']]);check($before['counts']===$after['counts']&&closeStats($before['days'],$after['days']),'timezone change preserves archived calendar membership');
}
$owner='stat_owner_0';$target=$owner.'_a';$inserted=false;
$consistent=new \Ficus\Next\CareStatistics($db,new \Ficus\Next\StatisticsRead($db),null,function()use(&$inserted,$second,$owner,$target){if($inserted)return;$inserted=true;$q=$second->prepare("INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,event_day,payload,source_data) VALUES (?,?,'snapshot_probe','watering','2026-12-03','date','2026-12-03','{}','{}')");$q->execute([$owner,$target]);});
$baseline=$stats->get($owner,['plantId'=>$target,'from'=>'2026-12-01','to'=>'2027-01-01']);$during=$consistent->get($owner,['plantId'=>$target,'from'=>'2026-12-01','to'=>'2027-01-01']);check($baseline['counts']===$during['counts']&&closeStats($baseline['days'],$during['days']),'concurrent second connection does not split a statistical snapshot');
check($stats->get($owner,['plantId'=>$target,'from'=>'2026-12-01','to'=>'2027-01-01'])['counts']['watering']===$baseline['counts']['watering']+1,'next statistical request sees newly committed event');
$short=new \Ficus\Next\StatisticsRead($db,1);rejects(fn()=>$short->snapshot(function()use($short){usleep(3000);return $short->select('','1');}),'overall statistics budget fails explicitly',503);
$dense=(new \Ficus\Next\CareStatistics($db,new \Ficus\Next\StatisticsRead($db,5000,20)))->get($owner,['plantId'=>$target,'period'=>'all']);check($dense['activityGrouping']!=='day','long period charts use bounded aggregate buckets');
rejects(fn()=>$stats->get($owner,['from'=>'2026-12-12','to'=>'2026-12-01']),'invalid statistics period rejected',422);
$repo->create($owner,'stats_empty','Synthetic empty history');$empty=$stats->get($owner,['plantId'=>'stats_empty','period'=>'all']);check(array_sum($empty['counts'])===0&&$empty['average']===null&&$empty['median']===null&&$empty['min']===null&&$empty['max']===null&&$empty['uniquePlants']===0,'empty history preserves null interval metrics and zero counts');
$all=$stats->get($owner,['plantId'=>$target,'state'=>'all','period'=>'all']);$compressed=(new \Ficus\Next\CareStatistics($db,new \Ficus\Next\StatisticsRead($db,5000,20)))->get($owner,['plantId'=>$target,'state'=>'all','period'=>'all']);
check(closeStats($all['average'],$compressed['average'])&&closeStats($all['median'],$compressed['median'])&&$all['counts']===$compressed['counts'],'bounded chart compression preserves full weighted mean median and counts');
$sqlBudget=new \Ficus\Next\StatisticsRead($db,5);rejects(fn()=>$sqlBudget->snapshot(fn()=>$sqlBudget->select('','SLEEP(0.02)')),'SQL execution deadline returns safe budget error',503);
$first=$history->page($owner,['plantId'=>$target,'limit'=>'2']);
$archiveRow=$first['items'][0];
check($archiveRow['plantName']==='Synthetic statistics'&&$archiveRow['plantRevision']===1&&$archiveRow['canDelete']===false&&$first['historyIncomplete']===1,'archive exposes parent identity and revision and marks uninitialized history');
$db->execute('UPDATE plants SET care_history_version=1 WHERE user_id=? AND id=?',[$owner,$target]);
$activeArchive=$history->page($owner,['plantId'=>$target,'type'=>'watering','limit'=>'1']);
check($activeArchive['items'][0]['canDelete']&&$activeArchive['historyIncomplete']===0,'initialized active watering archive supplies deletion metadata');
$db->execute('UPDATE plants SET sold_at=? WHERE user_id=? AND id=?',['2026-12-01',$owner,$target]);
check($history->page($owner,['plantId'=>$target,'type'=>'watering','limit'=>'1'])['items'][0]['canDelete']===false,'sold archive remains readable without deletion action');
$db->execute('UPDATE plants SET sold_at=NULL WHERE user_id=? AND id=?',[$owner,$target]);
(new \Ficus\Next\EventRepository($pdo))->create($owner,$target,'concurrent_history','watering','2026-12-14');
$next=$history->page($owner,['plantId'=>$target,'limit'=>'100','cursor'=>$first['cursor']]);check(!in_array('concurrent_history',array_column($next['items'],'id'),true),'keyset continuation does not include insert ahead of cursor');
(new \Ficus\Next\UserRepository($pdo))->create('money_owner','money@example.invalid');foreach(['0.10','0.20']as $i=>$amount){$repo->create('money_owner','cents_'.$i,'Synthetic cents','0','2026-01-01');$db->execute("UPDATE plants SET sold_at='2026-12-01',sale_price=? WHERE id=?",[$amount,'cents_'.$i]);}
$money=new \Ficus\Next\FinancialStatistics($db,new \Ficus\Next\StatisticsRead($db));$cents=$money->get('money_owner',[]);check($cents['revenue']==='0.30'&&$cents['difference']==='0.30','shared financial reader retains exact 0.10 plus 0.20 totals');
(new \Ficus\Next\UserRepository($pdo))->create('unknown_money','unknown-money@example.invalid');$repo->create('unknown_money','unknown_cost','Synthetic unknown cost');$unknown=$money->get('unknown_money',[]);check($unknown['acquisitionCost']===null&&$unknown['missingAcquisitionDate']===1&&$unknown['incompleteData'],'unknown acquisition cost stays null and undated data is flagged');
$db->execute("UPDATE plants SET sold_at=NULL WHERE id='cents_0'");$cancelled=$money->get('money_owner',[]);check($cancelled['count']===1&&$cancelled['revenue']==='0.20'&&$cancelled['acquiredCount']===2,'cancelled sale excluded without losing acquisition totals');
