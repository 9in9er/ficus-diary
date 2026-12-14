<?php
declare(strict_types=1);
use Ficus\Next\{EventRepository,ProjectionMaintenance};
$cancelKey=$dk();$cancelledCreateKey=$dk();$cancelled=$drafts->create($ds,$cancelledCreateKey,['name'=>'Cancelled draft'])['data']['plant']['id'];$cancelTicket=$uploadDraft($cancelled);
$cancelPath=$draftFiles->path($db->execute('SELECT prepared_key FROM photo_uploads WHERE id=?',[$cancelTicket['uploadId']])->fetchColumn());
$drafts->cancel($ds,$cancelKey,$cancelled);$drafts->cancel($ds,$cancelKey,$cancelled);$drafts->cancel($ds,$dk(),$cancelled);
check($raw($cancelled)['publication_state']==='cancelled'&&$raw($cancelled)['revision']===2&&is_file($cancelPath),'logical cancellation is idempotent and physically retains files');
rejects(fn()=>$drafts->create($ds,$cancelledCreateKey,['name'=>'Cancelled draft']),'old create receipt never revives cancelled draft',410);
rejects(fn()=>$photoTickets->commit($ds,$dk(),$cancelled,$cancelTicket['uploadId'],1,$draftFiles),'old prepared ticket cannot publish cancelled draft',410);
rejects(fn()=>$photoTickets->upload($ds,$cancelTicket['token'],$source,$draftFiles),'old PUT cannot revive cancelled draft',410);
check((int)$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE user_id=? AND plant_id=?',['draft_owner',$cancelled])->fetchColumn()===3,'cancel registers staging and both stable variant keys for future cleanup');
$expired=$drafts->create($ds,$dk(),['name'=>'Expired draft','description'=>'Kept form'])['data']['plant']['id'];$expiredTicket=$uploadDraft($expired);
$db->execute('UPDATE plants SET draft_expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$expired]);
rejects(fn()=>$drafts->get($ds,$expired),'expired draft is unavailable to draft service',410);
rejects(fn()=>$photoTickets->commit($ds,$dk(),$expired,$expiredTicket['uploadId'],1,$draftFiles),'live ticket cannot publish expired draft',410);
rejects(fn()=>$drafts->ticket($ds,$dk(),$expired,['size'=>strlen($source)],1),'expired draft cannot issue a new ticket',410);
check($raw($expired)['description']==='Kept form'&&$repo->get('draft_owner',$expired)===null,'expiry retains form privately for future cleanup');
// Every retained draft still consumes the plant resource quota, even after cancellation/expiry.
$used=(int)$db->execute("SELECT COUNT(*) FROM plants WHERE user_id='draft_owner'")->fetchColumn();$db->execute("UPDATE users SET plant_limit_override=? WHERE id='draft_owner'",[$used]);
rejects(fn()=>$plain(['name'=>'No quota bypass']),'ordinary creation counts cancelled and expired reservations',429);
rejects(fn()=>$drafts->create($ds,$dk(),['name'=>'No quota bypass']),'draft creation counts cancelled and expired reservations',429);
$db->execute("UPDATE users SET plant_limit_override=NULL WHERE id='draft_owner'");
$retry=$drafts->create($ds,$dk(),['name'=>'Retry draft','price'=>null])['data']['plant']['id'];
$one=$uploadDraft($retry,false);$two=$uploadDraft($retry,false);
check($one['uploadId']!==$two['uploadId']&&$db->execute('SELECT state FROM photo_uploads WHERE id=?',[$one['uploadId']])->fetchColumn()==='failed','renewal retires unsuitable ticket before replacing it');
rejects(fn()=>$photoTickets->prepare($ds,$retry,$one['uploadId'],$draftFiles),'retired draft ticket cannot prepare',409);
check((int)$db->execute("SELECT COUNT(*) FROM photo_uploads WHERE user_id='draft_owner' AND plant_id=? AND state IN ('issued','uploaded','prepared')",[$retry])->fetchColumn()===1,'renewal leaves one active ticket for a draft');
$issued=(int)$db->execute("SELECT COUNT(*) FROM photo_uploads WHERE user_id='draft_owner'")->fetchColumn();$db->execute("UPDATE user_quotas SET upload_hourly=? WHERE user_id='draft_owner'",[$issued]);
rejects(fn()=>$drafts->ticket($ds,$dk(),$retry,['size'=>strlen($source)],1),'renewal cannot bypass hourly upload quota',429);
check($db->execute('SELECT state FROM photo_uploads WHERE id=?',[$two['uploadId']])->fetchColumn()==='uploaded','failed renewal rolls back ticket retirement');
$db->execute("UPDATE user_quotas SET upload_hourly=60 WHERE user_id='draft_owner'");
$db->execute("UPDATE user_quotas SET upload_daily=? WHERE user_id='draft_owner'",[$issued]);
rejects(fn()=>$drafts->ticket($ds,$dk(),$retry,['size'=>strlen($source)],1),'draft renewal cannot bypass daily upload quota',429);
$db->execute("UPDATE user_quotas SET upload_daily=200 WHERE user_id='draft_owner'");
// A prepared-file fault keeps the entire form unpublished and permits a fresh ticket.
$sk=function(string $id,string $ticket):array{$out=[];foreach(['photoKey','photoThumbKey'] as $variant){$h=substr(hash('sha256','sql-photo-prepared-v1:'.$ticket.':'.$variant),0,32);$out[$variant]=\Ficus\LocalFiles::prefix('draft_owner',$id).'photos/'.substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20).'.webp';}return $out;};
$partial=$sk($retry,$two['uploadId']);$thumbPath=$draftFiles->path($partial['photoThumbKey'],true);mkdir($thumbPath);
try{rejects(fn()=>$photoTickets->prepare($ds,$retry,$two['uploadId'],$draftFiles),'draft thumbnail fault injected');}finally{rmdir($thumbPath);}
check($drafts->get($ds,$retry)['plant']['name']==='Retry draft'&&$repo->get('draft_owner',$retry)===null,'partial image preparation never publishes unfinished plant');
$three=$uploadDraft($retry);$retryPublished=$drafts->publish($ds,$dk(),$retry,$three['uploadId'],1,$draftFiles)['data'];
check($retryPublished['plant']['price']===null&&$retryPublished['plant']['photoKey']!==null,'fresh ticket recovers partial preparation with null price');
// Audit inspects drafts separately and refuses to repair unexpected draft archive/state.
$auditId=$drafts->create($ds,$dk(),['name'=>'Audit draft'])['data']['plant']['id'];$audit=new ProjectionMaintenance($db);
$cancelAudit=$audit->run('draft_owner',$cancelled,true);$expiryAudit=$audit->run('draft_owner',$expired,true);
check($cancelAudit['unpublished']===1&&$cancelAudit['consistent']===1&&$expiryAudit['unpublished']===1&&$expiryAudit['consistent']===1,'audit includes cancelled and expired drafts without reviving or misclassifying them');
$report=$audit->run('draft_owner',$auditId,true);
check($report['unpublished']===1&&$report['consistent']===1&&$report['repaired']===0&&$raw($auditId)['revision']===1,'audit/rebuild recognizes healthy unpublished state without publication');
$db->execute("INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,event_day,payload,source_data) VALUES (?,?,'unexpected','watering','2026-01-01','date','2026-01-01','{}','{}')",['draft_owner',$auditId]);
$report=$audit->run('draft_owner',$auditId,true);
check(isset($report['categories']->unpublished_archive)&&$report['analysisRequired']===1&&$report['repaired']===0,'draft audit reports real unexpected archive without hiding or repairing it');
check($historyService->page('draft_owner',['state'=>'all'])['items']===[]&&(new EventRepository($pdo))->list('draft_owner',$auditId)===[],'collection and repository history hide unpublished archive rows');
$db->execute('DELETE FROM care_events WHERE plant_id=?',[$auditId]);$drafts->cancel($ds,$dk(),$auditId);
// Real parallel processes exercise the same owner fence for creation and publication.
$savedRoot=$root;$root=$draftRoot;
$job=['action'=>'draft-create','sid'=>$ds,'requestKey'=>$dk(),'input'=>['name'=>'Concurrent draft']];
$children=[photoChild($job),photoChild($job)];$results=array_map('photoResult',$children);
$raceId=$results[0]['data']['plant']['id'];
check(array_column($results,'status')===[201,201]&&$results[1]['data']['plant']['id']===$raceId,'concurrent create with same key allocates one permanent plant ID');
$raceTicket=$uploadDraft($raceId);$job=['action'=>'commit','sid'=>$ds,'plant'=>$raceId,'uploadId'=>$raceTicket['uploadId'],'revision'=>1,'requestKey'=>$dk()];
$children=[photoChild($job),photoChild($job)];$results=array_map('photoResult',$children);
check(array_column($results,'status')===[200,200]&&$raw($raceId)['publication_state']==='published'&&$raw($raceId)['revision']===2,'concurrent publication commits one plant and one photo generation');
// Kill PHP after file preparation but before durable SQL metadata, then resume in a new process.
$crashId=$drafts->create($ds,$dk(),['name'=>'Interrupted draft','description'=>'Saved form'])['data']['plant']['id'];$crashTicket=$uploadDraft($crashId,false);$crashKeys=$sk($crashId,$crashTicket['uploadId']);
$db->execute("CREATE TRIGGER draft_crash_pause BEFORE UPDATE ON photo_uploads FOR EACH ROW DO SLEEP(4)");
$child=photoChild(['action'=>'prepare','sid'=>$ds,'plant'=>$crashId,'uploadId'=>$crashTicket['uploadId']]);
try{
    $deadline=microtime(true)+8;do{clearstatcache();$ready=is_file($draftFiles->path($crashKeys['photoKey']))&&is_file($draftFiles->path($crashKeys['photoThumbKey']));if(!$ready)usleep(30000);}while(!$ready&&microtime(true)<$deadline);
    if(!$ready)throw new RuntimeException('Draft crash point not reached');proc_terminate($child[0]);foreach([1,2] as $pipe)fclose($child[1][$pipe]);proc_close($child[0]);
}finally{$db->execute('DROP TRIGGER draft_crash_pause');}
check($repo->get('draft_owner',$crashId)===null&&$drafts->get($ds,$crashId)['plant']['description']==='Saved form','process interruption retains unpublished form without visible record');
check(photoResult(photoChild(['action'=>'prepare','sid'=>$ds,'plant'=>$crashId,'uploadId'=>$crashTicket['uploadId']]))['status']===200,'new process resumes draft preparation');
$drafts->publish($ds,$dk(),$crashId,$crashTicket['uploadId'],1,$draftFiles);$root=$savedRoot;
check($raw($crashId)['photo_key']===$crashKeys['photoKey'],'resumed draft publishes original stable prepared keys');
// Session/account fencing still protects both fresh operations and durable replays.
$sessionId=$drafts->create($ds,$dk(),['name'=>'Session draft'])['data']['plant']['id'];$sessionTicket=$uploadDraft($sessionId);
$db->execute("UPDATE users SET status='blocked' WHERE id='draft_owner'");
rejects(fn()=>$drafts->publish($ds,$dk(),$sessionId,$sessionTicket['uploadId'],1,$draftFiles),'blocked account cannot publish draft',401);
rejects(fn()=>$drafts->create($ds,$createKey,$form),'blocked account cannot replay create',401);
$db->execute("UPDATE users SET status='active' WHERE id='draft_owner'");$authSessions->revoke($ds);
rejects(fn()=>$drafts->publish($ds,$dk(),$sessionId,$sessionTicket['uploadId'],1,$draftFiles),'revoked session cannot publish draft',401);
$fresh=$authSessions->issue('draft_owner')['token'];
check($drafts->get($fresh,$sessionId)['plant']['name']==='Session draft','new valid session can recover its owner draft form');
$freshTicket=$drafts->ticket($fresh,$dk(),$sessionId,['size'=>strlen($source)],1)['data'];
check($freshTicket['uploadId']!==$sessionTicket['uploadId'],'new session obtains replacement ticket with fresh binding');
$activeTickets=(int)$db->execute("SELECT COUNT(*) FROM photo_uploads WHERE user_id='draft_owner' AND state IN ('issued','uploaded','prepared') AND expires_at>UTC_TIMESTAMP(6)")->fetchColumn();
$db->execute("UPDATE user_quotas SET parallel_uploads=? WHERE user_id='draft_owner'",[$activeTickets]);
rejects(fn()=>$photoTickets->issue($fresh,$dk(),$draftId,['size'=>strlen($source)],2),'draft ticket shares account-wide active upload quota with published plants',429);
$freshAgain=$drafts->ticket($fresh,$dk(),$sessionId,['size'=>strlen($source)],1)['data'];
check($freshAgain['uploadId']!==$freshTicket['uploadId'],'draft renewal works even at account active-ticket capacity');
$db->execute("UPDATE user_quotas SET parallel_uploads=2 WHERE user_id='draft_owner'");
check(!str_contains($db->execute('SELECT response_data FROM domain_operations WHERE user_id=? AND route_hash=? AND request_key=?',['draft_owner',hash('sha256','photo-draft-create',true),$createKey])->fetchColumn(),'token='),'durable draft receipt contains no signed capability');
