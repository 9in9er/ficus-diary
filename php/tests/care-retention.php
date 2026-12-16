<?php
declare(strict_types=1);
use Ficus\Next\{CareRetention,CareRetentionPolicy,CareService,CareProjection,ProjectionMaintenance,DomainMutations,UserRepository,EventRepository};
(new UserRepository($pdo))->create('retention_owner','retention@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id='retention_owner'");$db->defaults('retention_owner',$config);
$retSession=$authSessions->issue('retention_owner');$repo->create('retention_owner','retention_plant','Synthetic retention');
$retService=new CareService($db,$repo,new DomainMutations($db,$authSessions),static fn()=>new DateTimeImmutable('2026-12-14T12:00:00Z'));
$oldInput=['kind'=>'postpone','at'=>'2024-01-01T12:00:00.000Z','wateringAt'=>null,'days'=>1];$oldKey=bin2hex(random_bytes(16));
$oldReply=$retService->mutate($retSession['token'],'retention-test',$oldKey,'retention_plant',$oldInput,1);
$retService->mutate($retSession['token'],'retention-test',bin2hex(random_bytes(16)),'retention_plant',['kind'=>'postpone','at'=>'2025-01-01T12:00:00.000Z','wateringAt'=>null,'days'=>1],2);
for($i=0;$i<40;$i++)(new EventRepository($pdo))->create('retention_owner','retention_plant','ret_soil_'.$i,'soilCheck',(new DateTimeImmutable('2024-01-01T10:00:00Z'))->modify('+'.$i.' days')->format('Y-m-d\TH:i:s.v\Z'),['wateringAt'=>null,'condition'=>'wet']);
$projection=(new CareProjection($db))->build('retention_owner','retention_plant');$db->execute('UPDATE plants SET care_state=? WHERE id=?',[json_encode($projection),'retention_plant']);
$retention=new CareRetention($db,new CareRetentionPolicy(),static fn()=>new DateTimeImmutable('2026-12-14T12:00:00Z'));
$beforeRet=$repo->get('retention_owner','retention_plant');
$dry=$retention->run('retention_owner');check($dry['eligible']===9&&$dry['preserved']===33&&$dry['deleted']===0,'retention dry-run preserves last 32 checks and active override');
$firstRet=$retention->run('retention_owner',true,1);check($firstRet['deleted']===1&&!$firstRet['complete'],'retention bounded page can be interrupted');
$cursor=$firstRet['next'];$deletedRet=1;do{$pageRet=$retention->run('retention_owner',true,1,$cursor);$deletedRet+=$pageRet['deleted'];$cursor=$pageRet['next'];}while(!$pageRet['complete']);
check($deletedRet===9,'retention resumes without skipping old events');
$afterRet=$repo->get('retention_owner','retention_plant');check($beforeRet['care_state']===$afterRet['care_state']&&$beforeRet['watering_check_override']===$afterRet['watering_check_override']&&$beforeRet['revision']===$afterRet['revision'],'retention leaves operative state override and revisions unchanged');
check(!(new ProjectionMaintenance($db))->inspect($afterRet)['issues'],'retention audit and rebuild remain consistent');
$retForecast=static fn(array $p)=>\Ficus\Next\ReadOnlyForecast::calculate([...json_decode($p['care_state'],true),'wateringSettings'=>json_decode($p['watering_settings']??'null',true),'wateringCheckOverride'=>json_decode($p['watering_check_override']??'null',true)],new DateTimeImmutable('2026-12-14T12:00:00Z'),true);
check(closeStats($retForecast($beforeRet),$retForecast($afterRet)),'retention preserves current smart forecast');
check((new ProjectionMaintenance($db))->run('retention_owner','retention_plant',true)['repaired']===0,'rebuild after retention needs no repair');
check($retention->run('retention_owner',true)['deleted']===0,'retention repeat is safe');
check($retService->mutate($retSession['token'],'retention-test',$oldKey,'retention_plant',$oldInput,1)==$oldReply,'retention durable receipt replay preserves original response');
rejects(fn()=>$retService->mutate($retSession['token'],'retention-test',bin2hex(random_bytes(16)),'retention_plant',$oldInput,3),'retention identity fence blocks recreation with another key',409);
check($retention->run('domain_other',true)['deleted']===0,'retention owner isolation');
$boundary=(new CareRetentionPolicy())->coverage(new DateTimeImmutable('2026-12-14T00:01:00+14:00'));check($boundary['soilCheck']['from']==='2025-12-14'&&$boundary['checkPostponed']['from']==='2026-09-15','retention calendar cutoffs use owner date');

$repo->create('retention_owner','retention_boundary','Synthetic retention boundary');
$retEvents=new EventRepository($pdo);
foreach(['2026-09-14','2026-09-15','2026-09-16'] as $day)$retEvents->create('retention_owner','retention_boundary','delay_'.$day,'checkPostponed',$day.'T12:00:00.000Z',['wateringAt'=>null,'until'=>$day]);
foreach(['watering','fertilizing'] as $type)$retEvents->create('retention_owner','retention_boundary',$type.'_old',$type,'2020-01-01');
$retEvents->create('retention_owner','retention_boundary','soil_tombstone','soilCheck','2020-01-01',['wateringAt'=>null,'condition'=>'wet'],true);
foreach(['2025-12-13','2025-12-14'] as $day)$retEvents->create('retention_owner','retention_boundary','soil_'.$day,'soilCheck',$day,['wateringAt'=>null,'condition'=>'wet']);
for($i=0;$i<33;$i++)$retEvents->create('retention_owner','retention_boundary','recent_soil_'.$i,'soilCheck',sprintf('2026-12-01T10:%02d:00.000Z',$i),['wateringAt'=>null,'condition'=>'wet']);
$db->execute('UPDATE plants SET care_state=?,care_history_version=1,care_history_revision=1 WHERE id=?',[json_encode((new CareProjection($db))->build('retention_owner','retention_boundary')),'retention_boundary']);
$second->exec('SET SESSION innodb_lock_wait_timeout=1');$pdo->beginTransaction();$db->user('retention_owner',true);
try{rejects(fn()=>(new CareRetention(new \Ficus\Next\AuthRepository($second),new CareRetentionPolicy()))->run('retention_owner',true),'retention serializes with concurrent owner care lock');}finally{$pdo->rollBack();}
$boundReport=$retention->run('retention_owner',true);
check($boundReport['deleted']===2,'retention deletes strictly before 90 and 365-day boundaries');
check(count($retEvents->list('retention_owner','retention_boundary',true))===39,'retention preserves boundary day water fertilizer and tombstone');
check($retention->run(null,false)['apply']===false,'retention global scope supports dry-run');
$retEvents->create('retention_owner','retention_boundary','cli_old_postpone','checkPostponed','2022-01-01T10:00:00.000Z',['wateringAt'=>null,'until'=>'2022-01-02']);
$db->execute("CREATE TRIGGER retention_failure BEFORE DELETE ON care_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
try{rejects(fn()=>$retention->run('retention_owner',true),'retention failure rolls back atomic marker and deletion');}finally{$db->execute('DROP TRIGGER retention_failure');}
check((int)$db->execute("SELECT COUNT(*) FROM care_retired_events WHERE plant_id='retention_boundary' AND id='cli_old_postpone'")->fetchColumn()===0,'retention SQL rollback leaves no false retired identity');
// The CLI reads wall time. Use a separate owner so the fixed-date boundary
// fixtures do not become additional eligible events as the calendar advances.
$cliOwner = 'retention_cli_owner';
(new \Ficus\Next\UserRepository($pdo))->create($cliOwner, 'retention-cli@example.invalid');
$repo->create($cliOwner, 'retention_cli_plant', 'Synthetic retention CLI');
$retEvents->create($cliOwner, 'retention_cli_plant', 'legacy_delay', 'checkPostponed', '2000-01-01T10:00:00.000Z',
    ['wateringAt'=>null,'until'=>'2000-01-02']);
$db->execute('UPDATE plants SET care_history_version=1,care_history_revision=1 WHERE user_id=? AND id=?',
    [$cliOwner, 'retention_cli_plant']);
function retentionCli(array $arguments,array $env):array{
 $cmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');array_push($cmd,__DIR__.'/../bin/care-retention.php',...$arguments);$process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);fclose($pipes[0]);$body=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);if($error!=='')throw new RuntimeException('Unexpected retention CLI stderr');return ['exit'=>$exit,'data'=>json_decode($body,true,512,JSON_THROW_ON_ERROR)];
}
$cliDry=retentionCli(['--owner='.$cliOwner],$environment);check($cliDry['exit']===0&&$cliDry['data']['eligible']===1&&$cliDry['data']['deleted']===0&&!$cliDry['data']['apply'],'retention CLI defaults to dry-run');
$cliApplied=retentionCli(['--owner='.$cliOwner,'--apply'],$environment);check($cliApplied['exit']===0&&$cliApplied['data']['deleted']===1,'retention CLI explicit apply');
check(retentionCli(['--all','--batch=0'],$environment)['exit']===1&&retentionCli(['--all','--owner=retention_owner'],$environment)['exit']===1,'retention CLI rejects invalid scope and batch');
check(retentionCli(['--owner='.$cliOwner,'--apply'],$environment)['data']['deleted']===0,'retention CLI repeated apply is safe');
