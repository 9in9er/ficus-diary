<?php
declare(strict_types=1);
$restoreDatabase='ficus_test_'.bin2hex(random_bytes(6));$admin->exec("CREATE DATABASE `$restoreDatabase` CHARACTER SET utf8mb4");
$restoreRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-restore-'.bin2hex(random_bytes(8));mkdir($restoreRoot,0700);$restoreFiles=new \Ficus\Next\PhotoBackupFiles($restoreRoot);
try{
    $restoreConfig=new \Ficus\Next\Config($config->host,$config->port,$restoreDatabase,$config->username,$config->password);$restorePdo=\Ficus\Next\Connection::open($restoreConfig);(new \Ficus\Next\Migrations($restorePdo,dirname(__DIR__).'/migrations'))->apply();
    $restoreDb=new \Ficus\Next\AuthRepository($restorePdo);$restoreRepo=new \Ficus\Next\PlantRepository($restorePdo);$restoreSessions=new \Ficus\Next\SessionRepository($restorePdo,$restoreConfig,$security);
    foreach(array_unique(array_column($manifest['items'],'user_id')) as $owner){(new \Ficus\Next\UserRepository($restorePdo))->create($owner,$owner.'@restore.example.invalid');$restoreDb->execute("UPDATE users SET status='active' WHERE id=?",[$owner]);}
    $pairs=[];foreach($manifest['items'] as $entry){$pairs[$entry['plant_id']][$entry['variant']]=$entry;}
    foreach($pairs as $plant=>$pair)$restoreRepo->create($pair['original']['user_id'],$plant,'Synthetic restored');
    $backupGeneration=$bfDestination->generation($a);$missingEntry=array_values(array_filter($manifest['items'],fn($i)=>$i['variant']==='thumbnail'))[0];$missingPath=$backupGeneration->path($missingEntry['storage_key']);$restoreHeld=$missingPath.'.synthetic-hold';rename($missingPath,$restoreHeld);
    try{rejects(function()use($manifest,$restoreFiles,$a,$backupGeneration){foreach($manifest['items'] as $entry)$restoreFiles->copy($a,$backupGeneration,$entry,microtime(true)+30);},'restore missing required thumbnail never publishes partial SQL pair');}
    finally{rename($restoreHeld,$missingPath);}
    check((int)$restoreDb->execute('SELECT COUNT(*) FROM plants WHERE photo_key IS NOT NULL OR photo_thumb_key IS NOT NULL')->fetchColumn()===0,'restore stages all required bytes before publishing references');
    foreach($manifest['items'] as $entry)$restoreFiles->copy($a,$backupGeneration,$entry,microtime(true)+30);
    $restored=$restoreFiles->generation($a);foreach($manifest['items'] as $entry){\Ficus\Next\PhotoBackupFiles::verify($restored,$entry,microtime(true)+30);check(true,'restore manifest key size and SHA-256 verified');}
    \Ficus\Next\Connection::transaction($restorePdo,function()use($pairs,$restoreDb,$sqlSnapshot){
        foreach($pairs as $plant=>$pair){$row=array_values(array_filter($sqlSnapshot,fn($p)=>$p['id']===$plant))[0];$restoreDb->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,photo_generation=?,is_wishlisted=?,hidden=?,sold_at=?,deleted_at=? WHERE user_id=? AND id=?',[$pair['original']['storage_key'],$pair['thumbnail']['storage_key'],$pair['original']['generation'],$row['is_wishlisted'],$row['hidden'],$row['sold_at'],$row['deleted_at'],$pair['original']['user_id'],$plant]);}
    });
    $restoredSession=$restoreSessions->issue($bu)['token'];$reads=new \Ficus\Next\PhotoReads($restoreDb,$restoreSessions,str_repeat('x',32),'https://localhost');
    foreach($pairs as $plant=>$pair){foreach(['original','thumbnail'] as $variant){$entry=$pair[$variant];$link=$reads->signed($restoredSession,$plant,$variant,(int)$entry['generation'])['data'];$opened=$reads->open($restoredSession,substr($link['url'],strpos($link['url'],'token=')+6),$restored);try{$hash=hash_init('sha256');hash_update_stream($hash,$opened['stream']);check(hash_equals($entry['sha256'],hash_final($hash)),'restore reads original or thumbnail through existing photo service');}finally{fclose($opened['stream']);}}}
    check($restoreRepo->photoParent($bu,'backup_active')['photo_key']===$old['photo_key']&&$repo->photoParent($bu,'backup_active')['photo_key']===$replacement['photo_key'],'restore snapshot retains old generation after replacement without touching source SQL');
    check($restored->root!==$br&&$restored->root!==$backupGeneration->root,'restore uses a distinct private root and disposable database');
}finally{if(isset($restorePdo)&&$restorePdo->inTransaction())$restorePdo->rollBack();$admin->exec("DROP DATABASE `$restoreDatabase`");}
