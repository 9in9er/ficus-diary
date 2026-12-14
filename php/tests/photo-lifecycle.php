<?php
declare(strict_types=1);
use Ficus\LocalFiles;
use Ficus\Next\{DomainMutations,DomainConfig,PlantDomainService,PhotoTickets,PhotoDrafts,PhotoCleanup,PhotoCleanupPolicy,PhotoBackupProtection,PhotoLifecycle,PhotoLifecycleCursor};

$lu='lifecycle_owner';(new \Ficus\Next\UserRepository($pdo))->create($lu,'lifecycle@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id=?",[$lu]);$db->defaults($lu,$config);$db->execute('UPDATE user_quotas SET upload_hourly=2000,upload_daily=2000,parallel_uploads=2000 WHERE user_id=?',[$lu]);
$ls=$authSessions->issue($lu)['token'];$lk=fn()=>bin2hex(random_bytes(16));
$lr=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));mkdir($lr,0700);$lf=new LocalFiles($lr);
$lp=new PhotoCleanupPolicy();$lb=PhotoBackupProtection::isolated($lf);$lcursors=new PhotoLifecycleCursor($security->key);
$lifecycle=new PhotoLifecycle($db,$lf,$lp,$lb,$lcursors);$lw=new PhotoCleanup($db,$lf,$lp,$lb);
$lm=new DomainMutations($db,$authSessions);$ldomain=new PlantDomainService($db,$repo,$lm,$config,new DomainConfig());$lt=new PhotoTickets($db,$authSessions,$lm,str_repeat('x',32),'https://localhost');$ld=new PhotoDrafts($db,$authSessions,$lm,$ldomain,$lt);
$image=imagecreatetruecolor(16,16);ob_start();imagewebp($image,null,80);$lbytes=ob_get_clean();imagedestroy($image);
$lrow=fn(string $id)=>$db->execute('SELECT * FROM photo_uploads WHERE id=?',[$id])->fetch();
$lparent=fn(string $id)=>$repo->photoParent($lu,$id);
$lissue=function(string $plant,string $state='issued',bool $draft=false)use($lt,$ld,$ls,$lk,$lbytes,$lparent,$lf):array{
    $r=(int)$lparent($plant)['revision'];$request=$lk();$ticket=$draft?$ld->ticket($ls,$request,$plant,['size'=>strlen($lbytes)],$r)['data']:$lt->issue($ls,$request,$plant,['size'=>strlen($lbytes)],$r)['data'];$ticket['token']=substr($ticket['url'],strpos($ticket['url'],'token=')+6);$ticket['request']=$request;$ticket['revision']=$r;
    if($state!=='issued')$lt->upload($ls,$ticket['token'],$lbytes,$lf);
    if(in_array($state,['prepared','committed'],true))$lt->prepare($ls,$plant,$ticket['uploadId'],$lf);
    if($state==='committed')$lt->commit($ls,$lk(),$plant,$ticket['uploadId'],$r,$lf);
    return $ticket;
};
$lage=function()use($db,$lu):void{
    $db->execute("UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY,next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE user_id=? AND state='pending'",[$lu]);
    $db->execute("UPDATE photo_uploads SET cleanup_safe_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE user_id=? AND state IN ('failed','committed')",[$lu]);
    $db->execute("UPDATE plants SET draft_cleanup_safe_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE user_id=? AND draft_cleanup_safe_at IS NOT NULL",[$lu]);
};
$lexpire=fn(string $id)=>$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$id]);
$lrun=fn(string $op,bool $apply=true,int $batch=100,?string $cursor=null)=>$lifecycle->run($op,$lu,$apply,$batch,30,$cursor);
$lstorage=function(string $base,?string $suffix=null)use($lf):string{$path=$lf->path($base,true).($suffix??'');file_put_contents($path,'synthetic leftover');return $base.($suffix??'');};

