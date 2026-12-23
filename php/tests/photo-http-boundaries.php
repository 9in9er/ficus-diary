<?php
declare(strict_types=1);
use Ficus\Next\{Passwords,SessionRepository};
$db->execute('DELETE FROM rate_buckets WHERE bucket_hash=?',[$security->bucket('domain-write:http_photo_owner')]);
check(photoHttp($photoPort,'PUT',$t['url'],$source,$psid,'',[],true)['status']===403,'binary PUT requires mutation CSRF');
check($call('PUT',$t['url'],$source,['Origin: https://foreign.invalid'],true)['status']===403,'binary PUT rejects foreign Origin');
check(photoHttp($photoPort,'GET',$readUrls['original'],null,'')['status']===403||photoHttp($photoPort,'GET',$readUrls['original'],null,'')['status']===401,'photo GET requires session');
check($call('PUT',$t['url'],$source,['Content-Type: image/png'],true)['status']===415,'PUT rejects non-WebP media type');
check($call('PUT',$t['url'],'invalid bytes',[],true)['status']===422,'PUT checks actual body size independently of content type');
check($call('PUT',$t['url'],str_repeat('x',\Ficus\LocalFiles::MAX_BYTES+1),[],true)['status']===413,'HTTP PUT rejects payload over five MiB before decode');
check($call('POST','/api/v1/photo-drafts','{',['Content-Type: application/json'],true)['status']===400,'photo adapter rejects malformed JSON');
check($call('POST','/api/v1/photo-drafts',['name'=>'No key'])['status']===422,'photo creation requires idempotency key');
check($call('GET','/api/v1/plants/'.$pid.'/photo?variant[]=original&photoGeneration=1')['status']===422,'photo query rejects non-scalar variant');
check($call('GET',$readUrls['original'].'x')['status']===422,'HTTP invalid generation rejected');
check($call('GET',$readUrls['original'],null,['Range: bytes=0-9'])['status']===416,'HTTP range request explicitly unsupported');
check($call('HEAD',$readUrls['original'])['status']===405,'HTTP HEAD request explicitly unsupported');
check($call('POST',$t['url'],[])['status']===405,'alternate file method cannot bypass upload checks');
check($call('GET','/api/v1/photo-files?obsolete=synthetic')['status']===410,'old file route retired');
check($call('PUT','/api/v1/photo-files?obsolete=synthetic',$source,[],true)['status']===410,'old upload route retired');
check($call('POST','/api/v1/photo-links',[])['status']===410,'old link route retired');
check($call('GET',$readUrls['original'].'&key=synthetic')['status']===422,'cannot select storage key');
check($call('GET','/api/v1/plants/'.$pid.'/photo?variant=original&photoGeneration=0')['status']===404,'HTTP read rejects stale generation');
$etag=$metrics['get_original']['headers']['etag'];
$revalidated=$call('GET',$readUrls['original'],null,['If-None-Match: '.$etag]);
check($revalidated['status']===304&&$revalidated['bytes']===''&&($revalidated['headers']['vary']??'')==='Cookie','HTTP 304 is empty and cookie-varying');
check($call('GET',$readUrls['original'],null,['Sec-Fetch-Site: cross-site'])['status']===403,'foreign fetch context rejected');
$foreign=$authSessions->issue('domain_other');
check(photoHttp($photoPort,'GET','/api/v1/plants/'.$pid.'/photo?variant=original&photoGeneration=1',null,$foreign['token'])['status']===404,'HTTP signed read conceals foreign plant');
// Current local -> local -> external -> none -> external -> local, and stale old GETs.
$replace=$startUpload($pid,2);$replaceCommit=$call('POST','/api/v1/plants/'.$pid.'/photo-uploads/'.$replace['uploadId'].'/commit',[],['Idempotency-Key: '.$photoKey(),'If-Match: 2']);
check($replaceCommit['status']===200&&$replaceCommit['body']['data']['plant']['photoGeneration']===2&&$call('GET',$readUrls['original'])['status']===404,'HTTP local replacement revokes earlier signed GET');
$externalUrl='https://example.invalid/synthetic-photo.webp?private_marker=synthetic-only';$secrets[]=$externalUrl;
$external=$call('PUT','/api/v1/plants/'.$pid.'/photo',['photo'=>$externalUrl,'photoGeneration'=>2],['Idempotency-Key: '.$photoKey(),'If-Match: 3']);
check($external['status']===200&&$repo->get('http_photo_owner',$pid)['photo_key']===null,'HTTP local to external clears both local keys');
check($call('PUT','/api/v1/plants/'.$pid.'/photo',['photo'=>'http://example.invalid/unsafe','photoGeneration'=>3],['Idempotency-Key: '.$photoKey(),'If-Match: 4'])['status']===422,'HTTP external URL validation applies');
$detachKey=$photoKey();$detached=$call('DELETE','/api/v1/plants/'.$pid.'/photo',['photoGeneration'=>3],['Idempotency-Key: '.$detachKey,'If-Match: 4']);
check($detached['status']===200&&$repo->get('http_photo_owner',$pid)['external_photo_url']===null,'HTTP external to none detach works');
$call('PUT','/api/v1/plants/'.$pid.'/photo',['photo'=>$externalUrl,'photoGeneration'=>4],['Idempotency-Key: '.$photoKey(),'If-Match: 5']);
$call('DELETE','/api/v1/plants/'.$pid.'/photo',['photoGeneration'=>3],['Idempotency-Key: '.$detachKey,'If-Match: 4']);
check($repo->get('http_photo_owner',$pid)['external_photo_url']===$externalUrl,'HTTP old detach replay preserves later external photo');
$fromExternal=$startUpload($pid,6);$call('POST','/api/v1/plants/'.$pid.'/photo-uploads/'.$fromExternal['uploadId'].'/commit',[],['Idempotency-Key: '.$photoKey(),'If-Match: 6']);
check($repo->get('http_photo_owner',$pid)['external_photo_url']===null,'HTTP external to local uses existing pipeline');
$freshUrl='/api/v1/plants/'.$pid.'/photo?variant=original&photoGeneration=6';
$db->execute("CREATE TRIGGER http_photo_rollback BEFORE INSERT ON domain_operations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
try{$failed=$call('DELETE','/api/v1/plants/'.$pid.'/photo',['photoGeneration'=>6],['Idempotency-Key: '.$photoKey(),'If-Match: 7']);}finally{$db->execute('DROP TRIGGER http_photo_rollback');}
check($failed['status']===503&&!str_contains($failed['bytes'],'synthetic rollback')&&$repo->get('http_photo_owner',$pid)['photo_key']!==null,'HTTP SQL rollback preserves photo and hides SQL exception');
$p=$repo->get('http_photo_owner',$pid);$file=$httpPhotoFiles->path($p['photo_key']);rename($file,$file.'.hold');
try{check($call('GET',$freshUrl)['status']===404,'HTTP missing file is a controlled safe error');}finally{rename($file.'.hold',$file);}
rename($httpPhotoRoot,$httpPhotoRoot.'.hold');
try{check($call('GET',$freshUrl)['status']===503,'HTTP unavailable storage returns sanitized temporary failure');}finally{rename($httpPhotoRoot.'.hold',$httpPhotoRoot);}
$localDetach=$call('DELETE','/api/v1/plants/'.$pid.'/photo',['photoGeneration'=>6],['Idempotency-Key: '.$photoKey(),'If-Match: 7']);
check($localDetach['status']===200&&is_file($file)&&$call('GET',$freshUrl)['status']===404,'HTTP local detach keeps bytes but revokes GET');
$extCreate=$call('POST','/api/v1/plants/external-photo',['plant'=>['name'=>'External HTTP wish','isWishlisted'=>true],'photo'=>$externalUrl],['Idempotency-Key: '.$photoKey()]);
check($extCreate['status']===201&&$call('GET','/api/v1/plants/'.$extCreate['body']['data']['id'])['body']['data']['isWishlisted'],'HTTP external creation supports wishlist without draft');
$cancel=$call('POST','/api/v1/photo-drafts',['name'=>'Cancel HTTP draft'],['Idempotency-Key: '.$photoKey()]);$cid=$cancel['body']['data']['plant']['id'];
$ct=$call('POST','/api/v1/photo-drafts/'.$cid.'/photo-uploads',['size'=>strlen($source)],['Idempotency-Key: '.$photoKey(),'If-Match: 1'])['body']['data'];
$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$ct['uploadId']]);
check($call('PUT',$ct['url'],$source,[],true)['status']===410&&$call('GET','/api/v1/photo-drafts/'.$cid)['status']===200,'HTTP ticket expiry preserves draft form');
$renew=$call('POST','/api/v1/photo-drafts/'.$cid.'/photo-uploads',['size'=>strlen($source)],['Idempotency-Key: '.$photoKey(),'If-Match: 1']);
check($renew['status']===200&&$renew['body']['data']['uploadId']!==$ct['uploadId'],'HTTP draft renews expired ticket');
check($call('GET','/api/v1/plants/'.$cid.'/photo?variant=original&photoGeneration=0')['status']===404,'HTTP ordinary photo read excludes draft');
check($call('DELETE','/api/v1/photo-drafts/'.$cid,[],['Idempotency-Key: '.$photoKey()])['status']===200&&$call('PUT',$renew['body']['data']['url'],$source,[],true)['status']===410,'HTTP cancellation retires unfinished upload');
$db->execute('DELETE FROM rate_buckets WHERE bucket_hash=?',[$security->bucket('domain-write:http_photo_owner')]);
// Incomplete request must never leave a partial staging file.
$plain=$call('POST','/api/v1/plants',['name'=>'HTTP incomplete upload'],['Idempotency-Key: '.$photoKey()]);$incompleteId=$plain['body']['data']['id'];
$it=$call('POST','/api/v1/plants/'.$incompleteId.'/photo-uploads',['size'=>strlen($source)],['Idempotency-Key: '.$photoKey(),'If-Match: 1'])['body']['data'];
$rawSocket=stream_socket_client('tcp://127.0.0.1:'.$photoPort);stream_set_timeout($rawSocket,4);
$wire="PUT ".$it['url']." HTTP/1.1\r\nHost: localhost\r\nContent-Type: image/webp\r\nContent-Length: ".strlen($source)."\r\nOrigin: https://localhost\r\nCookie: ".SessionRepository::COOKIE.'='.$psid."\r\nX-CSRF-Token: ".$pcsrf."\r\nConnection: close\r\n\r\n".substr($source,0,20);
fwrite($rawSocket,$wire);stream_socket_shutdown($rawSocket,STREAM_SHUT_WR);stream_get_contents($rawSocket);fclose($rawSocket);
$uploadRow=$db->execute('SELECT state,upload_key FROM photo_uploads WHERE id=?',[$it['uploadId']])->fetch();
check($uploadRow['state']==='issued'&&!is_file($httpPhotoFiles->path($uploadRow['upload_key'])),'interrupted HTTP PUT publishes no partial staging');
$put=$call('PUT',$it['url'],$source,[],true);$again=$call('PUT',$it['url'],$source,[],true);check($put['status']===200&&$again['status']===200,'identical HTTP PUT is safely replayed');
$call('POST','/api/v1/plants/'.$incompleteId.'/photo-uploads/'.$it['uploadId'].'/prepare',[]);
$done=$call('POST','/api/v1/plants/'.$incompleteId.'/photo-uploads/'.$it['uploadId'].'/commit',[],['Idempotency-Key: '.$photoKey(),'If-Match: 1']);
check($done['status']===200,'HTTP interrupted upload resumes through commit');
$abortUrl='/api/v1/plants/'.$incompleteId.'/photo?variant=original&photoGeneration=1';
$abort=stream_socket_client('tcp://127.0.0.1:'.$photoPort);fwrite($abort,"GET ".$abortUrl." HTTP/1.1\r\nHost: localhost\r\nCookie: ".SessionRepository::COOKIE.'='.$psid."\r\nConnection: close\r\n\r\n");fread($abort,40);fclose($abort);
check($call('GET',$abortUrl)['status']===200,'HTTP stream survives client abort and closes cleanly for subsequent request');
$thumbUrl='/api/v1/plants/'.$wid.'/photo?variant=thumbnail&photoGeneration=1';
$before=(int)$db->execute("SHOW GLOBAL STATUS LIKE 'Com_select'")->fetch()['Value'];
$reply=$call('GET',$thumbUrl);$after=(int)$db->execute("SHOW GLOBAL STATUS LIKE 'Com_select'")->fetch()['Value'];
$metrics['direct_read']=$reply+['selects'=>$after-$before];
$before=$after;$reply=$call('GET',$thumbUrl,null,['If-None-Match: '.$reply['headers']['etag']]);$after=(int)$db->execute("SHOW GLOBAL STATUS LIKE 'Com_select'")->fetch()['Value'];
check($reply['status']===304&&$reply['responseBytes']===0,'conditional thumbnail saves response bytes');
$metrics['conditional_read']=$reply+['selects'=>$after-$before];
$db->execute("UPDATE user_quotas SET upload_hourly=1 WHERE user_id='http_photo_owner'");check($call('POST','/api/v1/plants/'.$wid.'/photo-uploads',['size'=>strlen($source)],['Idempotency-Key: '.$photoKey(),'If-Match: 2'])['status']===429,'HTTP upload quotas enforced');$db->execute("UPDATE user_quotas SET upload_hourly=60 WHERE user_id='http_photo_owner'");
// Two actual HTTP server processes race the same SQL parent (no service-call substitute).
$raceId=$extCreate['body']['data']['id'];$socket=stream_socket_server('tcp://127.0.0.1:0',$errCode,$errString);$racePort=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
$raceCommand=[PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),'-S','127.0.0.1:'.$racePort,__DIR__.'/photo-http-router.php'];
$raceProcess=proc_open($raceCommand,[0=>['pipe','r'],1=>['file',$photoLog,'a'],2=>['file',$photoLog,'a']],$racePipes,null,$photoEnv);fclose($racePipes[0]);
try{
    for($i=0;$i<50;$i++){$probe=@stream_socket_client('tcp://127.0.0.1:'.$racePort,$e,$s,.1);if($probe){fclose($probe);break;}usleep(100000);}
    $multi=curl_multi_init();$clients=[];$second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute(['http_photo_owner']);
    foreach([[$photoPort,'PUT',['photo'=>'https://example.invalid/race.webp','photoGeneration'=>1]],[$racePort,'DELETE',['photoGeneration'=>1]]] as [$portNumber,$verb,$payload]){
        $client=curl_init('http://127.0.0.1:'.$portNumber.'/api/v1/plants/'.$raceId.'/photo');curl_setopt_array($client,[CURLOPT_CUSTOMREQUEST=>$verb,CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_HTTPHEADER=>['Content-Type: application/json','Origin: https://localhost','Cookie: '.SessionRepository::COOKIE.'='.$psid,'X-CSRF-Token: '.$pcsrf,'Idempotency-Key: '.$photoKey(),'If-Match: 1'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15]);curl_multi_add_handle($multi,$client);$clients[]=$client;
    }
    curl_multi_exec($multi,$running);usleep(100000);$second->commit();
    do{curl_multi_exec($multi,$running);if($running)curl_multi_select($multi,.2);}while($running);
    $statuses=[];foreach($clients as $client){$statuses[]=(int)curl_getinfo($client,CURLINFO_RESPONSE_CODE);curl_multi_remove_handle($multi,$client);curl_close($client);}curl_multi_close($multi);sort($statuses);
    check($statuses===[200,409]&&$repo->get('http_photo_owner',$raceId)['photo_generation']===2,'concurrent real HTTP replacement/detach commits one generation');
}finally{if($second->inTransaction())$second->rollBack();proc_terminate($raceProcess);proc_close($raceProcess);}
require_once __DIR__.'/http-rate-limit.php';$limited=httpWriteRateFixture($db,$security,'http_photo_owner',fn()=>$call('POST','/api/v1/plants/'.$incompleteId.'/care',['kind'=>'invalid'],['Idempotency-Key: '.$photoKey(),'If-Match: 2']));
check($limited['status']===429&&isset($limited['headers']['retry-after']),'targeted HTTP rate-limit fixture is independent of minute rollover');
require __DIR__.'/admin-photo-http.php';
$logs=file_get_contents($photoLog);foreach($secrets as $secret)check(!str_contains($logs,$secret),'photo HTTP logs omit sensitive fixture value');
check(!str_contains($logs,$httpPhotoRoot)&&!str_contains($logs,'token=')&&!str_contains($logs,'synthetic rollback'),'photo application and access logs omit capabilities paths exceptions');
preg_match_all('/PHOTO_HTTP_PEAK (\d+)/',$logs,$peaks);$peak=$peaks[1]?max(array_map('intval',$peaks[1])):null;
foreach($metrics as $name=>$metric)echo 'PHOTO_HTTP_BENCH '.json_encode(['operation'=>$name,'ms'=>$metric['ms'],'responseBytes'=>$metric['responseBytes'],'selects'=>$metric['selects']??null,'inputBytes'=>$name==='put'?strlen($source):null,'serverPeakBytes'=>$peak])."\n";
