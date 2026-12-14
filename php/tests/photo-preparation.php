<?php
declare(strict_types=1);
// All images, accounts, databases and storage roots in this suite are synthetic.
(new \Ficus\Next\UserRepository($pdo))->create('photo_commit','photo-commit@example.invalid');
$db->execute("UPDATE users SET status='active' WHERE id='photo_commit'");$db->defaults('photo_commit',$config);
$commitSession=$authSessions->issue('photo_commit');$commitSid=$commitSession['token'];
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-prepare-'.bin2hex(random_bytes(8));mkdir($root,0700);$files=new \Ficus\LocalFiles($root);
$img=imagecreatetruecolor(640,320);imagefilledrectangle($img,0,0,319,319,imagecolorallocate($img,255,40,20));
ob_start();imagewebp($img,null,90);$source=ob_get_clean();imagedestroy($img);
$exif='II'.pack('vV',42,8).pack('v',1).pack('vvVvvV',0x112,3,1,6,0,0);
$source.='EXIF'.pack('V',strlen($exif)).$exif;
foreach(['XMP ','ICCP'] as $tag)$source.=$tag.pack('V',20).'synthetic metadata!!';
$source=substr_replace($source,pack('V',strlen($source)-8),4,4);
$make=function(string $plant,int $revision=1)use($photoTickets,$commitSid,$source,$files):string{
    $t=$photoTickets->issue($commitSid,bin2hex(random_bytes(16)),$plant,['size'=>strlen($source)],$revision)['data'];
    $photoTickets->upload($commitSid,substr($t['url'],strpos($t['url'],'token=')+6),$source,$files);return $t['uploadId'];
};
$row=fn(string $id)=>$db->execute('SELECT * FROM photo_uploads WHERE id=?',[$id])->fetch();
$prepare=fn(string $plant,string $id)=>$photoTickets->prepare($commitSid,$plant,$id,$files);
$commit=fn(string $plant,string $id,int $revision,string $key)=>$photoTickets->commit($commitSid,$key,$plant,$id,$revision,$files);
$key=fn()=>bin2hex(random_bytes(16));
$stableKeys=function(string $plant,string $id):array{
    $keys=[];foreach(['photoKey','photoThumbKey'] as $variant){$h=substr(hash('sha256','sql-photo-prepared-v1:'.$id.':'.$variant),0,32);$keys[$variant]=\Ficus\LocalFiles::prefix('photo_commit',$plant).'photos/'.substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20).'.webp';}return $keys;
};
$repo->create('photo_commit','commit_probe','Synthetic atomic commit');
$id=$make('commit_probe');
rejects(fn()=>$commit('commit_probe',$id,1,$key()),'commit refuses unprepared ticket',409);
rejects(fn()=>$photoTickets->prepare($otherSession['token'],'commit_probe',$id,$files),'prepare foreign owner isolated',404);
rejects(fn()=>$photoTickets->commit($otherSession['token'],$key(),'commit_probe',$id,1,$files),'commit foreign owner isolated',404);
$secondSid=$authSessions->issue('photo_commit')['token'];
rejects(fn()=>$photoTickets->prepare($secondSid,'commit_probe',$id,$files),'prepare issuing session binding',404);
$prepare('commit_probe',$id);$t=$row($id);$manifest=json_decode($t['prepared_metadata'],true,16,JSON_THROW_ON_ERROR);
check($t['state']==='prepared'&&$repo->get('photo_commit','commit_probe')['photo_key']===null,'prepare durable metadata without publishing references');
check($manifest['photoKey']['width']===320&&$manifest['photoKey']['height']===640&&$manifest['photoThumbKey']['width']===150&&$manifest['photoThumbKey']['height']===300,'actual original and thumbnail preserve oriented aspect ratio');
foreach(['prepared_key','prepared_thumb_key'] as $variant){$bytes=file_get_contents($files->path($t[$variant]));check(getimagesizefromstring($bytes)[2]===IMAGETYPE_WEBP&&!str_contains($bytes,'EXIF')&&!str_contains($bytes,'XMP ')&&!str_contains($bytes,'ICCP'),'prepared WebP strips source metadata '.$variant);}
$before=glob(dirname($files->path($t['prepared_key'])).'/*.webp');$prepare('commit_probe',$id);
check($before===glob(dirname($files->path($t['prepared_key'])).'/*.webp')&&$row($id)['prepared_metadata']===$t['prepared_metadata'],'prepare replay reuses both versions and manifest');
$request=$key();$first=$commit('commit_probe',$id,1,$request)['data'];$p=$repo->get('photo_commit','commit_probe');
check($first['revision']===2&&$first['photoGeneration']===1&&$p['photo_key']===$t['prepared_key']&&$p['photo_thumb_key']===$t['prepared_thumb_key']&&$row($id)['state']==='committed','ticket PUT prepare commit publishes both refs atomically');
check(json_decode($row($id)['committed_receipt'],true)==$first,'ticket minimal durable receipt');
$replay=$commit('commit_probe',$id,1,$request)['data'];
check($replay==$first&&$repo->get('photo_commit','commit_probe')['revision']===2,'lost response commit replay has no side effects');
rejects(fn()=>$commit('commit_probe',$id,2,$request),'commit immutable idempotency request',409);
rejects(fn()=>$photoTickets->commit($secondSid,$request,'commit_probe',$id,1,$files),'commit replay remains issuing-session bound',404);
$old=$p;$replacement=$make('commit_probe',2);$prepare('commit_probe',$replacement);
check($repo->get('photo_commit','commit_probe')['photo_key']===$old['photo_key']&&is_file($files->path($old['photo_key'])),'old photo available until replacement commit');
// Late failure rolls back refs, ticket, receipt, cleanup registration and DomainMutations receipt.
$db->execute("CREATE TRIGGER photo_commit_rollback BEFORE INSERT ON domain_operations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
$rollbackKey=$key();try{rejects(fn()=>$commit('commit_probe',$replacement,2,$rollbackKey),'commit late SQL failure injected');}finally{$db->execute('DROP TRIGGER photo_commit_rollback');}
check($repo->get('photo_commit','commit_probe')['photo_key']===$old['photo_key']&&$row($replacement)['state']==='prepared'&&$row($replacement)['committed_receipt']===null,'SQL rollback preserves old refs and prepared ticket');
check((int)$db->execute("SELECT COUNT(*) FROM photo_file_jobs WHERE reason='superseded' AND user_id='photo_commit'")->fetchColumn()===0,'SQL rollback also rolls back cleanup jobs');
$commit('commit_probe',$replacement,2,$rollbackKey);$new=$repo->get('photo_commit','commit_probe');
check($new['revision']===3&&$new['photo_generation']===2&&$new['photo_key']!==$old['photo_key'],'replacement increments revision generation and uses new keys');
check(is_file($files->path($old['photo_key']))&&is_file($files->path($old['photo_thumb_key'])),'superseded immutable files physically retained');
$jobs=$db->execute("SELECT storage_key FROM photo_file_jobs WHERE reason='superseded' AND user_id='photo_commit' ORDER BY storage_key")->fetchAll(PDO::FETCH_COLUMN);$expected=[$old['photo_key'],$old['photo_thumb_key']];sort($expected);
check($jobs===$expected,'both old keys registered for future cleanup');
$commit('commit_probe',$id,1,$request);$commit('commit_probe',$id,1,$key());
check($repo->get('photo_commit','commit_probe')['photo_key']===$new['photo_key']&&$repo->get('photo_commit','commit_probe')['revision']===3,'old completed ticket replay with same or new request key never restores references');
$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$id]);
check($commit('commit_probe',$id,1,$request)['data']==$first,'completed receipt survives upload expiry');
// Missing and corrupt prepared versions fail closed without modifying existing refs.
$missing=$make('commit_probe',3);$prepare('commit_probe',$missing);$mt=$row($missing);$path=$files->path($mt['prepared_thumb_key']);$backup=$path.'.synthetic-hold';rename($path,$backup);
try{rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit missing prepared thumbnail rejected');}finally{rename($backup,$path);}
$path=$files->path($mt['prepared_key']);$original=file_get_contents($path);file_put_contents($path,'corrupt synthetic');
try{rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit corrupt prepared original rejected');}finally{file_put_contents($path,$original);}
$path=$files->path($mt['prepared_key']);$backup=$path.'.synthetic-hold';rename($path,$backup);
try{rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit missing prepared original rejected');}finally{rename($backup,$path);}
$path=$files->path($mt['prepared_thumb_key']);$original=file_get_contents($path);
$img=imagecreatetruecolor(150,300);ob_start();imagewebp($img,null,75);$modified=ob_get_clean();imagedestroy($img);file_put_contents($path,$modified);
try{rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit valid WebP with modified checksum rejected',409);}finally{file_put_contents($path,$original);}
rejects(fn()=>$commit('commit_probe',$missing,99,$key()),'commit caller expected revision must match ticket',409);
check($repo->get('photo_commit','commit_probe')['photo_key']===$new['photo_key']&&$row($missing)['state']==='prepared','file integrity errors preserve old photo and ticket');
$db->execute('UPDATE plants SET revision=revision+1 WHERE user_id=? AND id=?',['photo_commit','commit_probe']);
rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit stale parent revision rejected',409);
$db->execute('UPDATE plants SET revision=revision-1,photo_generation=photo_generation+1 WHERE user_id=? AND id=?',['photo_commit','commit_probe']);
rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit stale photo generation rejected',409);
$db->execute('UPDATE plants SET photo_generation=photo_generation-1 WHERE user_id=? AND id=?',['photo_commit','commit_probe']);
$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$missing]);
rejects(fn()=>$commit('commit_probe',$missing,3,$key()),'commit expired prepared ticket rejected',410);
// Filesystem fault injection before original and between the two immutable publishes.
$repo->create('photo_commit','fault_probe','Synthetic preparation faults');$fault=$make('fault_probe');$fk=$stableKeys('fault_probe',$fault);
$uploadPath=$files->path($row($fault)['upload_key']);$uploadBytes=file_get_contents($uploadPath);file_put_contents($uploadPath,'modified synthetic upload');
try{rejects(fn()=>$prepare('fault_probe',$fault),'prepare verifies durable input checksum',409);}finally{file_put_contents($uploadPath,$uploadBytes);}
$originalPath=$files->path($fk['photoKey'],true);mkdir($originalPath);
try{rejects(fn()=>$prepare('fault_probe',$fault),'original creation failure injected');}finally{rmdir($originalPath);}
check($row($fault)['state']==='uploaded'&&$repo->get('photo_commit','fault_probe')['photo_key']===null,'original failure leaves uploaded ticket and no references');
$thumbPath=$files->path($fk['photoThumbKey'],true);mkdir($thumbPath);
try{rejects(fn()=>$prepare('fault_probe',$fault),'thumbnail creation failure injected');}finally{rmdir($thumbPath);}
check(is_file($originalPath)&&!is_file($thumbPath)&&$row($fault)['state']==='uploaded','partial preparation retains original for retry without SQL publication');
$hash=hash_file('sha256',$originalPath);$prepare('fault_probe',$fault);
check(hash_file('sha256',$originalPath)===$hash&&$row($fault)['prepared_key']===$fk['photoKey'],'retry reuses partial immutable original');
// Rollback after both versions have been written uses the same keys on retry.
$db->execute("UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?",[$fault]);
$repo->create('photo_commit','rollback_prepare','Synthetic prepare SQL rollback');$rollback=$make('rollback_prepare');
$db->execute("CREATE TRIGGER photo_prepare_rollback BEFORE UPDATE ON photo_uploads FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
try{rejects(fn()=>$prepare('rollback_prepare',$rollback),'prepare SQL rollback after files injected');}finally{$db->execute('DROP TRIGGER photo_prepare_rollback');}
$rk=$stableKeys('rollback_prepare',$rollback);$rh=hash_file('sha256',$files->path($rk['photoKey']));$prepare('rollback_prepare',$rollback);
check(hash_file('sha256',$files->path($rk['photoKey']))===$rh&&$row($rollback)['prepared_key']===$rk['photoKey'],'prepare SQL rollback retry reuses both durable files');
$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$rollback]);

// Processing limits are checked before a potentially large GD decode.
rejects(fn()=>\Ficus\LocalFiles::normalize(str_repeat('x',\Ficus\LocalFiles::MAX_BYTES+1)),'normalization caps input at five MiB');
$img=imagecreatetruecolor(1601,1);ob_start();imagewebp($img,null,80);$oversize=ob_get_clean();imagedestroy($img);
rejects(fn()=>\Ficus\LocalFiles::normalize($oversize),'decoded dimension limit rejects oversized source');
$img=imagecreatetruecolor(1600,800);ob_start();imagewebp($img,null,80);$bounded=ob_get_clean();imagedestroy($img);
$memoryLimit=ini_get('memory_limit');$testMemory=(int)ceil(memory_get_usage(true)/1048576)+16;
if(ini_set('memory_limit',$testMemory.'M')===false)throw new RuntimeException('Cannot set synthetic memory limit');
try{rejects(fn()=>\Ficus\LocalFiles::normalize($bounded),'memory budget rejects decode before allocation');}finally{ini_set('memory_limit',$memoryLimit);}
$normalized=\Ficus\LocalFiles::normalize($bounded);$info=getimagesizefromstring($normalized);
check($info[0]===1600&&$info[1]===800,'original supports maximum 1600 pixel side without upscaling');

require __DIR__.'/photo-recovery.php';

$db->execute("UPDATE users SET status='blocked' WHERE id='photo_commit'");
rejects(fn()=>$commit('commit_probe',$id,1,$request),'blocked account cannot replay commit receipt',401);
$db->execute("UPDATE users SET status='active' WHERE id='photo_commit'");$authSessions->revoke($commitSid);
rejects(fn()=>$commit('commit_probe',$id,1,$request),'revoked session cannot replay completed receipt',401);
rejects(fn()=>$prepare('fault_probe',$fault),'revoked session cannot prepare',401);
check((int)$db->execute("SELECT COUNT(*) FROM photo_file_jobs WHERE reason='uncommitted' AND user_id='photo_commit'")->fetchColumn()>=2,'committed staging keys retained as cleanup metadata');
