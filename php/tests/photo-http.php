<?php
declare(strict_types=1);
use Ficus\Next\{Passwords,SessionRepository,UserRepository};

(new UserRepository($pdo))->create('http_photo_owner','http-photo@example.invalid');$db->defaults('http_photo_owner',$config);
$db->execute("UPDATE users SET status='active',email_verified_at=UTC_TIMESTAMP(6),password_hash=? WHERE id='http_photo_owner'",[(new Passwords())->hash('synthetic photo http passphrase')]);
$httpPhotoRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-http-'.bin2hex(random_bytes(8));mkdir($httpPhotoRoot,0700);$httpPhotoFiles=new \Ficus\LocalFiles($httpPhotoRoot);
$socket=stream_socket_server('tcp://127.0.0.1:0',$errCode,$errString);$photoPort=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
$photoLog=tempnam(sys_get_temp_dir(),'ficus-photo-http-');$httpCommand=[PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),'-S','127.0.0.1:'.$photoPort,__DIR__.'/photo-http-router.php'];
$photoEnv=array_replace(getenv(),['FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$database,'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,'FICUS_API_ORIGIN'=>$config->origin,'FICUS_AUTH_KEY_BASE64'=>base64_encode($security->key),'FICUS_PHOTO_STORAGE_ROOT'=>$httpPhotoRoot,'FICUS_SMTP_SEND_ENABLED'=>'0','FICUS_PERMANENT_DELETE_ENABLED'=>'0']);
$photoProcess=proc_open($httpCommand,[0=>['pipe','r'],1=>['file',$photoLog,'a'],2=>['file',$photoLog,'a']],$photoPipes,null,$photoEnv);if(!is_resource($photoProcess))throw new RuntimeException('Photo HTTP server unavailable');fclose($photoPipes[0]);
function photoHttp(int $port,string $method,string $path,mixed $data=null,string $sid='',string $csrf='',array $extra=[],bool $binary=false):array{
    $headers=['Content-Type: '.($binary?'image/webp':'application/json'),'Origin: https://localhost'];if($sid!=='')$headers[]='Cookie: '.SessionRepository::COOKIE.'='.$sid;if($csrf!=='')$headers[]='X-CSRF-Token: '.$csrf;
    $headerMap=[];foreach([...$headers,...$extra] as $header){$parts=explode(':',$header,2);$headerMap[strtolower($parts[0])]=$header;}
    $body=$binary?$data:($data===null?'':json_encode((object)$data,JSON_THROW_ON_ERROR));$received=[];
    $curl=curl_init('http://127.0.0.1:'.$port.$path);curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>array_values($headerMap),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_HEADERFUNCTION=>static function($c,$line)use(&$received){$p=explode(':',$line,2);if(count($p)===2)$received[strtolower(trim($p[0]))]=trim($p[1]);return strlen($line);}]);
    if($method!=='GET'&&$method!=='HEAD')curl_setopt($curl,CURLOPT_POSTFIELDS,$body);
    if($method==='HEAD')curl_setopt($curl,CURLOPT_NOBODY,true);
    $bytes=curl_exec($curl);if($bytes===false)throw new RuntimeException('Synthetic HTTP transport failed');$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$ms=round(curl_getinfo($curl,CURLINFO_TOTAL_TIME)*1000,3);curl_close($curl);
    return ['status'=>$status,'headers'=>$received,'bytes'=>$bytes,'body'=>$bytes!==''&&str_starts_with($received['content-type']??'','application/json')?json_decode($bytes,true,32,JSON_THROW_ON_ERROR):null,'ms'=>$ms,'responseBytes'=>strlen($bytes)];
}
$photoKey=fn()=>bin2hex(random_bytes(16));$metrics=[];$secrets=[];
try{
    $ready=false;for($i=0;$i<50;$i++){$probe=@stream_socket_client('tcp://127.0.0.1:'.$photoPort,$e,$s,.1);if($probe){fclose($probe);$ready=true;break;}usleep(100000);}check($ready,'photo HTTP server starts');
    $anonymous=photoHttp($photoPort,'GET','/api/v1/auth/session');preg_match('/'.preg_quote(SessionRepository::COOKIE,'/').'=([^;]+)/',$anonymous['headers']['set-cookie']??'',$cookieMatch);
    $login=photoHttp($photoPort,'POST','/api/v1/auth/login',['email'=>'http-photo@example.invalid','password'=>'synthetic photo http passphrase'],$cookieMatch[1],$anonymous['body']['data']['csrfToken']);
    preg_match('/'.preg_quote(SessionRepository::COOKIE,'/').'=([^;]+)/',$login['headers']['set-cookie']??'',$cookieMatch);$psid=$cookieMatch[1]??'';$pcsrf=$login['body']['data']['csrfToken']??'';
    check($login['status']===200&&\Ficus\Next\Tokens::valid($psid)&&\Ficus\Next\Tokens::valid($pcsrf),'photo HTTP authenticates synthetic owner with real login');$secrets=[$psid,$pcsrf,'synthetic photo http passphrase'];
    $call=function(string $method,string $path,mixed $body=null,array $headers=[],bool $binary=false)use($photoPort,$psid,$pcsrf){return photoHttp($photoPort,$method,$path,$body,$psid,$pcsrf,$headers,$binary);};
    $form=['name'=>'Private synthetic HTTP photo form','description'=>'Synthetic private form description','price'=>'0','wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>7]];$secrets[]=$form['description'];
    $createKey=$photoKey();$draft=$call('POST','/api/v1/photo-drafts',$form,['Idempotency-Key: '.$createKey]);$pid=$draft['body']['data']['plant']['id'];
    check($draft['status']===201&&$call('GET','/api/v1/plants/'.$pid)['status']===404,'HTTP draft remains unpublished in ordinary details');
    $startUpload=function(string $id,int $revision,bool $draft=false)use($call,$photoKey,$source,&$metrics,&$secrets):array{
        $reply=$call('POST',($draft?'/api/v1/photo-drafts/':'/api/v1/plants/').$id.'/photo-uploads',['size'=>strlen($source)],['Idempotency-Key: '.$photoKey(),'If-Match: '.$revision]);
        if($reply['status']!==200)throw new RuntimeException('HTTP ticket failed');$t=$reply['body']['data'];$secrets[]=substr($t['url'],strpos($t['url'],'token=')+6);$metrics['ticket']=$reply;
        $put=$call('PUT',$t['url'],$source,[],true);$metrics['put']=$put;check($put['status']===200,'HTTP binary WebP upload accepted');
        $prepare=$call('POST','/api/v1/plants/'.$id.'/photo-uploads/'.$t['uploadId'].'/prepare',[]);$metrics['prepare']=$prepare;check($prepare['status']===200,'HTTP original thumbnail prepare accepted');return $t;
    };
    $t=$startUpload($pid,1,true);$publishPath='/api/v1/plants/'.$pid.'/photo-uploads/'.$t['uploadId'].'/commit';$publishKey=$photoKey();
    $publish=$call('POST',$publishPath,[],['Idempotency-Key: '.$publishKey,'If-Match: 1']);$metrics['commit']=$publish;
    check($publish['status']===200&&$publish['body']['data']['plant']['photoGeneration']===1&&$publish['body']['data']['plant']['price']==='0.00','HTTP draft commit publishes final DTO atomically');
    check($call('POST',$publishPath,[],['Idempotency-Key: '.$publishKey,'If-Match: 1'])['body']['data']==$publish['body']['data'],'HTTP lost publish response replay returns same result');
    $p=$repo->get('http_photo_owner',$pid);$readUrls=[];
    foreach(['thumbnail'=>'photo_thumb_key','original'=>'photo_key'] as $variant=>$column){
        $signed=$call('GET','/api/v1/plants/'.$pid.'/photo?variant='.$variant.'&photoGeneration=1');$readUrl=$signed['body']['data']['url'];$readUrls[$variant]=$readUrl;$secrets[]=substr($readUrl,strpos($readUrl,'token=')+6);
        $image=photoHttp($photoPort,'GET',$readUrl,null,$psid);$metrics['get_'.$variant]=$image;
        check($image['status']===200&&$image['bytes']===file_get_contents($httpPhotoFiles->path($p[$column])),'HTTP '.$variant.' bytes equal prepared immutable file');
        check(($image['headers']['content-type']??'')==='image/webp'&&(int)$image['headers']['content-length']===strlen($image['bytes'])&&($image['headers']['cache-control']??'')==='private, no-store'&&($image['headers']['x-content-type-options']??'')==='nosniff','HTTP '.$variant.' streaming headers are private and bounded');
    }
    $wish=$call('POST','/api/v1/photo-drafts',['name'=>'HTTP photo wishlist','isWishlisted'=>true,'price'=>null],['Idempotency-Key: '.$photoKey()]);$wid=$wish['body']['data']['plant']['id'];$wt=$startUpload($wid,1,true);
    check($call('POST','/api/v1/plants/'.$wid.'/photo-uploads/'.$wt['uploadId'].'/commit',[],['Idempotency-Key: '.$photoKey(),'If-Match: 1'])['body']['data']['plant']['isWishlisted'],'HTTP wishlist local photo publication works');
    require __DIR__.'/account-export-http.php';
    require __DIR__.'/photo-http-boundaries.php';
}finally{proc_terminate($photoProcess);proc_close($photoProcess);}
