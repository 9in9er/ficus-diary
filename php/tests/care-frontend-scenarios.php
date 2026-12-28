<?php
declare(strict_types=1);

$db->execute('DELETE FROM rate_buckets');
$db->execute('UPDATE users SET plant_limit_override=NULL WHERE id=?', ['collection_owner']);
$owner='collection_owner';
$created=$request('POST','/api/v1/plants',['name'=>'Care frontend reference','wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>2]]);
$id=$created['body']['data']['id'];
$path='/api/v1/plants/'.$id;
$revision=1;
for($day=1;$day<=9;$day++){
    $write=$request('POST',$path.'/care',['kind'=>'water','at'=>sprintf('2026-03-%02d',$day)],$revision);
    if($write['status']!==200)throw new RuntimeException('Care seed write failed');
    $revision=$write['body']['data']['revision'];
}
$row=$request('GET',$path)['body']['data'];
$list=$request('GET','/api/v1/plants',[],null,['search'=>'Care frontend reference'])['body']['data']['items'][0];
$dash=$request('GET','/api/v1/care',[],null,['mode'=>'all','search'=>'Care frontend reference'])['body']['data'];
$task=$dash['items'][0];
check(count($row['wateringLog'])===8&&count($row['careEntries'])===8,'detail contains exactly eight operative watering references');
check($row['forecast']===$task['forecast']&&$list['forecast']===$task['forecast'],'collection, detail and dashboard share the server forecast');
check($row['wateringAt']==='2026-03-09'&&$row['nextCheck']==='2026-03-11','forecast exposes source cycle and account calendar day');
check($task['careEntries']===$row['careEntries']&&$task['revision']===$row['revision'],'dashboard references match the current parent revision');
check((int)$db->execute('SELECT COUNT(*) FROM care_events WHERE plant_id=?',[$id])->fetchColumn()===9,'read metadata does not truncate the archive');
$entry=$row['careEntries'][0];
$delete=$request('POST',$path.'/care',['kind'=>'delete','eventId'=>$entry['id'],'eventRevision'=>$entry['revision']],$revision);
$row=$request('GET',$path)['body']['data'];
check($delete['status']===200&&$row['wateringLog'][0]==='2026-03-01'&&count($row['careEntries'])===8,'deletion restores next retained event to the projection');
check((int)$db->execute('SELECT COUNT(*) FROM care_events WHERE plant_id=? AND deleted=1',[$id])->fetchColumn()===1,'delete preserves archive tombstone');
$cycleConflict=$request('POST',$path.'/care',['kind'=>'postpone','days'=>1,'wateringAt'=>null],$row['revision']);
check($cycleConflict['status']===409&&$cycleConflict['body']['error']['code']==='watering_cycle_conflict','stale cycle rejected even with current plant revision');

$repo->create($owner,'care_hidden','Care frontend hidden');
$db->execute('UPDATE plants SET hidden=1 WHERE id=?',['care_hidden']);
$at=(new DateTimeImmutable('-10 seconds',new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
$ids=[$id,'care_hidden','page_0','page_1','page_2','page_3'];
$payload=['operationId'=>bin2hex(random_bytes(16)),'ids'=>$ids,'at'=>$at,'kind'=>'water','maxGroups'=>1];
$first=$request('POST','/api/v1/care/bulk',$payload)['body']['data'];
$second=$request('POST','/api/v1/care/bulk',$payload)['body']['data'];
check(!$first['complete']&&$first['pending']===['page_3']&&$second['complete'],'bulk continuation uses durable five-plant group receipts');
check(count($second['succeeded'])===5&&$second['skipped']===[['id'=>'care_hidden','reason'=>'unavailable']],'bulk partial result preserves hidden eligibility');
check(!in_array('care_hidden',array_column($request('GET','/api/v1/care',[],null,['mode'=>'all','search'=>'Care frontend'])['body']['data']['items'],'id'),true),'dashboard excludes hidden plants from tasks');