foreach(['issued','uploaded','prepared'] as $state){
    $p='lifecycle_'.$state;$repo->create($lu,$p,'Synthetic '.$state);$t=$lissue($p,$state);$lexpire($t['uploadId']);
    $before=$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE user_id=?',[$lu])->fetchColumn();$r=$lrun('tickets',false);
    check($lrow($t['uploadId'])['state']===$state&&$r['expired_stale']>=1&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE user_id=?',[$lu])->fetchColumn()===$before,'lifecycle dry-run preserves expired '.$state.' state and queue');
    $r=$lrun('tickets');$row=$lrow($t['uploadId']);
    check($row['state']==='failed'&&$row['cleanup_safe_at']!==null&&count($db->execute('SELECT id FROM photo_file_jobs WHERE source_upload_id=?',[$t['uploadId']])->fetchAll())===3,'lifecycle expires '.$state.' and registers staging and stable outputs atomically');
    $snapshot=$db->execute('SELECT id,eligible_at,created_at,state FROM photo_file_jobs WHERE source_upload_id=? ORDER BY id',[$t['uploadId']])->fetchAll();$safe=$row['cleanup_safe_at'];$lrun('tickets');
    check($snapshot===$db->execute('SELECT id,eligible_at,created_at,state FROM photo_file_jobs WHERE source_upload_id=? ORDER BY id',[$t['uploadId']])->fetchAll()&&$lrow($t['uploadId'])['cleanup_safe_at']===$safe,'lifecycle repeat does not reset '.$state.' safe time or grace');
}
$repo->create($lu,'lifecycle_active','Synthetic active');$active=$lissue('lifecycle_active','prepared');$r=$lrun('tickets');check($lrow($active['uploadId'])['state']==='prepared'&&$r['protected_operations']>=1,'lifecycle protects ticket that can still commit');
foreach(['revision','photo_generation'] as $column){$p='lifecycle_stale_'.$column;$repo->create($lu,$p,'Synthetic stale');$t=$lissue($p,'uploaded');$db->execute("UPDATE plants SET $column=$column+1 WHERE id=?",[$p]);$lrun('tickets');check($lrow($t['uploadId'])['state']==='failed','lifecycle retires stale '.$column);}
$repo->create($lu,'lifecycle_committed','Synthetic committed');$committed=$lissue('lifecycle_committed','committed');$published=$lparent('lifecycle_committed');$lrun('tickets');
check($lrow($committed['uploadId'])['state']==='committed'&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key IN (?,?)',[$published['photo_key'],$published['photo_thumb_key']])->fetchColumn()===0,'lifecycle committed ticket only registers staging and preserves current originals');
$committedPartial=$lstorage($published['photo_key'],'.'.bin2hex(random_bytes(12)).'.part');
$repo->create($lu,'lifecycle_partial','Synthetic rollback partial');$partial=$lissue('lifecycle_partial','uploaded');$stable=PhotoTickets::preparedKeys($lu,'lifecycle_partial',$partial['uploadId']);
$lstorage($stable['photoKey']);$part=$lstorage($stable['photoThumbKey'],'.'.bin2hex(random_bytes(12)).'.part');$uploadPartial=$lstorage($lrow($partial['uploadId'])['upload_key'],'.'.bin2hex(random_bytes(12)).'.part');$lexpire($partial['uploadId']);$lrun('tickets');
$filesBefore=$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key=?',[$part])->fetchColumn();$r=$lrun('files',false,500);
check($r['terminal_leftovers']>=1&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key=?',[$part])->fetchColumn()===$filesBefore,'lifecycle discovers exact terminal partial without changing dry-run queue');
$lrun('files',true,500);$j=$db->execute('SELECT * FROM photo_file_jobs WHERE storage_key=?',[$part])->fetch();check($j&&$j['source_upload_id']===$partial['uploadId'],'lifecycle registers partial from shared deterministic prepare keys after rollback');
$unknown=LocalFiles::prefix($lu,'lifecycle_partial').'photos/'.LocalFiles::uuid().'.webp';$lstorage($unknown);$r=$lrun('files',true,500);check($r['unknown']>=1&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key=?',[$unknown])->fetchColumn()===0&&is_file($lf->path($unknown)),'lifecycle unknown orphan is diagnostic only and never destructive');
$lage();$r=$lw->run($lu,true,500);check(!file_exists($lf->path($stable['photoKey']))&&!file_exists($lf->path($stable['photoThumbKey']).substr($part,strlen($stable['photoThumbKey'])))&&is_file($lf->path($unknown))&&is_file($lf->path($published['photo_key'])),'lifecycle existing worker deletes proven partials and retains unknown and committed files');
check(!file_exists($lf->path($published['photo_key']).substr($committedPartial,strlen($published['photo_key'])))&&!file_exists($lf->path($lrow($partial['uploadId'])['upload_key']).substr($uploadPartial,strlen($lrow($partial['uploadId'])['upload_key']))),'lifecycle cleans committed-output and interrupted-PUT partials without deleting current image');

$createKey=$lk();$draft=$ld->create($ls,$createKey,['name'=>'Synthetic to finalize','description'=>'Synthetic disposable form'])['data']['plant']['id'];$draftTicket=$lissue($draft,'prepared',true);$draftRow=$lrow($draftTicket['uploadId']);
$draftPart=$lstorage(PhotoTickets::preparedKeys($lu,$draft,$draftTicket['uploadId'])['photoKey'],'.'.bin2hex(random_bytes(12)).'.part');
$ld->cancel($ls,$lk(),$draft);$cancelledSafe=$lparent($draft)['draft_cleanup_safe_at'];$lrun('drafts');check($lparent($draft)['draft_cleanup_safe_at']===$cancelledSafe,'lifecycle preserves explicit draft cancellation safe time');
$r=$lrun('finalize');check($lparent($draft)['draft_finalized_at']===null&&$r['waiting_cleanup']>=1,'lifecycle waits for worker acknowledgements before releasing draft reservation');
$lrun('files',true,500);$lage();$lw->run($lu,true,500);
$db->execute("UPDATE plants SET draft_cleanup_safe_at=UTC_TIMESTAMP(6) WHERE id=?",[$draft]);$r=$lrun('finalize');check($r['grace']>=1&&$lparent($draft)['draft_finalized_at']===null,'lifecycle draft grace remains required even when all jobs are done');$lage();
$resourceUsed=(int)$db->execute('SELECT COUNT(*) FROM plants WHERE user_id=? AND draft_finalized_at IS NULL',[$lu])->fetchColumn();$db->execute('UPDATE users SET plant_limit_override=? WHERE id=?',[$resourceUsed,$lu]);
rejects(fn()=>$ldomain->mutate($ls,'create-before-finalize',$lk(),'create',null,['name'=>'Quota probe'],null),'lifecycle reservation blocks new plant until finalization',429);
$blocked=new PhotoLifecycle($db,$lf,$lp,PhotoBackupProtection::unavailable(),$lcursors);$blocked->run('finalize',$lu,true);check($lparent($draft)['draft_finalized_at']===null,'lifecycle production backup guard blocks reservation release');
$before=$lparent($draft);$lrun('finalize',false);check($lparent($draft)===$before,'lifecycle dry-run finalization preserves form quotas and fence');
$r=$lrun('finalize');$fence=$lparent($draft);check($fence['draft_finalized_at']!==null&&$fence['name']===''&&$fence['description']===null&&$r['reservations_released']===1,'lifecycle finalization clears form and frees quota while retaining parent ID fence');
$ldomain->mutate($ls,'create-after-finalize',$lk(),'create',null,['name'=>'Quota released'],null);check(true,'lifecycle creation succeeds after reservation release');$db->execute('UPDATE users SET plant_limit_override=NULL WHERE id=?',[$lu]);
check($lrow($draftTicket['uploadId'])['state']==='failed'&&$lparent($draft)['publication_state']==='cancelled','lifecycle retains composite-FK ticket evidence and cancelled fence');
rejects(fn()=>$repo->create($lu,$draft,'Reused ID'),'lifecycle permanent plant ID cannot be reused');
rejects(fn()=>$ld->create($ls,$createKey,['name'=>'Synthetic to finalize','description'=>'Synthetic disposable form']),'lifecycle old create receipt cannot resurrect finalized draft',410);
rejects(fn()=>$ld->ticket($ls,$draftTicket['request'],$draft,['size'=>strlen($lbytes)],1),'lifecycle old ticket receipt cannot revive finalized draft',410);
rejects(fn()=>$lt->upload($ls,$draftTicket['token'],$lbytes,$lf),'lifecycle old PUT cannot rewrite finalized staging',410);
rejects(fn()=>$lt->prepare($ls,$draft,$draftTicket['uploadId'],$lf),'lifecycle old prepare cannot recreate finalized versions',410);
rejects(fn()=>$lt->commit($ls,$lk(),$draft,$draftTicket['uploadId'],1,$lf),'lifecycle old commit cannot publish finalized draft',410);
rejects(fn()=>$ld->publish($ls,$lk(),$draft,$draftTicket['uploadId'],1,$lf),'lifecycle old publish cannot restore finalized draft',410);
check($lrun('finalize')['reservations_released']===0,'lifecycle repeated finalization never releases quota twice');

foreach(['expired','active','history','reference'] as $case){
    $p=$ld->create($ls,$lk(),['name'=>'Synthetic '.$case])['data']['plant']['id'];
    if($case!=='active')$db->execute('UPDATE plants SET draft_expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$p]);
    if($case==='history')$db->execute("INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,event_day,payload,source_data) VALUES (?,?,'unexpected','watering','2026-01-01','date','2026-01-01','{}','{}')",[$lu,$p]);
    if($case==='reference')$db->execute('UPDATE plants SET photo_key=? WHERE id=?',[LocalFiles::prefix($lu,$p).'photos/'.LocalFiles::uuid().'.webp',$p]);
    $r=$lrun('drafts');$row=$lparent($p);
    check($case==='expired'?$row['publication_state']==='cancelled':$row['publication_state']==='draft','lifecycle handles '.$case.' draft without clearing anomalies or active form');
}
check($lparent('lifecycle_committed')['publication_state']==='published'&&$lparent('lifecycle_committed')['photo_key']===$published['photo_key'],'lifecycle draft collector never changes published plants');
$lactiveDirs=LocalFiles::prefix($lu,'lifecycle_active').'photos/'.LocalFiles::uuid().'.webp';$lstorage($lactiveDirs);
$cursor=null;$visited=0;$pages=0;do{$page=$lifecycle->run('files',$lu,false,2,30,$cursor);$visited+=$page['visited'];$cursor=$page['cursor'];$pages++;if($pages>100)throw new RuntimeException('Inventory continuation did not finish');check($page['visited']<=2,'lifecycle inventory obeys per-page entry bound');}while($cursor!==null);
check($visited>5&&$pages>2,'lifecycle inventory resumes through encrypted cursor to completion');
$page=$lrun('tickets',false,1);check($page['cursor']!==null&&!str_contains($page['cursor'],$lu),'lifecycle ticket pagination emits opaque cursor');
rejects(fn()=>$lifecycle->run('tickets','domain_other',false,1,30,$page['cursor']),'lifecycle cursor cannot cross owner scope');
rejects(fn()=>$lifecycle->run('drafts',$lu,false,1,30,$page['cursor']),'lifecycle cursor cannot cross operation scope');
rejects(fn()=>$lrun('files',false,1,'../unsafe'),'lifecycle rejects traversal cursor');
require __DIR__.'/photo-lifecycle-recovery.php';
