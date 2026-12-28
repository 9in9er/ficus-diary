<?php
declare(strict_types=1);
$care=new \Ficus\Next\CareService($db,$repo,$mutations);
$repo->create('domain_owner','care_probe','Synthetic care');
$revision=1;$cycle=null;
$send=function(array $body,?string $key=null,?int $rev=null)use($care,&$revision,$domainSession):array{
    $result=$care->mutate($domainSession['token'],'POST /api/v1/plants/care_probe/care',$key??bin2hex(random_bytes(16)),'care_probe',$body,$rev??$revision);
    $revision=$result['data']['revision'];return $result;
};
$request=['kind'=>'water','at'=>'2026-01-01T12:00:00.000Z'];$key=bin2hex(random_bytes(16));
$first=$send($request,$key);$again=$send($request,$key,1);
check($first==$again,'care commit replay returns the original receipt');
for($i=2;$i<=12;$i++)$send(['kind'=>'water','at'=>sprintf('2026-01-%02dT12:00:00.000Z',$i)]);
$projection=$care->projection('domain_owner','care_probe');
check(count($projection['wateringLog'])===8&&$projection['wateringLog'][0]==='2026-01-05T12:00:00.000Z','care projection bounds watering at eight');
check((int)$db->execute('SELECT COUNT(*) FROM care_events WHERE plant_id=?',['care_probe'])->fetchColumn()===12,'operative trimming retains full archive');
$send(['kind'=>'fertilize','at'=>'2026-01-12']);
rejects(fn()=>$send(['kind'=>'check','wateringAt'=>null,'condition'=>'ready']), 'stale watering cycle rejected',409);
$cycle='2026-01-12T12:00:00.000Z';
foreach([1,2,3,5]as $days)$send(['kind'=>'postpone','wateringAt'=>$cycle,'days'=>$days,'at'=>sprintf('2026-02-%02dT12:00:00.000Z',$days)]);
$before=$revision;
$send(['kind'=>'check','wateringAt'=>$cycle,'condition'=>'ready','water'=>true,'at'=>'2026-03-01T12:00:00.000Z']);
$p=$repo->get('domain_owner','care_probe');$state=json_decode($p['care_state'],true);
check($p['watering_check_override']===null&&end($state['wateringLog'])==='2026-03-01T12:00:00.000Z'&&count($state['soilCheckLog'])===1&&$revision===$before+1,'soil check and watering update one parent revision atomically');
$delete=['kind'=>'delete','eventId'=>'watering_20260301120000000','eventRevision'=>1];$send($delete);
check(end($care->projection('domain_owner','care_probe')['wateringLog'])===$cycle,'deletion replenishes projection from archive');
rejects(fn()=>$send(['kind'=>'water','at'=>'2026-03-01T12:00:00.000Z']),'tombstone prevents recreation with new request key',409);
$other=$authSessions->issue('domain_other');
rejects(fn()=>$care->mutate($other['token'],'care',bin2hex(random_bytes(16)),'care_probe',['kind'=>'water'],1),'care owner isolation',404);
rejects(fn()=>$send(['kind'=>'water','userId'=>'domain_other']),'care private fields rejected',422);
rejects(fn()=>$send(['kind'=>'water','at'=>'2099-01-01']),'future care rejected',422);
$db->execute("CREATE TRIGGER care_receipt_failure BEFORE INSERT ON domain_operations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic fault'");
$before=$repo->get('domain_owner','care_probe');
try{rejects(fn()=>$send(['kind'=>'fertilize','at'=>'2026-03-04']),'receipt fault rolls transaction back');}finally{$db->execute('DROP TRIGGER care_receipt_failure');}
check($repo->get('domain_owner','care_probe')===$before,'receipt failure preserves parent projection and revision');
check(!$db->execute('SELECT id FROM care_events WHERE plant_id=? AND source_at=?',['care_probe','2026-03-04'])->fetchColumn(),'receipt failure rolls archive back');
$history=new \Ficus\Next\CareHistory($db,$security);$seen=[];$cursor=null;
do{
    $query=['plantId'=>'care_probe','limit'=>'3'];if($cursor!==null)$query['cursor']=$cursor;
    $page=$history->page('domain_owner',$query);foreach($page['items']as $event){check(!isset($seen[$event['id']]),'history keyset has no duplicates');$seen[$event['id']]=true;}
    $cursor=$page['cursor'];
}while($cursor!==null);
check(count($seen)===(int)$db->execute('SELECT COUNT(*) FROM care_events WHERE plant_id=? AND deleted=0',['care_probe'])->fetchColumn(),'history keyset covers entire nondeleted archive');
rejects(fn()=>$history->page('domain_other',['plantId'=>'care_probe']),'history scoped to session owner',404);
rejects(fn()=>$history->page('domain_owner',['cursor'=>'invalid']),'malformed history cursor rejected',422);
