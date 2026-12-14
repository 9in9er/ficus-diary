<?php
declare(strict_types=1);
use Ficus\LocalFiles;
use Ficus\Next\{PhotoCleanup,PhotoCleanupPolicy,PhotoBackupProtection,PhotoTickets};

// Only generated accounts/images and a dedicated private, disposable root.
$cu='cleanup_owner';
(new \Ficus\Next\UserRepository($pdo))->create($cu,'cleanup@example.invalid');
$db->execute("UPDATE users SET status='active' WHERE id=?",[$cu]);$db->defaults($cu,$config);
$db->execute('UPDATE user_quotas SET upload_hourly=1000,upload_daily=1000,parallel_uploads=1000 WHERE user_id=?',[$cu]);
$cs=$authSessions->issue($cu)['token'];$ck=fn()=>bin2hex(random_bytes(16));
$cr=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));mkdir($cr,0700);
$cf=new LocalFiles($cr);$cp=new PhotoCleanupPolicy();$cb=PhotoBackupProtection::isolated($cf);
$cleanup=new PhotoCleanup($db,$cf,$cp,$cb);
$cm=new \Ficus\Next\DomainMutations($db,$authSessions);
$ct=new PhotoTickets($db,$authSessions,$cm,str_repeat('x',32),'https://localhost');
$cdomain=new \Ficus\Next\PlantDomainService($db,$repo,$cm,$config,new \Ficus\Next\DomainConfig());
$crefs=new \Ficus\Next\PhotoReferences($db,$cm,$cdomain,$repo);
$cimg=imagecreatetruecolor(20,10);ob_start();imagewebp($cimg,null,80);$cbytes=ob_get_clean();imagedestroy($cimg);
$cget=fn(string $p)=>$repo->photoParent($cu,$p);
$cphoto=function(string $p)use($ct,$cs,$ck,$cget,$cbytes,$cf):array{
    $r=(int)$cget($p)['revision'];$t=$ct->issue($cs,$ck(),$p,['size'=>strlen($cbytes)],$r)['data'];
    $ct->upload($cs,substr($t['url'],strpos($t['url'],'token=')+6),$cbytes,$cf);
    $ct->prepare($cs,$p,$t['uploadId'],$cf);$request=$ck();
    $receipt=$ct->commit($cs,$request,$p,$t['uploadId'],$r,$cf)['data'];
    return ['id'=>$t['uploadId'],'request'=>$request,'revision'=>$r,'receipt'=>$receipt];
};
$cage=function()use($db,$cu):void{
    $db->execute("UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY,next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE user_id=? AND state='pending'",[$cu]);
    $db->execute("UPDATE photo_uploads SET cleanup_safe_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE user_id=? AND state IN ('committed','failed')",[$cu]);
};
$cjob=function(string $p,string $key,string $reason='superseded')use($db,$cu):int{
    PhotoCleanupPolicy::enqueue($db,$cu,$p,$key,$reason);return (int)$db->execute('SELECT id FROM photo_file_jobs WHERE storage_key=?',[$key])->fetchColumn();
};
$cstate=fn(int $id)=>$db->execute('SELECT * FROM photo_file_jobs WHERE id=?',[$id])->fetch();
$cfile=function(string $p)use($cf,$cu,$cbytes):string{$k=LocalFiles::prefix($cu,$p).'photos/'.LocalFiles::uuid().'.webp';$cf->accept($k,$cbytes,strlen($cbytes));return $k;};
try {
    check($cp->superseded===86400&&$cp->detached===86400&&$cp->uncommitted===86400,'cleanup retention defaults to 24h');
    rejects(fn()=>new PhotoCleanupPolicy(0),'cleanup retention rejects unsafe zero');
    $repo->create($cu,'cleanup_pair','Synthetic pair');$first=$cphoto('cleanup_pair');$old=$cget('cleanup_pair');
    $secondPhoto=$cphoto('cleanup_pair');$current=$cget('cleanup_pair');
    $fresh=$cleanup->run($cu);check($fresh['grace']===4&&$fresh['ready']===0,'new superseded and staging jobs observe event-based grace');
    $cage();
    // Dry run must preserve exact SQL queue/tickets/references and filesystem contents.
    $snapshot=fn()=>json_encode([$db->execute('SELECT * FROM photo_file_jobs ORDER BY id')->fetchAll(),$db->execute('SELECT * FROM photo_uploads ORDER BY id')->fetchAll(),$db->execute('SELECT id,photo_key,photo_thumb_key,revision,photo_generation FROM plants ORDER BY id')->fetchAll()]);
    $before=$snapshot();$oldBytes=file_get_contents($cf->path($old['photo_key']));
    $dry=$cleanup->run($cu);check($dry['ready']===4&&$dry['deleted']===0&&$dry['bytes_freed']===0&&$snapshot()===$before&&file_get_contents($cf->path($old['photo_key']))===$oldBytes,'cleanup dry-run leaves files and SQL byte-for-byte unchanged');
    $blocked=(new PhotoCleanup($db,$cf,$cp,PhotoBackupProtection::unavailable()))->run($cu);
    check($blocked['protected_backup']===4&&is_file($cf->path($old['photo_key'])),'cleanup default backup guard fails closed');
    $done=$cleanup->run($cu,true);check($done['deleted']===4&&$done['bytes_freed']>0,'cleanup deletes old original thumb and completed staging');
    check(!file_exists($cf->path($old['photo_key']))&&!file_exists($cf->path($old['photo_thumb_key']))&&is_file($cf->path($current['photo_key']))&&is_file($cf->path($current['photo_thumb_key'])),'cleanup preserves current immutable pair');
    check($cleanup->run($cu,true)['found']===0,'cleanup completed jobs are not repeated');
    $ct->commit($cs,$first['request'],'cleanup_pair',$first['id'],$first['revision'],$cf);
    $ct->commit($cs,$ck(),'cleanup_pair',$first['id'],$first['revision'],$cf);
    check($cget('cleanup_pair')['photo_key']===$current['photo_key']&&!file_exists($cf->path($old['photo_key'])),'cleanup preserves durable old replay receipts without restoring references or bytes');
    foreach (['external','detach'] as $action) {
        $p='cleanup_'.$action;$repo->create($cu,$p,'Synthetic change');$cphoto($p);$was=$cget($p);
        if ($action==='external')$crefs->external($cs,$ck(),$p,'https://example.invalid/photo',(int)$was['revision'],(int)$was['photo_generation']);
        else $crefs->detach($cs,$ck(),$p,(int)$was['revision'],(int)$was['photo_generation']);
        $cage();$r=$cleanup->run($cu,true);check($r['deleted']===3&&!file_exists($cf->path($was['photo_key']))&&$cget($p)['photo_key']===null,'cleanup local to '.$action.' removes only retired bytes');
    }
    // Status flags do not authorize deletion; a deliberately incorrect job stays protected.
    foreach (['is_wishlisted','sold_at','hidden','deleted_at'] as $column) {
        $p='cleanup_status_'.$column;$repo->create($cu,$p,'Synthetic status');$cphoto($p);$v=$cget($p);
        $db->execute("UPDATE plants SET $column=".(in_array($column,['deleted_at','sold_at'],true)?'UTC_TIMESTAMP(6)':'1').' WHERE user_id=? AND id=?',[$cu,$p]);
        $jid=$cjob($p,$v['photo_key']);$cage();$r=$cleanup->run($cu,true);
        check($r['protected_references']>=1&&is_file($cf->path($v['photo_key']))&&$cstate($jid)['last_error']==='current_reference','cleanup retains current '.$column.' photo regardless of age');
    }
    $repo->create($cu,'cleanup_active','Synthetic active operation');
    $active=$ct->issue($cs,$ck(),'cleanup_active',['size'=>strlen($cbytes)],1)['data'];
    $ct->upload($cs,substr($active['url'],strpos($active['url'],'token=')+6),$cbytes,$cf);
    $at=$db->execute('SELECT * FROM photo_uploads WHERE id=?',[$active['uploadId']])->fetch();
    $aid=$cjob('cleanup_active',$at['upload_key'],'uncommitted');$cage();
    check($cleanup->run($cu,true)['protected_operations']>=1&&is_file($cf->path($at['upload_key'])),'cleanup protects active upload ticket');
    $stable=PhotoTickets::preparedKeys($cu,'cleanup_active',$at['id']);
    // Model partial prepare output whose SQL metadata rolled back.
    $cf->accept($stable['photoKey'],$cbytes,strlen($cbytes));$cjob('cleanup_active',$stable['photoKey'],'uncommitted');$cage();
    check($cleanup->run($cu,true)['protected_operations']>=2&&is_file($cf->path($stable['photoKey'])),'cleanup protects deterministic unacknowledged prepare output');
    $db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY WHERE id=?',[$at['id']]);$cage();
    check($cleanup->run($cu,true)['protected_operations']>=2,'cleanup does not collect expired tickets implicitly');
    \Ficus\Next\Connection::transaction($pdo,function()use($db,$ct,$cu){$db->user($cu,true);$db->execute('SELECT id FROM plants WHERE user_id=? AND id=? FOR UPDATE',[$cu,'cleanup_active']);$ct->retireTickets($cu,'cleanup_active');});
    $db->execute("UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE plant_id='cleanup_active'");
    $r=$cleanup->run($cu);check($r['grace']>=2&&is_file($cf->path($stable['photoKey'])),'cleanup grace restarts at terminal transition even for an old job');
    $cage();$r=$cleanup->run($cu,true);check($r['deleted']===2&&$r['missing']===1,'cleanup retired ticket removes exact registered stable outputs and staging');
    $repo->create($cu,'cleanup_invalid','Synthetic invalid jobs');
    $otherKey=LocalFiles::prefix('domain_other','cleanup_invalid').'photos/'.LocalFiles::uuid().'.webp';
    foreach ([$otherKey,'../outside.webp',LocalFiles::prefix($cu,'cleanup_invalid').'photos/not-a-uuid.webp'] as $bad) {
        $j=$cjob('cleanup_invalid',$bad);$cage();$r=$cleanup->run($cu,true);check($cstate($j)['state']==='diagnostic','cleanup rejects foreign key or traversal or malformed namespace');
    }
    $orphan=$cfile('cleanup_invalid');$j=$cjob('missing_parent',$orphan);$cage();$cleanup->run($cu,true);
    check($cstate($j)['state']==='diagnostic'&&is_file($cf->path($orphan)),'cleanup missing parent does not establish deletion authority');
    $conflict=$cfile('cleanup_invalid');$j=$cjob('cleanup_invalid',$conflict);$repo->create('domain_other','cleanup_cross','Synthetic contradiction');
    $db->execute("UPDATE plants SET photo_key=? WHERE user_id='domain_other' AND id='cleanup_cross'",[$conflict]);$cage();$cleanup->run($cu,true);
    check($cstate($j)['last_error']==='reference_conflict'&&is_file($cf->path($conflict)),'cleanup global reference lookup detects contradictory owner');
    $missing=LocalFiles::prefix($cu,'cleanup_invalid').'photos/'.LocalFiles::uuid().'.webp';$j=$cjob('cleanup_invalid',$missing);$cage();
    check($cleanup->run($cu,true)['missing']===1&&$cstate($j)['state']==='done','cleanup nonexistent regular key is idempotent after validation');
    // Precise SQL microsecond boundary, fixed session clock avoids timing races.
    $boundary=$cfile('cleanup_invalid');$j=$cjob('cleanup_invalid',$boundary);$db->execute("UPDATE photo_file_jobs SET created_at='2026-01-01',eligible_at='2026-01-02',next_attempt_at='2026-01-01' WHERE id=?",[$j]);
    $pdo->exec('SET timestamp=1767311999.999999');$r=$cleanup->run($cu);check($r['grace']>=1&&is_file($cf->path($boundary)),'cleanup grace boundary minus one microsecond retains file');
    $pdo->exec('SET timestamp=1767312000');$r=$cleanup->run($cu,true);check($cstate($j)['state']==='done','cleanup exact 24h boundary permits deletion');$pdo->exec('SET timestamp=0');
    require __DIR__.'/photo-cleanup-faults.php';
    require __DIR__.'/photo-cleanup-concurrency.php';
    require __DIR__.'/photo-cleanup-cli.php';
    require __DIR__.'/photo-cleanup-performance.php';
} finally {
    $pdo->exec('SET timestamp=0');
    // Keep this synthetic root for evidence, consistent with prior photo fixtures.
}
