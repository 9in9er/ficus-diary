<?php
declare(strict_types=1);
use Ficus\LocalFiles;
use Ficus\Next\{AccountDeletion,AccountDeletionWorker,AccountExport,Api,AuthApi,AuthMiddleware,Passwords,PhotoBackupProtection,PhotoCleanupPolicy,PhotoLifecycleCursor,PhotoReads,PlantService,RateLimiter,SessionRepository,Tokens};

$deletionRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));
mkdir($deletionRoot,0700);
$deletionFiles=new LocalFiles($deletionRoot);
$deletionProtection=PhotoBackupProtection::isolated($deletionFiles);
$deletionWorker=static fn()=>new AccountDeletionWorker($db,$deletionFiles,PhotoCleanupPolicy::environment(),$deletionProtection,new PhotoLifecycleCursor($security->key));
$deletionApi=new Api(new AuthMiddleware($authSessions,$config->origin),new PlantService($repo),new RateLimiter($pdo),static fn()=>null,new AuthApi($auth,$config,$security));
$deletePost=static fn(string $route,array $session,array $body,array $headers=[])=>$deletionApi->handle('POST','/api/v1/'.$route,
    $headers+['Origin'=>$config->origin,'Content-Type'=>'application/json','X-CSRF-Token'=>$session['csrf']],
    [SessionRepository::COOKIE=>$session['token']],[],json_encode($body,JSON_THROW_ON_ERROR));
