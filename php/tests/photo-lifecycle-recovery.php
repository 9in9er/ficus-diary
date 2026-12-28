<?php
declare(strict_types=1);
// Transaction, process and concurrent operation cases use real independent connections.
$lchild=function(array $job,string $script='photo-lifecycle-worker.php')use($database,$security,$lr,$lu):array{
    $job+=['database'=>$database,'key'=>base64_encode($security->key),'root'=>$lr,'owner'=>$lu];
    $p=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/'.$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('Lifecycle child unavailable');fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);return [$p,$pipes];
};
$lresult=function(array $child):array{[$p,$pipes]=$child;$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0||$err!=='')throw new RuntimeException('Lifecycle child failed');return json_decode($out,true,32,JSON_THROW_ON_ERROR);};
$lkill=function(array $child):void{proc_terminate($child[0]);foreach([1,2] as $i)fclose($child[1][$i]);proc_close($child[0]);};
$lwait=function(callable $condition):void{$end=microtime(true)+8;do{clearstatcache();if($condition())return;usleep(20000);}while(microtime(true)<$end);throw new RuntimeException('Lifecycle barrier not reached');};
$repo->create($lu,'lifecycle_rollback','Synthetic atomic retirement');$rollback=$lissue('lifecycle_rollback','uploaded');$lexpire($rollback['uploadId']);
$db->execute("CREATE TRIGGER lifecycle_enqueue_rollback BEFORE INSERT ON photo_file_jobs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
try{$r=$lrun('tickets');}finally{$db->execute('DROP TRIGGER lifecycle_enqueue_rollback');}
check($lrow($rollback['uploadId'])['state']==='uploaded'&&$lrow($rollback['uploadId'])['cleanup_safe_at']===null&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE source_upload_id=?',[$rollback['uploadId']])->fetchColumn()===0,'lifecycle SQL failure rolls retirement and all enqueues back together');
$lrun('tickets');check($lrow($rollback['uploadId'])['state']==='failed','lifecycle resumes atomic retirement after SQL rollback');
// Kill PHP while the first INSERT is executing after its ticket UPDATE; no partial commit.
$repo->create($lu,'lifecycle_kill','Synthetic interrupted collector');$crash=$lissue('lifecycle_kill','uploaded');$lexpire($crash['uploadId']);
$retireBarrier='lifecycle_retire_'.$database;
$db->execute("CREATE TRIGGER lifecycle_retirement_pause BEFORE INSERT ON photo_file_jobs FOR EACH ROW BEGIN DO GET_LOCK('$retireBarrier',0); DO SLEEP(4); END");
$child=$lchild(['operation'=>'tickets']);
try{$lwait(fn()=>$db->execute('SELECT IS_USED_LOCK(?)',[$retireBarrier])->fetchColumn()!==null);$lkill($child);}finally{$db->execute('DROP TRIGGER lifecycle_retirement_pause');}
check($lrow($crash['uploadId'])['state']==='uploaded'&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE source_upload_id=?',[$crash['uploadId']])->fetchColumn()===0,'lifecycle killed retirement never loses enqueue transaction');
$lrun('tickets');check($lrow($crash['uploadId'])['state']==='failed','lifecycle new process resumes interrupted collector');
// Two collectors serialize a single transition, without extending an already-set grace.
$repo->create($lu,'lifecycle_two','Synthetic two collectors');$two=$lissue('lifecycle_two');$lexpire($two['uploadId']);
$results=array_map($lresult,[$lchild(['operation'=>'tickets']),$lchild(['operation'=>'tickets'])]);
check(array_sum(array_column($results,'terminal'))===1&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE source_upload_id=?',[$two['uploadId']])->fetchColumn()===3,'lifecycle concurrent collectors retire and register exactly once');
// Actual interrupted prepare leaves both real WebP versions without SQL metadata.
$repo->create($lu,'lifecycle_prepare_crash','Synthetic interrupted prepare');$preparedCrash=$lissue('lifecycle_prepare_crash','uploaded');$preparedKeys=\Ficus\Next\PhotoTickets::preparedKeys($lu,'lifecycle_prepare_crash',$preparedCrash['uploadId']);
$db->execute("CREATE TRIGGER lifecycle_prepare_pause BEFORE UPDATE ON photo_uploads FOR EACH ROW DO SLEEP(4)");
$child=$lchild(['action'=>'prepare','sid'=>$ls,'plant'=>'lifecycle_prepare_crash','uploadId'=>$preparedCrash['uploadId']],'photo-worker.php');
try{$lwait(fn()=>is_file($lf->path($preparedKeys['photoKey']))&&is_file($lf->path($preparedKeys['photoThumbKey'])));$lkill($child);}finally{$db->execute('DROP TRIGGER lifecycle_prepare_pause');}
check($lrow($preparedCrash['uploadId'])['state']==='uploaded'&&$lrow($preparedCrash['uploadId'])['prepared_key']===null,'lifecycle actual PHP interruption retains both deterministic files without SQL metadata');
$lexpire($preparedCrash['uploadId']);$lrun('tickets');$lage();$lw->run($lu,true,500);
check(!file_exists($lf->path($preparedKeys['photoKey']))&&!file_exists($lf->path($preparedKeys['photoThumbKey'])),'lifecycle reuses shared keys to clean both outputs after actual prepare crash');
// Races with valid operations: either successful operation or safe state conflict is legal.
foreach(['upload','prepare','commit','draft-renew','draft-cancel'] as $action){
    $isDraft=str_starts_with($action,'draft-');$p=$isDraft?$ld->create($ls,$lk(),['name'=>'Synthetic race'])['data']['plant']['id']:'lifecycle_race_'.$action;
    if(!$isDraft)$repo->create($lu,$p,'Synthetic race');$state=match($action){'prepare'=>'uploaded','commit'=>'prepared',default=>'issued'};$t=$lissue($p,$state,$isDraft);
    // Revision changes make non-draft tickets provably stale. Draft cancellation
    // and renewal run against the draft collector after confirmed expiry.
    if($isDraft)$db->execute('UPDATE plants SET draft_expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$p]);
    else $lexpire($t['uploadId']);
    $second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$lu]);
    try{
        $collect=$lchild(['operation'=>$isDraft?'drafts':'tickets']);
        $actor=$lchild(['action'=>$action,'sid'=>$ls,'plant'=>$p,'uploadId'=>$t['uploadId'],'revision'=>$t['revision'],'requestKey'=>$lk(),'size'=>strlen($lbytes),'token'=>$t['token'],'bytes'=>base64_encode($lbytes)],'photo-worker.php');usleep(100000);
    }finally{$second->commit();}
    $collected=$lresult($collect);$operated=$lresult($actor);
    check(in_array($operated['status'],[200,409,410],true)&&$lrow($t['uploadId'])['state']==='failed'&&$lparent($p)['photo_key']===null,'lifecycle collector race with '.$action.' cannot publish or restore retired files');
}
// Also exercise successful, still-valid operations; a collector must not retire them.
foreach(['upload','prepare','commit'] as $action){
    $p='lifecycle_valid_'.$action;$repo->create($lu,$p,'Synthetic valid concurrency');$state=match($action){'prepare'=>'uploaded','commit'=>'prepared',default=>'issued'};$t=$lissue($p,$state);
    $second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$lu]);
    try{$collector=$lchild(['operation'=>'tickets']);$actor=$lchild(['action'=>$action,'sid'=>$ls,'plant'=>$p,'uploadId'=>$t['uploadId'],'revision'=>$t['revision'],'requestKey'=>$lk(),'token'=>$t['token'],'bytes'=>base64_encode($lbytes)],'photo-worker.php');usleep(100000);}
    finally{$second->commit();}
    $lresult($collector);$result=$lresult($actor);$expected=match($action){'prepare'=>'prepared','commit'=>'committed',default=>'uploaded'};
    check($result['status']===200&&$lrow($t['uploadId'])['state']===$expected,'lifecycle concurrent collector preserves successful valid '.$action);
}
$renewDraft=$ld->create($ls,$lk(),['name'=>'Synthetic valid renewal'])['data']['plant']['id'];$renewOld=$lissue($renewDraft,'uploaded',true);$lexpire($renewOld['uploadId']);
$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$lu]);
try{$collector=$lchild(['operation'=>'tickets']);$renewer=$lchild(['action'=>'draft-renew','sid'=>$ls,'plant'=>$renewDraft,'revision'=>1,'requestKey'=>$lk(),'size'=>strlen($lbytes)],'photo-worker.php');usleep(100000);}finally{$second->commit();}
$lresult($collector);$result=$lresult($renewer);$renewId=$result['data']['uploadId']??'';
check($result['status']===200&&$lrow($renewOld['uploadId'])['state']==='failed'&&$lrow($renewId)['state']==='issued','lifecycle collector and valid renewal leave one usable replacement ticket');
$renewSnapshot=$db->execute('SELECT eligible_at,created_at FROM photo_file_jobs WHERE source_upload_id=? ORDER BY id',[$renewOld['uploadId']])->fetchAll();$lrun('tickets');
check($renewSnapshot===$db->execute('SELECT eligible_at,created_at FROM photo_file_jobs WHERE source_upload_id=? ORDER BY id',[$renewOld['uploadId']])->fetchAll(),'lifecycle renewed old ticket collection never extends existing grace');
// Worker and collector share the owner fence and the existing queue.
$lage();$collect=$lchild(['operation'=>'tickets']);$worker=$lchild(['batch'=>500],'photo-cleanup-worker.php');$lresult($collect);$workerResult=$lresult($worker);
check($workerResult['deleted']+$workerResult['missing']>0&&is_file($lf->path($published['photo_key'])),'lifecycle collector concurrent with worker retains published photo');
// Finalization rollback/crash leaves reservation and minimal identity intact.
$finalDraft=$ld->create($ls,$lk(),['name'=>'Synthetic finalization interruption'])['data']['plant']['id'];$ld->cancel($ls,$lk(),$finalDraft);$lage();
$db->execute("CREATE TRIGGER lifecycle_finalize_rollback BEFORE UPDATE ON plants FOR EACH ROW BEGIN IF NEW.draft_finalized_at IS NOT NULL AND OLD.draft_finalized_at IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic finalize rollback'; END IF; END");
try{$lrun('finalize');}finally{$db->execute('DROP TRIGGER lifecycle_finalize_rollback');}
check($lparent($finalDraft)['draft_finalized_at']===null&&$lparent($finalDraft)['name']!=='','lifecycle SQL rollback preserves draft form and reservation');
$finalBarrier='lifecycle_finalize_'.$database;
$db->execute("CREATE TRIGGER lifecycle_finalize_pause BEFORE UPDATE ON plants FOR EACH ROW BEGIN IF NEW.draft_finalized_at IS NOT NULL AND OLD.draft_finalized_at IS NULL THEN DO GET_LOCK('$finalBarrier',0); DO SLEEP(4); END IF; END");
$child=$lchild(['operation'=>'finalize']);try{$lwait(fn()=>$db->execute('SELECT IS_USED_LOCK(?)',[$finalBarrier])->fetchColumn()!==null);$lkill($child);}finally{$db->execute('DROP TRIGGER lifecycle_finalize_pause');}
check($lparent($finalDraft)['draft_finalized_at']===null,'lifecycle killed finalization preserves reservation until retry');
$finalCollector=$lchild(['operation'=>'finalize']);$retryCreate=$lchild(['action'=>'draft-create','sid'=>$ls,'requestKey'=>$createKey,'input'=>['name'=>'Synthetic to finalize','description'=>'Synthetic disposable form']],'photo-worker.php');$lresult($finalCollector);$replay=$lresult($retryCreate);
check($lparent($finalDraft)['draft_finalized_at']!==null&&$replay['status']===410,'lifecycle finalizer and old create replay preserve permanent fences concurrently');
require __DIR__.'/photo-lifecycle-inventory.php';
require __DIR__.'/photo-lifecycle-performance.php';
