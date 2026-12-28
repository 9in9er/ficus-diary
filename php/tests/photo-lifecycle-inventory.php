<?php
declare(strict_types=1);
$p=$ld->create($ls,$lk(),['name'=>'Synthetic unknown blocks finalization'])['data']['plant']['id'];$ld->cancel($ls,$lk(),$p);$lage();
$orphan=\Ficus\LocalFiles::prefix($lu,$p).'photos/'.\Ficus\LocalFiles::uuid().'.webp';$lstorage($orphan);$r=$lrun('files',true,500);$lrun('finalize');
check($lparent($p)['draft_finalized_at']===null&&is_file($lf->path($orphan))&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key=?',[$orphan])->fetchColumn()===0,'lifecycle unknown draft file prevents reservation release without destructive enqueue');
$bad=dirname($lf->path($orphan)).DIRECTORY_SEPARATOR.'unexpected.bin';file_put_contents($bad,'synthetic invalid');$r=$lrun('files',true,500);
check($r['unsafe']>=1&&is_file($bad),'lifecycle inventory diagnoses invalid entry without removing it');
$outside=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-lifecycle-outside-'.bin2hex(random_bytes(8));mkdir($outside,0700);file_put_contents($outside.DIRECTORY_SEPARATOR.'outside.webp','synthetic outside');
$directory=dirname($lf->path($orphan));$held=$directory.'.held';rename($directory,$held);$linked=false;
try{
    if(PHP_OS_FAMILY==='Windows'){
        $command="New-Item -ItemType Junction -Path '".str_replace("'","''",$directory)."' -Target '".str_replace("'","''",$outside)."' -ErrorAction Stop | Out-Null";
        $process=proc_open(['powershell','-NoProfile','-NonInteractive','-Command',$command],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Inventory junction fixture unavailable');fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$linked=proc_close($process)===0;
    }else $linked=symlink($outside,$directory);
    if(!$linked)throw new RuntimeException('Inventory directory link fixture unavailable');$r=$lrun('files',true,500);
    check($r['unsafe']>=1&&file_get_contents($outside.DIRECTORY_SEPARATOR.'outside.webp')==='synthetic outside','lifecycle inventory refuses junction or directory symlink outside private root');
    $lrun('finalize');check($lparent($p)['draft_finalized_at']===null,'lifecycle finalization refuses linked namespace');
}finally{if($linked){if(PHP_OS_FAMILY==='Windows')rmdir($directory);else unlink($directory);}rename($held,$directory);}
$link=$directory.DIRECTORY_SEPARATOR.basename($orphan).'.'.bin2hex(random_bytes(12)).'.part';$linked=@symlink($outside.DIRECTORY_SEPARATOR.'outside.webp',$link);
if($linked){try{$r=$lrun('files',true,500);check($r['unsafe']>=1&&is_file($outside.DIRECTORY_SEPARATOR.'outside.webp'),'lifecycle inventory refuses file symlink without reading target');}finally{unlink($link);}}
elseif(PHP_OS_FAMILY!=='Windows')throw new RuntimeException('Required lifecycle file symlink fixture unavailable');
else echo "LIFECYCLE_SYMLINK Windows file symlink unavailable; Linux CI gate remains mandatory\n";
// First dry-run against a new root cannot create even lock directories.
$emptyRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));mkdir($emptyRoot,0700);$emptyFiles=new \Ficus\LocalFiles($emptyRoot);
$emptyLifecycle=new \Ficus\Next\PhotoLifecycle($db,$emptyFiles,$lp,\Ficus\Next\PhotoBackupProtection::isolated($emptyFiles),$lcursors);
$snapshot=fn()=>json_encode([$db->execute('SELECT * FROM plants ORDER BY id')->fetchAll(),$db->execute('SELECT * FROM photo_uploads ORDER BY id')->fetchAll(),$db->execute('SELECT * FROM photo_file_jobs ORDER BY id')->fetchAll()]);$before=$snapshot();
foreach(['tickets','drafts','files','finalize'] as $op)$emptyLifecycle->run($op,$lu,false,500);
check($snapshot()===$before&&scandir($emptyRoot)===['.','..'],'lifecycle all dry-run operations preserve SQL quotas leases files and lock artifacts');rmdir($emptyRoot);
$foreignOwner='lifecycle_foreign';(new \Ficus\Next\UserRepository($pdo))->create($foreignOwner,'lifecycle-foreign@example.invalid');$repo->create($foreignOwner,'lifecycle_foreign_parent','Synthetic foreign');$foreignId=\Ficus\LocalFiles::uuid();$foreignKey=\Ficus\LocalFiles::prefix($foreignOwner,'lifecycle_foreign_parent').'uploads/'.$foreignId.'.webp';
$db->execute("INSERT INTO photo_uploads(id,user_id,plant_id,expected_revision,expected_generation,session_hash,upload_key,byte_size,expires_at) VALUES (?,?,?,1,0,?,?,1,UTC_TIMESTAMP(6)-INTERVAL 1 SECOND)",[$foreignId,$foreignOwner,'lifecycle_foreign_parent',\Ficus\Next\Tokens::digest($ls),$foreignKey]);$lrun('tickets');
check($lrow($foreignId)['state']==='issued','lifecycle owner scope leaves other accounts expired tickets untouched');
$repo->create($lu,'lifecycle_conflicting','Synthetic invalid ownership');$badTicket=$lissue('lifecycle_conflicting');$db->execute('UPDATE photo_uploads SET upload_key=? WHERE id=?',[$foreignKey,$badTicket['uploadId']]);$lexpire($badTicket['uploadId']);$r=$lrun('tickets');
check($r['contradictions']>=1&&$lrow($badTicket['uploadId'])['state']==='issued'&&$db->execute('SELECT COUNT(*) FROM photo_file_jobs WHERE storage_key=?',[$foreignKey])->fetchColumn()===0,'lifecycle contradictory ticket ownership produces diagnostics without destructive jobs');
// Draft finalization has its own exact grace boundary, even without any files.
$boundaryDraft=$ld->create($ls,$lk(),['name'=>'Synthetic exact boundary'])['data']['plant']['id'];$ld->cancel($ls,$lk(),$boundaryDraft);
$db->execute("UPDATE plants SET draft_cleanup_safe_at='2026-01-01' WHERE id=?",[$boundaryDraft]);
$pdo->exec('SET timestamp=1767311999.999999');$lrun('finalize');check($lparent($boundaryDraft)['draft_finalized_at']===null,'lifecycle draft boundary minus microsecond preserves reservation');
$pdo->exec('SET timestamp=1767312000');try{$lrun('finalize');check($lparent($boundaryDraft)['draft_finalized_at']!==null,'lifecycle draft exact 24h boundary permits finalization');}finally{$pdo->exec('SET timestamp=0');}
// CLI emits aggregates and encrypted cursors, never private configuration or keys.
$cliEnv=['FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$database,'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,'FICUS_API_ORIGIN'=>'https://localhost','FICUS_AUTH_KEY_BASE64'=>base64_encode($security->key),'FICUS_PHOTO_STORAGE_ROOT'=>$lr,'FICUS_SQL_TESTS'=>'isolated'];
$lcli=function(array $args)use($cliEnv):array{
    $saved=[];foreach($cliEnv as $key=>$v){$saved[$key]=getenv($key);putenv($key.'='.$v);}
    try{$process=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/../bin/photo-lifecycle.php',...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Lifecycle CLI unavailable');fclose($pipes[0]);$raw=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);if($err!=='')throw new RuntimeException('Lifecycle CLI unsafe output');return ['code'=>$code,'raw'=>$raw,'data'=>json_decode($raw,true,32,JSON_THROW_ON_ERROR)];}
    finally{foreach($saved as $key=>$v)putenv($v===false?$key:$key.'='.$v);}
};
$r=$lcli(['--operation=tickets','--owner='.$lu,'--batch=1']);check(in_array($r['code'],[0,3],true)&&$r['data']['dry_run']===true&&$r['data']['tickets_checked']===1,'lifecycle CLI defaults to dry-run and limits tickets');
check(!str_contains($r['raw'],$lr)&&!str_contains($r['raw'],$config->password)&&!str_contains($r['raw'],$ls)&&!str_contains($r['raw'],$lu),'lifecycle CLI aggregate output and cursor omit private paths credentials and owner IDs');
$r=$lcli(['--operation=files','--all','--batch=1','--files=1']);check($r['data']['visited']<=1&&$r['data']['dry_run']===true,'lifecycle CLI global file scan is bounded');
$r=$lcli(['--operation=tickets','--owner='.$foreignOwner,'--apply']);check($r['code']===0&&$r['data']['terminal']===1&&$lrow($foreignId)['state']==='failed','lifecycle CLI explicit apply retires only the selected isolated owner');
// Timeout leaves the candidate state intact; a fresh bounded sweep resumes it.
$durationStart=microtime(true);$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$lu]);
try{$timed=$lifecycle->run('tickets',$lu,true,5,1);}finally{$second->rollBack();}
check(microtime(true)-$durationStart<3&&$timed['diagnostic']>=1&&$timed['cursor']!==null,'lifecycle SQL lock deadline returns bounded continuation without partial retirement');
foreach([[],['--all','--operation=unknown'],['--all','--operation=tickets','--owner='.$lu],['--all','--operation=tickets','--apply=false'],['--all','--operation=tickets','--seconds=301'],['--all','--operation=execute','--cursor=bad']] as $args)check($lcli($args)['code']===2,'lifecycle CLI rejects invalid or ambiguous controls');