$deletionPassword='synthetic deletion fixture phrase';
$makeDeletionOwner=static function(string $owner)use($users,$db,$config,$authSessions,$deletionPassword):array{
    $users->create($owner,$owner.'@example.invalid');
    $db->defaults($owner,$config);
    $db->execute("UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP(6),password_hash=? WHERE id=?",[(new Passwords())->hash($deletionPassword),$owner]);
    return $authSessions->issue($owner);
};
$makeDeletionFile=static function(string $owner,string $plant,string $folder='photos')use($deletionFiles,$source):string{
    $key=LocalFiles::prefix($owner,$plant).$folder.'/'.LocalFiles::uuid().'.webp';
    file_put_contents($deletionFiles->path($key,true),$source);
    return $key;
};
$ageDeletionJobs=static function(string $owner)use($db):void{
    $db->execute('UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND,next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE user_id=?',[$owner]);
    $db->execute("UPDATE photo_uploads SET cleanup_safe_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE user_id=? AND state IN ('failed','committed')",[$owner]);
};
$oldSetting=getenv('FICUS_ACCOUNT_DELETION');
$owner='deletion_fixture_a';$foreign='deletion_fixture_b';
$originalSession=$makeDeletionOwner($owner);$foreignSession=$makeDeletionOwner($foreign);
try {
    putenv('FICUS_ACCOUNT_DELETION');
    check($deletePost('auth/reauth/account-deletion',$originalSession,['password'=>$deletionPassword])['status']===404,'account deletion defaults to disabled');
    putenv('FICUS_ACCOUNT_DELETION=isolated');
    $prep=static function(array $session)use($deletePost,$deletionPassword):array{
        $reply=$deletePost('auth/reauth/account-deletion',$session,['password'=>$deletionPassword]);
        if($reply['status']!==200)throw new RuntimeException('Deletion reauth fixture failed');
        preg_match('/=([a-f0-9]{64});/',$reply['headers']['Set-Cookie'],$match);
        return [['token'=>$match[1],'csrf'=>$reply['body']['data']['csrfToken']],$reply['body']['data']['proof']];
    };
    check($deletePost('auth/reauth/account-deletion',$originalSession,['password'=>'wrong synthetic password'])['status']===401,'deletion reauth rejects the wrong password');
    [$deleteSession,$proof]=$prep($originalSession);
    [$foreignFresh,$foreignProof]=$prep($foreignSession);
    $otherSession=$authSessions->issue($owner);
    check($deletePost('account/deletion',$deleteSession,['proof'=>$proof],['Origin'=>'https://foreign.invalid'])['status']===403
        &&$deletePost('account/deletion',$deleteSession,['proof'=>$proof],['X-CSRF-Token'=>''])['status']===403,'deletion requires Origin and CSRF');
    check($deletePost('account/deletion',$deleteSession,['proof'=>$foreignProof])['status']===422
        &&$deletePost('account/deletion',$deleteSession,['proof'=>Tokens::generate()])['status']===422
        &&$deletePost('account/deletion',$otherSession,['proof'=>$proof])['status']===403,'deletion rejects another owner proof, invalid proof and a different session');
    $db->execute('UPDATE auth_tokens SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE token_hash=?',[Tokens::digest($proof)]);
    check($deletePost('account/deletion',$deleteSession,['proof'=>$proof])['status']===422,'deletion rejects expired proof even with a fresh session');
    [$deleteSession,$proof]=$prep($deleteSession);

    $pid='deletion_fixture_plant';
    $repo->create($owner,$pid,'Deletion plant',null,'2024-01-01');
    $repo->create($owner,'deletion_fixture_draft','Deletion draft');
    $repo->create($foreign,'deletion_foreign_plant','Foreign plant');
    $db->execute("UPDATE plants SET publication_state='draft',draft_expires_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE id='deletion_fixture_draft'");
    $original=$makeDeletionFile($owner,$pid);$thumb=$makeDeletionFile($owner,$pid);
    $previous=$makeDeletionFile($owner,$pid);$orphan=$makeDeletionFile($owner,'deletion_legacy_plant');
    $foreignKey=$makeDeletionFile($foreign,'deletion_foreign_plant');
    $db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=? WHERE id=?',[$original,$thumb,$pid]);
    $db->execute('UPDATE plants SET photo_key=? WHERE id=?',[$foreignKey,'deletion_foreign_plant']);
    $db->execute('INSERT INTO file_cleanup_intents(owner_id,plant_id,reference_snapshot) VALUES (?,?,?)',
        [$owner,'deletion_legacy_plant',json_encode(['photoKey'=>$orphan],JSON_THROW_ON_ERROR)]);
    PhotoCleanupPolicy::enqueue($db,$owner,$pid,$previous,'superseded');
    $db->execute("INSERT INTO notes(user_id,plant_id,id,body,ordinal,source_data) VALUES (?,?,'delete_note','Fixture',0,'{}')",[$owner,$pid]);
    $db->execute("INSERT INTO care_retired_events VALUES (?,?,'delete_retired')",[$owner,$pid]);
    $reset=$db->issueToken($owner,'reset_password',86400,$owner.'@example.invalid');
    $queue->enqueue($owner.'@example.invalid','reset_password',$reset,$owner);
    $operator->invite($owner.'@example.invalid');
    $mail=new SyntheticMail();$queue->work($mail,100);
    $oldInvitation=$mail->token('invitation',$owner.'@example.invalid');
    $observed=(new PhotoReads($db,$authSessions,$security->key,$config->origin))->signed($otherSession['token'],$pid,'original',0)['data']['url'];
    parse_str(parse_url($observed,PHP_URL_QUERY),$signed);
    $ticketService=new \Ficus\Next\PhotoTickets($db,$authSessions,$mutations,$security->key,$config->origin);
    $ticket=$ticketService->issue($otherSession['token'],'deletion_ticket_issue_1',$pid,['size'=>strlen($source)],1)['data'];
    parse_str(parse_url($ticket['url'],PHP_URL_QUERY),$upload);
    $ticketService->upload($otherSession['token'],$upload['token'],$source,$deletionFiles);
    $ticketService->prepare($otherSession['token'],$pid,$ticket['uploadId'],$deletionFiles);
    $stable=\Ficus\Next\PhotoTickets::preparedKeys($owner,$pid,$ticket['uploadId']);
    file_put_contents($deletionFiles->path($stable['photoKey']).'.'.str_repeat('a',24).'.part',$source);
    $backupId=LocalFiles::uuid();
    $db->execute("INSERT INTO photo_backups(id,state) VALUES (?,'capturing')",[$backupId]);
    $db->execute("INSERT INTO photo_backup_items(backup_id,user_id,plant_id,generation,variant,storage_key,byte_size,sha256) VALUES (?,?,?,0,'original',?,?,?)",
        [$backupId,$owner,$pid,$original,strlen($source),hash('sha256',$source)]);
    $db->execute("UPDATE photo_backups SET state='ready' WHERE id=?",[$backupId]);

    // The export has committed its pin page and is about to open the original.
    // A separate HTTP request wins deletion while the export has that pin.
    $export=new AccountExport($db,$authSessions,static function()use($deletePost,$deleteSession,$proof,$deletionFiles,$db,$owner){
        check((int)$db->execute('SELECT COUNT(*) FROM account_export_pins WHERE user_id=?',[$owner])->fetchColumn()===1,'export holds an original pin at deletion acceptance');
        $result=$deletePost('account/deletion',$deleteSession,['proof'=>$proof]);
        check($result['status']===202&&str_contains($result['headers']['Set-Cookie'],'Expires=Thu, 01 Jan 1970'),'deletion returns accepted and clears the browser cookie');
        return $deletionFiles;
    });
    rejects(fn()=>$export->prepare($otherSession['token'],$owner,true),'in-flight export reauthorizes after deletion, aborts and releases resources',401);
    check(!(int)$db->execute('SELECT COUNT(*) FROM account_export_pins WHERE user_id=?',[$owner])->fetchColumn(),'export pins cleared after aborted delivery');
    check($deletePost('account/deletion',$deleteSession,['proof'=>$proof])['status']===401
        &&(int)$db->execute('SELECT COUNT(*) FROM account_deletions WHERE user_id=?',[$owner])->fetchColumn()===1,'resending the consumed proof cannot duplicate the deletion');
    rejects(fn()=>$authSessions->resolve($otherSession['token']),'all owner sessions are revoked',401);
    rejects(fn()=>$auth->resetPassword($reset,$deletionPassword,'127.0.8.8'),'old recovery link cannot restore account',422);
    rejects(fn()=>(new PhotoReads($db,$authSessions,$security->key,$config->origin))->open($otherSession['token'],$signed['token'],$deletionFiles),'deletion revokes signed read URLs',401);
    rejects(fn()=>$ticketService->upload($otherSession['token'],$upload['token'],$source,$deletionFiles),'deletion revokes signed upload URLs',401);
    rejects(fn()=>$ticketService->commit($otherSession['token'],'deletion_commit_test_1',$pid,$ticket['uploadId'],1,$deletionFiles),'prepared photo replacement cannot commit after deletion',401);
    check($deletePost('account/deletion',$foreignFresh,['proof'=>$proof])['status']===422&&$authSessions->resolve($foreignFresh['token'])['user_id']===$foreign,'the other owner stays active and cannot use the proof');

    $cliEnv=[
        'FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$config->database,
        'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,'FICUS_API_ORIGIN'=>$config->origin,
        'FICUS_AUTH_KEY_BASE64'=>base64_encode($security->key),'FICUS_PHOTO_STORAGE_ROOT'=>$deletionRoot,
        'FICUS_SQL_TESTS'=>'isolated','FICUS_ACCOUNT_DELETION'=>'isolated',
    ];
    $cliDeletion=static function(string $command,array $env)use($owner):array{
        $args=[PHP_BINARY];
        if(PHP_OS_FAMILY==='Windows')array_push($args,'-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql');
        array_push($args,dirname(__DIR__).'/bin/account-deletion.php',$command,'--owner='.$owner,'--batch=2');
        $saved=[];
        foreach($env as $key=>$value){$saved[$key]=getenv($key);putenv($key.'='.$value);}
        try {
            $child=proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($child))throw new RuntimeException('Deletion CLI fixture unavailable');
            fclose($pipes[0]);$result=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);
            $code=proc_close($child);
        } finally {
            foreach($saved as $key=>$value)putenv($value===false?$key:$key.'='.$value);
        }
        if($errors!=='')throw new RuntimeException('Deletion CLI printed diagnostics to stderr');
        return [$code,json_decode($result,true,16,JSON_THROW_ON_ERROR)];
    };
    [$code,$diagnostics]=$cliDeletion('status',$cliEnv);
    check($code===0&&($diagnostics[0]['phase']??null)==='detach'&&!str_contains(json_encode($diagnostics),$owner),
        'CLI status omits account identifiers'.($code===0?'':" (exit $code)"));
    check($cliDeletion('run',array_replace($cliEnv,['FICUS_ACCOUNT_DELETION'=>'off']))===[2,['error'=>'account_deletion_disabled']],'worker refuses disabled environment');
    [$code,$progress]=$cliDeletion('run',$cliEnv);
    check($code===0&&in_array($progress['phase'],['detach','intents'],true),'bounded CLI advances the durable deletion operation');
    $worker=$deletionWorker();
    for($i=0;$i<30;$i++){
        $step=$worker->run($owner,2);
        if($step['phase']==='cleanup')break;
        if(!empty($step['error']))throw new RuntimeException('Deletion discovery '.$step['error']);
    }
    check($step['phase']==='cleanup'&&$worker->run($owner)['error']==='waiting_for_file_jobs'&&is_file($deletionFiles->path($thumb)),'worker registers owner photos and respects grace');
    $ageDeletionJobs($owner);
    $db->execute("UPDATE photo_file_jobs SET state='leased',lease_until=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE storage_key=?",[$previous]);
    // A tracked path is replaced with an unsafe directory after discovery.
    $broken=$deletionFiles->path($thumb);unlink($broken);mkdir($broken);
    unset($worker);
    $worker=$deletionWorker();
    $step=$worker->run($owner);
    check($step['error']==='file_job_requires_review'&&is_dir($broken)&&is_file($deletionFiles->path($previous)),'file error stays diagnostic, active lease is honored after worker restarts');
    check($step['cleanup']['protected_backup']===1&&is_file($deletionFiles->path($original)),'backup pin prevents deletion of a registered original');
    check(!file_exists($deletionFiles->path($orphan))&&!file_exists($deletionFiles->path($stable['photoKey']).'.'.str_repeat('a',24).'.part'),'legacy exact reference and known partial output are collected');
    rmdir($broken);file_put_contents($broken,$source);
    check($worker->run($owner,100,30,true)['requeued']===1,'operator can requeue the repaired file safely');
    $db->execute("UPDATE photo_backups SET state='released' WHERE id=?",[$backupId]);
    $db->execute("UPDATE photo_file_jobs SET lease_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE storage_key=?",[$previous]);
    $ageDeletionJobs($owner);
    $unknown=$makeDeletionFile($owner,$pid);
    $worker->run($owner);
    $step=$worker->run($owner);
    check($step['error']==='unaccounted_files'&&is_file($deletionFiles->path($unknown)),'unregistered file blocks completion and is preserved');
    unlink($deletionFiles->path($unknown)); // Synthetic fixture remediation.
    for($i=0;$i<40&&$step['phase']!=='done';$i++)$step=$worker->run($owner,10);
    check($step['phase']==='done'&&$db->user($owner)===null&&$db->user($foreign)!==null&&is_file($deletionFiles->path($foreignKey)),'operation completes and preserves the other owner and file');
    foreach(['plants','notes','care_events','care_retired_events','domain_operations','photo_uploads','photo_file_jobs','account_export_pins','auth_tokens','mail_outbox','sessions','user_settings','user_quotas','admin_actions'] as $table){
        check(!(int)$db->execute("SELECT COUNT(*) FROM $table WHERE user_id=?",[$owner])->fetchColumn(),'deletion drains '.$table);
    }
    check(!(int)$db->execute('SELECT COUNT(*) FROM file_cleanup_intents WHERE owner_id=?',[$owner])->fetchColumn()
        &&$db->execute('SELECT user_id FROM account_deletions WHERE owner_digest=?',[AccountDeletion::digest($owner)])->fetchColumn()===null,'only a pseudonymous deletion marker and protected backup manifest survive');
    $auth->register($authSessions->anonymous()['token'],$oldInvitation,$owner.'@example.invalid',$deletionPassword,'127.0.8.9');
    check($db->byEmail($owner.'@example.invalid')===null,'old invitation cannot recreate the account after purge');

    foreach([100,500,1000] as $size){
        $scale='deletion_scale_'.$size;
        $login=$makeDeletionOwner($scale);
        [$fresh,$grant]=$prep($login);
        for($i=0;$i<$size;$i++)$repo->create($scale,$scale.'_'.$i,'Synthetic plant');
        if($size===100){
            $racePlant=$scale.'_0';
            $deletionJob=['action'=>'delete-account','sid'=>$fresh['token'],'proof'=>$grant];
            $careJob=['action'=>'care','sid'=>$authSessions->issue($scale)['token'],'route'=>'POST /care','requestKey'=>'delete_race_watering_1',
                'id'=>$racePlant,'input'=>['kind'=>'water','at'=>'2025-01-01'],'revision'=>1];
            $edit=['action'=>'patch','sid'=>$careJob['sid'],'route'=>'PATCH /plants','requestKey'=>'delete_race_edit_1',
                'id'=>$racePlant,'input'=>['name'=>'Racing edit'],'revision'=>1];
            $raceTicket=$ticketService->issue($careJob['sid'],'deletion_race_ticket',$scale.'_1',['size'=>strlen($source)],1)['data'];
            parse_str(parse_url($raceTicket['url'],PHP_URL_QUERY),$uploadClaims);
            $uploadJob=['action'=>'deletion-race-upload','sid'=>$careJob['sid'],'token'=>$uploadClaims['token'],'bytes'=>base64_encode($source),'storage'=>$deletionRoot];
            $replacePlant=$scale.'_2';
            $prior=$makeDeletionFile($scale,$replacePlant);$priorThumb=$makeDeletionFile($scale,$replacePlant);
            $db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=? WHERE user_id=? AND id=?',[$prior,$priorThumb,$scale,$replacePlant]);
            $replaceTicket=$ticketService->issue($careJob['sid'],'deletion_race_replace_issue',$replacePlant,['size'=>strlen($source)],1)['data'];
            parse_str(parse_url($replaceTicket['url'],PHP_URL_QUERY),$replaceClaims);
            $ticketService->upload($careJob['sid'],$replaceClaims['token'],$source,$deletionFiles);
            $ticketService->prepare($careJob['sid'],$replacePlant,$replaceTicket['uploadId'],$deletionFiles);
            $replaceJob=['action'=>'deletion-race-replace','sid'=>$careJob['sid'],'id'=>$replacePlant,'uploadId'=>$replaceTicket['uploadId'],'storage'=>$deletionRoot];
            $result=parallelDomain([$deletionJob,$deletionJob,$careJob,$edit,$uploadJob,$replaceJob],$scale);
            $statuses=array_column($result,'status');
            check($statuses[0]+$statuses[1]===603&&in_array($statuses[2],[200,401,409],true)
                &&in_array($statuses[3],[200,401,409],true)&&in_array($statuses[4],[200,401],true)
                &&in_array($statuses[5],[200,401],true),'parallel deletion retries serialize with watering, editing, upload and photo replacement');
        }else{
            check($deletePost('account/deletion',$fresh,['proof'=>$grant])['status']===202,'scale fixture deletion accepted');
        }
        $start=microtime(true);$pages=0;
        do {
            $step=$deletionWorker()->run($scale,50);
            if($size===100&&$step['phase']==='cleanup')$ageDeletionJobs($scale);
            if(($step['error']??null)==='waiting_for_file_jobs'&&$size===100)continue;
            if(!empty($step['error']))throw new RuntimeException('Scale deletion '.$step['error']);
        }while(++$pages<100&&$step['phase']!=='done');
        check($step['phase']==='done'&&!(int)$db->execute('SELECT COUNT(*) FROM plants WHERE user_id=?',[$scale])->fetchColumn(),
            "deletion collection size $size, $pages pages, ".round((microtime(true)-$start)*1000,1).' ms');
    }
} finally {
    putenv($oldSetting===false?'FICUS_ACCOUNT_DELETION':'FICUS_ACCOUNT_DELETION='.$oldSetting);
    $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($deletionRoot,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($entries as $entry){if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($deletionRoot);
}
