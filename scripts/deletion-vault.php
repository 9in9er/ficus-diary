<?php
declare(strict_types=1);

function durable(string $path,string $data): void
{
    $file=fopen($path,'xb');
    if(!$file)throw new RuntimeException();
    try {
        if(fwrite($file,$data)!==strlen($data)||!fflush($file)||!fsync($file))throw new RuntimeException();
    } finally { fclose($file); }
    if(file_get_contents($path)!==$data)throw new RuntimeException();
}

function operatorArchive(string $action,string $directory,array $packet=[]): array
{
    $vault=realpath($directory);
    if(!$vault||!is_dir($vault)||str_starts_with($vault.DIRECTORY_SEPARATOR,dirname(__DIR__).DIRECTORY_SEPARATOR)
        ||(PHP_OS_FAMILY!=='Windows'&&(fileperms($vault)&0077)!==0))throw new RuntimeException();
    $secret="$vault/operator.key";
    $anchor="$vault/latest.ledger";
    if($action==='init'){
        $keys=sodium_crypto_sign_keypair();
        durable($secret,sodium_crypto_sign_secretkey($keys));
        durable("$vault/operator.pub",base64_encode(sodium_crypto_sign_publickey($keys)));
        durable($anchor,'');
        return [];
    }
    if(!in_array($action,['enroll','save','restore'],true))throw new RuntimeException();
    $lock=fopen($secret,'rb');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException();
    $key=stream_get_contents($lock);
    $history=file_get_contents($anchor);
    if($history===false||strlen($history)%129!==0||($history==='')!==($action==='enroll'))throw new RuntimeException();
    // An older but valid latest file must not hide a newer archived snapshot.
    $files=glob($vault.DIRECTORY_SEPARATOR.'*.ledger');
    if($files===false||count($files)!==1+intdiv(strlen($history),129))throw new RuntimeException();
    $latest='';
    for($offset=0;$offset<strlen($history);$offset+=129){
        $digest=substr($history,$offset,64);
        if(!preg_match('/^[a-f0-9]{64}$/D',$digest)
            ||!hash_equals(hash_hmac('sha256',$digest,$key)."\n",substr($history,$offset+64,65)))throw new RuntimeException();
        $version=file_get_contents("$vault/$digest.ledger");
        if(!$version||hash('sha256',$version)!==$digest||!str_starts_with($version,$latest)||$version===$latest)throw new RuntimeException();
        $latest=$version;
    }
    $remote=$action==='save'?'confirm':'restore';
    $host=$packet['ledger'];
    if($packet['restore']!==($remote==='restore')||!preg_match('/^[a-f0-9]{32}$/D',$packet['epoch'])
        ||!preg_match('/^[a-f0-9]{64}$/D',$packet['nonce'])||!preg_match('/^[a-f0-9]{64}\n(?:[a-f0-9]{128}\n)*$/D',$host)){
        throw new RuntimeException();
    }
    if($action==='restore'){
        if(!str_starts_with($latest,$host))throw new RuntimeException();
    } else {
        if(($action==='enroll'&&strlen($host)!==65)||!str_starts_with($host,$latest))throw new RuntimeException();
        if($latest!==$host){
            $digest=hash('sha256',$host);
            $path="$vault/$digest.ledger";
            if(!file_exists($path))durable($path,$host);
            $latest=file_get_contents($path);
            if($latest!==$host)throw new RuntimeException();
            $entry=$digest.hash_hmac('sha256',$digest,$key)."\n";
            $stream=fopen($anchor,'ab');
            if(!$stream||fwrite($stream,$entry)!==129||!fflush($stream)||!fsync($stream))throw new RuntimeException();
            fclose($stream);
            if(file_get_contents($anchor)!==$history.$entry)throw new RuntimeException();
        }
    }
    $message='ficus-operator-v1:'.$packet['epoch'].':'.$packet['nonce'].':'.hash('sha256',$latest);
    $response=['signature'=>base64_encode(sodium_crypto_sign_detached($message,$key))];
    if($remote==='restore')$response['ledger']=$latest;
    return $response;
}
