<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Encrypted, authenticated continuation; never expose storage/owner identities. */
final readonly class PhotoLifecycleCursor
{
    private string $key;
    public function __construct(string $key)
    {
        if(strlen($key)!==32)throw new \InvalidArgumentException('Invalid lifecycle cursor key');
        $this->key=hash_hmac('sha256','photo-lifecycle-cursor-v1',$key,true);
    }
    public function encode(string $scope,array $value):string
    {
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return rtrim(strtr(base64_encode($nonce.sodium_crypto_secretbox(json_encode(['scope'=>$scope,'value'=>$value],JSON_THROW_ON_ERROR),$nonce,$this->key)),'+/','-_'),'=');
    }
    public function decode(string $scope,?string $cursor):array
    {
        if($cursor===null||$cursor==='')return [];
        if(strlen($cursor)>8192||!preg_match('/^[A-Za-z0-9_-]+$/D',$cursor))throw new \InvalidArgumentException('Invalid lifecycle cursor');
        $bytes=base64_decode(strtr($cursor,'-_','+/'),true);
        if($bytes===false||strlen($bytes)<SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES)throw new \InvalidArgumentException('Invalid lifecycle cursor');
        $plain=sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),$this->key);
        if($plain===false)throw new \InvalidArgumentException('Invalid lifecycle cursor');
        $value=json_decode($plain,true,16,JSON_THROW_ON_ERROR);
        if(($value['scope']??null)!==$scope||!is_array($value['value']??null))throw new \InvalidArgumentException('Invalid lifecycle scope');
        return $value['value'];
    }
}
