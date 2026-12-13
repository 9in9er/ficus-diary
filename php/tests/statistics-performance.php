<?php
declare(strict_types=1);
(new \Ficus\Next\UserRepository($pdo))->create('stats_bench','stats-bench@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id='stats_bench'");
$pdo->beginTransaction();try{
    $insert=$pdo->prepare("INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,event_day,payload,deleted,source_data) VALUES ('stats_bench',?,?,'watering',?,'date',?,'{}',?,'{}')");
    for($p=0;$p<20;$p++){$id='stats_bench_'.$p;$repo->create('stats_bench',$id,'Synthetic benchmark');for($i=0;$i<730;$i++){$day=(new DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Y-m-d');$insert->execute([$id,'e_'.$i,$day,$day,(int)($i%13===0)]);}}
    $pdo->commit();
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
$queries=[];$observed=new \Ficus\Next\StatisticsRead($db,5000,2000,function($sql,$args)use(&$queries){$queries[]=[$sql,$args];});
$benchStats=new \Ficus\Next\CareStatistics($db,$observed);$benchHistory=new \Ficus\Next\CareHistory($db,$security,$observed);
foreach(['month'=>['from'=>'2026-12-01','to'=>'2027-01-01'],'year'=>['from'=>'2026-01-01','to'=>'2027-01-01'],'plant-all'=>['plantId'=>'stats_bench_0','from'=>'1000-01-01','to'=>'2027-01-01']]as $label=>$query){
    $before=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];$tick=hrtime(true);$reply=$benchStats->get('stats_bench',$query);$ms=(hrtime(true)-$tick)/1e6;$after=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    check($reply['counts']['watering']>0&&$after-$before<=7,'statistics fixed query count '.$label);echo 'STATISTICS_BENCH '.json_encode(['period'=>$label,'events'=>14600,'selects'=>$after-$before,'ms'=>round($ms,2),'bytes'=>strlen(json_encode($reply))])."\n";
}
$tick=hrtime(true);$page=$benchHistory->page('stats_bench',['limit'=>'50']);check(count($page['items'])===50&&$page['cursor']!==null,'bounded first history page on synthetic archive');echo 'HISTORY_BENCH '.json_encode(['ms'=>round((hrtime(true)-$tick)/1e6,2),'bytes'=>strlen(json_encode($page))])."\n";
$plans=[];foreach($queries as [$sql,$args])if(str_contains($sql,'FROM ranked')||str_contains($sql,'first_day')||str_contains($sql,'time_key'))$plans[]=$db->execute('EXPLAIN ANALYZE '.$sql,$args)->fetchColumn();
echo 'STATISTICS_PLANS '.json_encode($plans)."\n";

// Small synthetic scale controls; no multi-million-row load matrix.
foreach([100,500,1000] as $plantCount){
    $benchOwner='simple_bench_'.$plantCount;
    (new \Ficus\Next\UserRepository($pdo))->create($benchOwner,$benchOwner.'@example.invalid');
    $pdo->beginTransaction();try{
        for($i=0;$i<$plantCount;$i++){
            $id=$benchOwner.'_'.$i;$repo->create($benchOwner,$id,'Synthetic annual activity');
            for($m=1;$m<=12;$m++)foreach(['watering','fertilizing'] as $type)(new \Ficus\Next\EventRepository($pdo))->create($benchOwner,$id,$type.'_'.$m,$type,sprintf('2026-%02d-01',$m));
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    foreach(['30','90','365'] as $period){
        $simple=new \Ficus\Next\CareStatistics($db,new \Ficus\Next\StatisticsRead($db),static fn()=>new DateTimeImmutable('2026-12-29T12:00:00Z'));
        $tick=hrtime(true);$reply=$simple->get($benchOwner,['period'=>$period]);
        check($reply['uniquePlants']===$plantCount&&$reply['counts']['watering']===($period==='365'?12:($period==='90'?3:1))*$plantCount,'simplified collection exact scale counts '.$plantCount.' '.$period);
        echo 'COLLECTION_BENCH '.json_encode(['plants'=>$plantCount,'events'=>$plantCount*24,'period'=>$period,'ms'=>round((hrtime(true)-$tick)/1e6,2)])."\n";
    }
}
