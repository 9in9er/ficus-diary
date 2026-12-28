<?php
declare(strict_types=1);
$fixtures=json_decode(file_get_contents(__DIR__.'/fixtures/care-write.json'),true,512,JSON_THROW_ON_ERROR);$writeCases=0;
foreach($fixtures as $n=>$fixture){
    $owner='parity_'.$n;(new \Ficus\Next\UserRepository($pdo))->create($owner,$owner.'@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id=?",[$owner]);
    (new \Ficus\Next\SettingsRepository($pdo))->create($owner,$fixture['zone'],[]);$session=$authSessions->issue($owner);$repo->create($owner,'write_'.$n,'Synthetic parity');
    $db->execute('UPDATE plants SET watering_settings=? WHERE id=?',[json_encode($fixture['settings']),'write_'.$n]);$now=null;
    $service=new \Ficus\Next\CareService($db,$repo,$mutations,static function()use(&$now){return new DateTimeImmutable($now);});
    foreach($fixture['steps']as $step){
        $now=$step['now'];$p=$repo->get($owner,'write_'.$n);$service->mutate($session['token'],'parity',bin2hex(random_bytes(16)),'write_'.$n,$step['input'],(int)$p['revision']);
        $p=$repo->get($owner,'write_'.$n);$state=json_decode($p['care_state'],true);$override=json_decode($p['watering_check_override']??'null',true);
        if([...$state,'wateringCheckOverride'=>$override]!=$step['expected'])throw new RuntimeException('Care write parity '.$n.' step '.$writeCases);
        $forecast=\Ficus\Next\ReadOnlyForecast::calculate([...$state,'wateringCheckOverride'=>$override,'wateringSettings'=>$fixture['settings']],(new DateTimeImmutable($now))->setTimezone(new DateTimeZone($fixture['zone'])),true);
        if($forecast!=$step['forecast'])throw new RuntimeException('Write forecast parity');$writeCases++;
    }
    $db->execute('DELETE FROM plants WHERE user_id=?',[$owner]);
    foreach($fixture['dashboard']['plants']as $p){$id=$p['id'].'_'.$n;$repo->create($owner,$id,$p['name']);$state=array_intersect_key($p,array_flip(['wateringLog','fertilizingLog','soilCheckLog']));
        $db->execute('UPDATE plants SET care_state=?,watering_settings=?,watering_check_override=?,hidden=?,sold_at=?,deleted_at=?,is_wishlisted=? WHERE id=?',[json_encode($state),json_encode($p['wateringSettings']),$p['wateringCheckOverride']===null?null:json_encode($p['wateringCheckOverride']),(int)($p['hidden']??false),$p['soldAt']??null,$p['deletedAt']??null,(int)($p['isWishlisted']??false),$id]);}
    $dashboard=new \Ficus\Next\CareDashboard($db,static fn()=>new DateTimeImmutable($fixture['dashboard']['now']));$page=$dashboard->get($owner,['mode'=>'all']);
    check($page['counts']===$fixture['dashboard']['counts'],'TS dashboard counters '.$n);
    foreach($fixture['dashboard']['groups']as $g=>$ids)check(array_column(array_values(array_filter($page['items'],static fn($r)=>$r['group']===$g)),'id')===array_map(static fn($v)=>$v.'_'.$n,$ids),'TS dashboard group '.$n.' '.$g);
    check($dashboard->get($owner,['mode'=>'all','search'=>'АЛОЭ'])['total']===1,'dashboard global Unicode search');
    check($dashboard->get($owner,['mode'=>'attention'])['total']===$page['counts']['attention'],'dashboard attention mode');
    check($dashboard->get($owner,['mode'=>'upcoming','filter'=>'upcoming'])['total']===$page['counts']['upcoming'],'dashboard upcoming seven-day quick filter');
    check($dashboard->get($owner,['mode'=>'all','filter'=>'wateredToday'])['total']===1,'dashboard wateredToday quick filter');
    foreach($fixture['dashboard']['bulkPlans']as $j=>$plan){
        $mapped=[];foreach($fixture['dashboard']['plants']as $p){$id='parity_bulk_'.$n.'_'.$j.'_'.$p['id'];$mapped[$p['id']]=$id;$repo->create($owner,$id,$p['name']);
            $db->execute('UPDATE plants SET care_state=?,care_history_version=1,watering_settings=?,watering_check_override=?,hidden=?,sold_at=?,deleted_at=?,is_wishlisted=? WHERE id=?',[json_encode(array_intersect_key($p,array_flip(['wateringLog','fertilizingLog','soilCheckLog']))),json_encode($p['wateringSettings']),$p['wateringCheckOverride']===null?null:json_encode($p['wateringCheckOverride']),(int)($p['hidden']??false),$p['soldAt']??null,$p['deletedAt']??null,(int)($p['isWishlisted']??false),$id]);
            foreach($fixture['dashboard']['archives'][$p['id']]as $event){$payload=array_intersect_key($event,array_flip(['wateringAt','condition','until']));(new \Ficus\Next\EventRepository($pdo))->create($owner,$id,$event['id'],$event['type'],$event['at'],$payload);}
        }
        $result=(new \Ficus\Next\BulkCare($db,$repo,$mutations,new \Ficus\Next\CareService($db,$repo,$mutations)))->run($session['token'],[...$plan['request'],'operationId'=>bin2hex(random_bytes(16)),'ids'=>array_values($mapped)])['data'];
        foreach($plan['outcomes']as $expected){$id=$mapped[$expected['id']];$actual=in_array($id,$result['succeeded'],true)?'succeeded':null;foreach($result['skipped']as $skip)if($skip['id']===$id)$actual=$skip['reason'];check($actual===(in_array($expected['status'],['write','succeeded'],true)?'succeeded':$expected['status']),'TS planBulkCare parity '.$n.' '.$j.' '.$id);}
    }
}
check($writeCases>100,'more than 100 TS-derived write states and forecasts match');
$bulk=new \Ficus\Next\BulkCare($db,$repo,$mutations,new \Ficus\Next\CareService($db,$repo,$mutations));
$ids=[];for($i=0;$i<12;$i++){$ids[]='bulk_'.$i;$repo->create('domain_owner','bulk_'.$i,'Synthetic bulk '.$i);}
$request=['operationId'=>bin2hex(random_bytes(16)),'ids'=>$ids,'kind'=>'water','at'=>'2026-04-01T12:00:00.000Z'];
$db->execute("CREATE TRIGGER bulk_failure BEFORE INSERT ON care_events FOR EACH ROW BEGIN IF NEW.plant_id='bulk_7' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic group fault'; END IF; END");
try{$partial=$bulk->run($domainSession['token'],$request)['data'];check(count($partial['succeeded'])===5&&count($partial['failed'])===7&&!$partial['complete'],'bulk stops after failed group with durable first group');
    check((int)$db->execute("SELECT COUNT(*) FROM care_events WHERE plant_id IN ('bulk_5','bulk_6','bulk_7','bulk_8','bulk_9')")->fetchColumn()===0,'bulk rolls whole failing group back');
}finally{$db->execute('DROP TRIGGER bulk_failure');}
$done=$bulk->run($domainSession['token'],$request)['data'];$again=$bulk->run($domainSession['token'],$request)['data'];
check($done==$again&&$done['complete']&&count($done['succeeded'])===12,'bulk resumes and completed retry returns identical progress');
check((int)$db->execute("SELECT COUNT(*) FROM care_events WHERE plant_id LIKE 'bulk_%'")->fetchColumn()===12,'bulk resume never repeats watering');
$budgeted=[...$request,'operationId'=>bin2hex(random_bytes(16)),'at'=>'2026-04-02T12:00:00.000Z','maxGroups'=>1];
$progress=$bulk->run($domainSession['token'],$budgeted)['data'];check(count($progress['succeeded'])===5&&count($progress['pending'])===7,'bulk one-group budget exposes durable progress');
$db->execute("UPDATE plants SET hidden=1 WHERE id='bulk_5'");$progress=$bulk->run($domainSession['token'],$budgeted)['data'];check(count($progress['succeeded'])===9&&$progress['skipped'][0]===['id'=>'bulk_5','reason'=>'unavailable'],'bulk reevaluates changed state in later group');
$progress=$bulk->run($domainSession['token'],$budgeted)['data'];check($progress['complete']&&count($progress['succeeded'])===11,'bulk repeated progress requests finish remaining group');$db->execute("UPDATE plants SET hidden=0 WHERE id='bulk_5'");
$temporary=$authSessions->issue('domain_owner');$revoked=[...$request,'operationId'=>bin2hex(random_bytes(16)),'at'=>'2026-04-02T13:00:00.000Z','maxGroups'=>1];$bulk->run($temporary['token'],$revoked);$authSessions->revoke($temporary['token']);rejects(fn()=>$bulk->run($temporary['token'],$revoked),'bulk revoked session cannot resume between groups',401);
$expired=[...$request,'operationId'=>bin2hex(random_bytes(16)),'at'=>'2026-04-02T14:00:00.000Z','maxGroups'=>1];$bulk->run($domainSession['token'],$expired);
$db->execute('UPDATE domain_operations SET response_data=JSON_SET(response_data,\'$.expiresAt\',\'2000-01-01T00:00:00+00:00\') WHERE user_id=? AND route_hash=? AND request_key=?',['domain_owner',hash('sha256','care-bulk-start',true),$expired['operationId']]);
$out=$bulk->run($domainSession['token'],$expired)['data'];check($out['error']==='bulk_expired'&&count($out['succeeded'])===5,'expired unfinished operation retains committed receipts and refuses new groups');
rejects(fn()=>$bulk->run($domainSession['token'],[...$request,'at'=>'2026-04-02T12:00:00.000Z']),'bulk immutable operation parameters',409);
$repo->create('domain_other','foreign_bulk','Private plant');
$mixed=[...$request,'operationId'=>bin2hex(random_bytes(16)),'ids'=>['bulk_0','bulk_0','foreign_bulk','absent_bulk'],'at'=>'2026-04-03T12:00:00.000Z'];$out=$bulk->run($domainSession['token'],$mixed)['data'];
check($out['succeeded']===['bulk_0']&&array_column($out['skipped'],'reason')===['unavailable','unavailable'],'bulk deduplicates IDs and conceals foreign/missing distinction');
$job=['action'=>'bulk','sid'=>$domainSession['token'],'route'=>'bulk','requestKey'=>bin2hex(random_bytes(16)),'input'=>[...$request,'operationId'=>bin2hex(random_bytes(16)),'at'=>'2026-04-04T12:00:00.000Z']];
$out=parallelDomain([$job,$job],'domain_owner');check(array_column($out,'status')===[200,200]&&$out[0]['data']==$out[1]['data'],'parallel same bulk operation converges to receipts');
$different=[...$job,'input'=>[...$job['input'],'operationId'=>bin2hex(random_bytes(16)),'at'=>'2026-04-05T12:00:00.000Z']];$newJob=[...$job,'input'=>[...$job['input'],'operationId'=>bin2hex(random_bytes(16)),'at'=>'2026-04-06T12:00:00.000Z']];check(array_column(parallelDomain([$different,$newJob],'domain_owner'),'status')===[200,200],'parallel independent bulk operations finish safely');
$p=$repo->get('domain_owner','bulk_0');$base=['action'=>'care','id'=>'bulk_0','sid'=>$domainSession['token'],'route'=>'care-race','revision'=>(int)$p['revision'],'input'=>['kind'=>'water','at'=>'2026-05-01T12:00:00.000Z']];
$a=[...$base,'requestKey'=>bin2hex(random_bytes(16))];$b=[...$base,'requestKey'=>bin2hex(random_bytes(16))];$out=parallelDomain([$a,$b],'domain_owner');$statuses=array_column($out,'status');sort($statuses);check($statuses===[200,409],'parallel watering same parent admits one revision');
$p=$repo->get('domain_owner','bulk_0');$same=[...$base,'revision'=>(int)$p['revision'],'requestKey'=>bin2hex(random_bytes(16)),'input'=>['kind'=>'water','at'=>'2026-05-02T12:00:00.000Z']];$out=parallelDomain([$same,$same],'domain_owner');check(array_column($out,'status')===[200,200]&&$out[0]['data']==$out[1]['data'],'parallel care same key returns one event');
foreach(['check','postpone','delete','settings']as $kind){
 $p=$repo->get('domain_owner','bulk_0');$revision=(int)$p['revision'];$water=[...$base,'revision'=>$revision,'requestKey'=>bin2hex(random_bytes(16)),'input'=>['kind'=>'water','at'=>'2026-06-01T12:00:00.000Z']];
 $body=match($kind){'check'=>['kind'=>'check','wateringAt'=>'2026-05-02T12:00:00.000Z','condition'=>'ready','at'=>'2026-05-03T12:00:00.000Z'],'postpone'=>['kind'=>'postpone','wateringAt'=>'2026-05-02T12:00:00.000Z','days'=>2,'at'=>'2026-05-03T12:00:00.000Z'],'delete'=>['kind'=>'delete','eventId'=>'watering_20260502120000000','eventRevision'=>1],default=>['wateringSettings'=>['mode'=>'off']]};
 $other=[...$water,'action'=>$kind==='settings'?'patch':'care','route'=>'care-'.$kind,'requestKey'=>bin2hex(random_bytes(16)),'input'=>$body];$out=parallelDomain([$water,$other],'domain_owner');$s=array_column($out,'status');sort($s);check($s===[200,409],'care race with '.$kind.' has revision fence');
 // Restore deterministic cycle for the next pair, using a distinct timestamp.
 $db->execute("UPDATE plants SET watering_settings=NULL WHERE id='bulk_0'");$db->execute("DELETE FROM care_events WHERE plant_id='bulk_0' AND source_at='2026-06-01T12:00:00.000Z'");$db->execute('UPDATE plants SET care_state=? WHERE id=?',[json_encode((new \Ficus\Next\CareService($db,$repo,$mutations))->projection('domain_owner','bulk_0')),'bulk_0']);
}
$a=[...$base,'id'=>'bulk_1','revision'=>(int)$repo->get('domain_owner','bulk_1')['revision'],'requestKey'=>bin2hex(random_bytes(16))];$b=[...$base,'id'=>'bulk_2','revision'=>(int)$repo->get('domain_owner','bulk_2')['revision'],'requestKey'=>bin2hex(random_bytes(16))];check(array_column(parallelDomain([$a,$b],'domain_owner'),'status')===[200,200],'parallel different plants both commit');
foreach($ids as $id){$p=$repo->get('domain_owner',$id);check(json_decode($p['care_state'],true)==(new \Ficus\Next\CareService($db,$repo,$mutations))->projection('domain_owner',$id),'post-concurrency archive/projection invariant '.$id);}
rejects(fn()=>$bulk->run($domainSession['token'],[...$request,'ids'=>array_fill(0,1001,'bulk_0'),'operationId'=>bin2hex(random_bytes(16))]),'bulk request size budget',422);
$skipIds=[];foreach(['hidden','sold','trash','wish','off','later','changed']as $case){$id='skip_'.$case;$skipIds[]=$id;$repo->create('domain_owner',$id,'Synthetic skip');$db->execute('UPDATE plants SET care_state=?,care_history_version=1,watering_settings=? WHERE id=?',[json_encode(['wateringLog'=>['2026-03-01T12:00:00.000Z'],'fertilizingLog'=>[],'soilCheckLog'=>[]]),json_encode(['mode'=>'fixed','fixedIntervalDays'=>365]),$id]);}
$db->execute("UPDATE plants SET hidden=1 WHERE id='skip_hidden'");$db->execute("UPDATE plants SET sold_at='2026-03-01' WHERE id='skip_sold'");$db->execute("UPDATE plants SET deleted_at='2026-03-01' WHERE id='skip_trash'");$db->execute("UPDATE plants SET is_wishlisted=1 WHERE id='skip_wish'");$db->execute("UPDATE plants SET watering_settings='{\"mode\":\"off\"}' WHERE id='skip_off'");
$skip=$bulk->run($domainSession['token'],['operationId'=>bin2hex(random_bytes(16)),'ids'=>$skipIds,'kind'=>'postpone','at'=>'2026-03-02T12:00:00.000Z','days'=>1,'cycles'=>['skip_changed'=>null]])['data'];
check(array_column($skip['skipped'],'reason')===['unavailable','unavailable','unavailable','unavailable','unsupported','later','changed'],'bulk availability and postponement skip rules');
(new \Ficus\Next\UserRepository($pdo))->create('capacity_owner','capacity@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id='capacity_owner'");$capacitySession=$authSessions->issue('capacity_owner');
$capacityHit=false;for($i=0;$i<17;$i++){try{$bulk->run($capacitySession['token'],[...$request,'operationId'=>bin2hex(random_bytes(16)),'maxGroups'=>1]);}catch(\Ficus\Next\HttpError $e){if($e->errorCode!=='bulk_capacity')throw $e;$capacityHit=true;break;}}
check($capacityHit,'unfinished operation admission limit is enforced');
