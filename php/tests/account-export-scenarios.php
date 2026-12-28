<?php
declare(strict_types=1);
use Ficus\LocalFiles;
use Ficus\Next\{AccountExport,AuthRepository,Connection,PhotoBackupProtection,PhotoCleanup,PhotoCleanupPolicy,UserRepository};

function exportBytes(array $reply):string
{
    try{return stream_get_contents($reply['stream']);}
    finally{fclose($reply['stream']);($reply['release'])();}
}

function readExportZip(string $bytes,callable $read):mixed
{
    $path=tempnam(sys_get_temp_dir(),'ficus-zip-check-');
    file_put_contents($path,$bytes);
    $zip=new ZipArchive();
    try{
        if($zip->open($path,ZipArchive::CHECKCONS)!==true)throw new RuntimeException('Invalid ZIP fixture');
        try{return $read($zip);}finally{$zip->close();}
    }finally{unlink($path);}
}

$exportOwner='account_export_owner';
$exportForeign='account_export_other';
$exportRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-cleanup-'.bin2hex(random_bytes(8));
mkdir($exportRoot,0700);
$exportFiles=new LocalFiles($exportRoot);
$exportUsers=new UserRepository($pdo);
foreach([$exportOwner,$exportForeign] as $idx=>$uid){
    $exportUsers->create($uid,"export-fixture-$idx@example.invalid",['private'=>'omit-user-source']);
    $db->defaults($uid,$config);
    $db->execute("UPDATE users SET status='active' WHERE id=?",[$uid]);
}
$exportSid=$authSessions->issue($exportOwner)['token'];
$exportService=new AccountExport($db,$authSessions,static fn()=>$exportFiles);
try {
    $empty=json_decode(exportBytes($exportService->prepare($exportSid,$exportOwner,false)),true,512,JSON_THROW_ON_ERROR);
    check($empty['formatVersion']===1&&$empty['plants']===[]&&$empty['notes']===[]&&$empty['careEvents']===[]&&$empty['photos']===[],'account export empty JSON is valid');
    $emptyZip=readExportZip(exportBytes($exportService->prepare($exportSid,$exportOwner,true)),fn(ZipArchive $zip)=>$zip->numFiles);
    check($emptyZip===1,'account export empty ZIP contains data document');
    $db->execute('UPDATE user_settings SET timezone=?,preferences=? WHERE user_id=?',['Europe/Moscow','{"plantsGridColumns":8}',$exportOwner]);
    $image=imagecreatetruecolor(192,192);
    for($y=0;$y<192;$y++)for($x=0;$x<192;$x++)imagesetpixel($image,$x,$y,(($x*18973+$y*93391)^($x*$y*103))&0xffffff);
    ob_start();imagewebp($image,null,80);$exportImage=ob_get_clean();imagedestroy($image);
    $makePhoto=static function(string $uid,string $plant)use($exportFiles,$exportImage):string{
        $key=LocalFiles::prefix($uid,$plant).'photos/'.LocalFiles::uuid().'.webp';
        file_put_contents($exportFiles->path($key,true),$exportImage);
        return $key;
    };
    foreach(['fixture_active','fixture_hidden','fixture_wish','fixture_sold','fixture_trash','fixture_wish_trash','fixture_missing','fixture_unsafe','fixture_traversal','fixture_draft'] as $pid){
        $repo->create($exportOwner,$pid,'Растение 🌿 '.$pid,$pid==='fixture_active'?'0.00':null,'2024-02-29',['internalPath'=>'omit-plant-source']);
    }
    $repo->create($exportForeign,'fixture_foreign','Foreign collection');
    $db->execute("UPDATE plants SET hidden=1 WHERE id='fixture_hidden'");
    $db->execute("UPDATE plants SET is_wishlisted=1 WHERE id IN ('fixture_wish','fixture_wish_trash')");
    $db->execute("UPDATE plants SET sold_at='2025-01-02',sale_price=0 WHERE id='fixture_sold'");
    $db->execute("UPDATE plants SET deleted_at='2025-02-03 04:05:06' WHERE id IN ('fixture_trash','fixture_wish_trash')");
    $db->execute("UPDATE plants SET publication_state='draft',draft_expires_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE id='fixture_draft'");
    $db->execute("UPDATE plants SET watering_settings=?,watering_check_override=?,external_photo_url=? WHERE id='fixture_hidden'",
        ['{"mode":"fixed","fixedIntervalDays":7}','{"until":"2025-01-07"}','https://photos.example.invalid/original.webp']);
    $longNote=str_repeat('Длинная заметка 🌿 ',900);
    $db->execute("INSERT INTO notes(user_id,plant_id,id,body,created_at,ordinal,source_data) VALUES (?,'fixture_wish_trash','заметка-1',?,UTC_TIMESTAMP(6),0,'{}')",[$exportOwner,$longNote]);
    foreach(['watering','fertilizing','soilCheck','checkPostponed'] as $type){
        $db->execute("INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,occurred_at,event_day,payload,source_data)
            VALUES (?,'fixture_sold',?,?,'2025-05-01T22:30:00Z','instant','2025-05-01 22:30:00','2025-05-02',?,'{}')",
            [$exportOwner,$type,$type,'{"condition":"ready","until":"2025-05-03","wateringAt":"2025-05-01"}']);
    }
    $db->execute("INSERT INTO care_retired_events VALUES (?,'fixture_sold','fixture-retired')",[$exportOwner]);
    $db->execute("UPDATE plants SET care_state=? WHERE id='fixture_hidden'",['{"wateringLog":["2024-06-01"],"fertilizingLog":["2024-06-03"]}']);
    $foreignKey=$makePhoto($exportForeign,'fixture_foreign');
    $oldKey=$makePhoto($exportOwner,'fixture_active');
    $trashKey=$makePhoto($exportOwner,'fixture_trash');
    $missing=LocalFiles::prefix($exportOwner,'fixture_missing').'photos/'.LocalFiles::uuid().'.webp';
    foreach(['fixture_active'=>$oldKey,'fixture_trash'=>$trashKey,'fixture_missing'=>$missing,'fixture_unsafe'=>$foreignKey,'fixture_traversal'=>'../../private/photo.webp'] as $pid=>$key)$db->execute('UPDATE plants SET photo_key=? WHERE id=?',[$key,$pid]);
    $raw=exportBytes($exportService->prepare($exportSid,$exportOwner,false));
    $dataset=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $records=array_column($dataset['plants'],null,'id');
    check(count($records)===9&&!isset($records['fixture_draft'])&&!isset($records['fixture_foreign'])&&$records['fixture_hidden']['hidden']
        &&$records['fixture_wish']['isWishlisted']&&$records['fixture_sold']['soldAt']==='2025-01-02'
        &&$records['fixture_wish_trash']['isWishlisted']&&$records['fixture_wish_trash']['deletedAt']!==null,'account export covers all published collection states');
    check($dataset['settings']['timezone']==='Europe/Moscow'&&$dataset['settings']['preferences']['plantsGridColumns']===8
        &&$records['fixture_active']['price']==='0.00'&&$records['fixture_hidden']['price']===null&&$records['fixture_sold']['salePrice']==='0.00'
        &&$records['fixture_hidden']['externalPhotoUrl']==='https://photos.example.invalid/original.webp'
        &&$records['fixture_hidden']['wateringSettings']['fixedIntervalDays']===7,'account export preserves settings, dates, external URL and exact money');
    check($dataset['notes'][0]['text']===$longNote&&$dataset['notes'][0]['id']==='заметка-1'&&$dataset['notes'][0]['plantId']==='fixture_wish_trash'
        &&count($dataset['careEvents'])===4&&$dataset['careEvents'][0]['day']==='2025-05-02'
        &&$dataset['historyCoverage']['retiredEventCount']===1&&$records['fixture_hidden']['legacyCareLogs']['wateringLog']===['2024-06-01'],'account export preserves complete notes, care links and retained-history information');
    foreach(['password_hash','omit-plant-source','omit-user-source',$oldKey,$foreignKey,$exportSid] as $private)check(!str_contains($raw,$private),'account export omits internal fixture field');

    $otherDb=new AuthRepository(Connection::open($config));
    $newKey=$makePhoto($exportOwner,'fixture_active');
    $cleanup=new PhotoCleanup($otherDb,$exportFiles,new PhotoCleanupPolicy(1,1,1),PhotoBackupProtection::isolated($exportFiles));
    $concurrent=new AccountExport($db,$authSessions,function()use($otherDb,$newKey,$oldKey,$exportOwner,$exportFiles,$cleanup,$exportSid,$config,$security){
        check((int)$otherDb->execute('SELECT COUNT(*) FROM account_export_pins')->fetchColumn()===3,'account export seals original pins before file copy');
        rejects(fn()=>(new AccountExport($otherDb,new \Ficus\Next\SessionRepository($otherDb->pdo,$config,$security),static fn()=>$exportFiles))
            ->prepare($exportSid,$exportOwner,false),'parallel account export is rejected during preparation',429);
        $otherDb->execute("UPDATE plants SET photo_key=?,name='After snapshot' WHERE id='fixture_active'",[$newKey]);
        $otherDb->execute("DELETE FROM plants WHERE id='fixture_trash'");
        PhotoCleanupPolicy::enqueue($otherDb,$exportOwner,'fixture_active',$oldKey,'superseded');
        $otherDb->execute('UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE storage_key=?',[$oldKey]);
        $result=$cleanup->run($exportOwner,true);
        check($result['protected_backup']===1&&is_file($exportFiles->path($oldKey)),'cleanup respects export pin during replacement');
        return $exportFiles;
    });
    $zipBytes=exportBytes($concurrent->prepare($exportSid,$exportOwner,true));
    readExportZip($zipBytes,function(ZipArchive $zip)use($exportImage){
        $zipData=json_decode($zip->getFromName('data.json'),true,512,JSON_THROW_ON_ERROR);
        $plants=array_column($zipData['plants'],null,'id');
        $photos=array_column($zipData['photos'],null,'plantId');
        check($zip->numFiles===3&&str_starts_with($plants['fixture_active']['name'],'Растение')&&isset($plants['fixture_trash']),
            'ZIP keeps pre-mutation snapshot of replaced and deleted plants');
        foreach(['fixture_active','fixture_trash'] as $plant){
            check($photos[$plant]['status']==='included'&&$zip->getFromName($photos[$plant]['file'])===$exportImage
                &&preg_match('~^photos/[a-f0-9]{64}\.webp$~D',$photos[$plant]['file'])===1,'ZIP original CRC, linkage and safe name');
        }
        check($photos['fixture_missing']['status']==='unavailable'&&$photos['fixture_unsafe']['status']==='unavailable'
            &&$photos['fixture_traversal']['status']==='unavailable','ZIP reports missing, foreign and traversal originals without substituting bytes');
    });
    check(!(bool)$db->execute('SELECT 1 FROM account_export_pins')->fetchColumn(),'export releases pins before response is served');
    $otherDb->execute('UPDATE photo_file_jobs SET next_attempt_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE storage_key=?',[$oldKey]);
    check($cleanup->run($exportOwner,true)['deleted']===1&&!is_file($exportFiles->path($oldKey)),'cleanup can delete old original after export releases pin');
    $failingExport=new AccountExport($db,$authSessions,static fn()=>throw new RuntimeException('synthetic unavailable storage'));
    rejects(fn()=>$failingExport->prepare($exportSid,$exportOwner,true),'export handles private storage failure');
    check(!(bool)$db->execute('SELECT 1 FROM account_export_pins')->fetchColumn(),'storage failure releases pins');
    $during=$authSessions->issue($exportOwner)['token'];
    $ready=$exportService->prepare($during,$exportOwner,false);
    try {
        $authSessions->revoke($during);
        rejects($ready['guard'],'download guard rejects a session revoked after preparation',401);
    } finally {fclose($ready['stream']);($ready['release'])();}

    $bench=0;
    foreach([100,500,1000] as $target){
        for(;$bench<$target;$bench++){
            $pid=sprintf('export_bench_%04d',$bench);
            $repo->create($exportForeign,$pid,'Synthetic scale plant');
            $db->execute('UPDATE plants SET photo_key=? WHERE id=?',[$makePhoto($exportForeign,$pid),$pid]);
            $db->execute("INSERT INTO notes(user_id,plant_id,id,body,ordinal,source_data) VALUES (?,?,'note',?,0,'{}')",[$exportForeign,$pid,str_repeat('x',4096)]);
        }
        $benchSid=$authSessions->issue($exportForeign)['token'];
        $start=microtime(true);$base=memory_get_usage();memory_reset_peak_usage();
        $reply=$exportService->prepare($benchSid,$exportForeign,true);
        $peak=memory_get_peak_usage()-$base;
        $bytes=$reply['length'];
        // The last central-directory record is data.json, followed by the 22-byte ZIP32 end record.
        fseek($reply['stream'],-(22+46+strlen('data.json')),SEEK_END);
        $entry=fread($reply['stream'],46+strlen('data.json'));
        if(substr($entry,46)!=='data.json')throw new RuntimeException('JSON missing from benchmark ZIP directory');
        $jsonBytes=unpack('Vsize',substr($entry,24,4))['size'];
        fclose($reply['stream']);($reply['release'])();
        check($peak<16*1024*1024&&$bytes>=$target*strlen($exportImage),'account export bounded ZIP PHP memory at '.$target);
        echo 'ACCOUNT_EXPORT_BENCH '.json_encode(['plants'=>$target,'sourcePhotoBytes'=>strlen($exportImage),'archiveBytes'=>$bytes,
            'peakScratchBytes'=>$bytes+$jsonBytes,'peakExtraPhpBytes'=>$peak,'prepareMs'=>round((microtime(true)-$start)*1000,2)],JSON_THROW_ON_ERROR)."\n";
    }
    $oldBudget=getenv('FICUS_EXPORT_MAX_BYTES');
    putenv('FICUS_EXPORT_MAX_BYTES=1048576');
    try {rejects(fn()=>$exportService->prepare($benchSid,$exportForeign,true),'export rejects oversized ZIP without a partially served archive',413);}
    finally {putenv($oldBudget===false?'FICUS_EXPORT_MAX_BYTES':'FICUS_EXPORT_MAX_BYTES='.$oldBudget);}
    check(!(bool)$db->execute('SELECT 1 FROM account_export_pins')->fetchColumn(),'archive limit releases all pins');
    require __DIR__.'/account-export-abort.php';
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($exportRoot,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($walk as $entry){if($entry->isDir()&&!$entry->isLink())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($exportRoot);
}
