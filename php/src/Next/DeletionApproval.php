<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Public verification only. The signing key and archive stay with the operator. */
final class DeletionApproval
{
    private static function generation(): string
    {
        $value=getenv('FICUS_DELETION_OPERATOR_EPOCH');
        if(!$value||!preg_match('/^[a-f0-9]{32}$/D',$value))throw new \RuntimeException();
        return $value;
    }

    private static function verifySignature(string $digest,string $nonce,string $signature): void
    {
        $public=base64_decode(getenv('FICUS_DELETION_OPERATOR_PUBLIC_BASE64')?:'',true);
        $bytes=base64_decode($signature,true);
        $message='ficus-operator-v1:'.self::generation().':'.$nonce.':'.$digest;
        if(!preg_match('/^[a-f0-9]{64}$/D',$nonce)||!$public||strlen($public)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            ||!$bytes||strlen($bytes)!==SODIUM_CRYPTO_SIGN_BYTES||!sodium_crypto_sign_verify_detached($bytes,$message,$public)){
            throw new \RuntimeException('External journal approval required');
        }
    }

    /** Pending requests may block login immediately. Only an exact match permits a worker. */
    public static function verify(string $directory,string $ledger,bool $exact): void
    {
        $path=$directory.DIRECTORY_SEPARATOR.'approval.ledger';
        if(is_link($path)||!is_file($path))throw new \RuntimeException();
        $proof=json_decode(file_get_contents($path),true,4,JSON_THROW_ON_ERROR);
        $length=$proof['length']??null;
        if(!is_int($length)||$length<65||($length-65)%129!==0||$length>strlen($ledger))throw new \RuntimeException();
        self::verifySignature(hash('sha256',substr($ledger,0,$length)),$proof['nonce'],$proof['signature']);
        if($exact&&$length!==strlen($ledger))throw new \UnderflowException('Operator export required');
    }

    public static function pipe(array $packet): array
    {
        if(stream_isatty(STDIN)||stream_isatty(STDOUT))throw new \RuntimeException();
        $line=json_encode($packet,JSON_THROW_ON_ERROR)."\n";
        if(fwrite(STDOUT,$line)!==strlen($line)||!fflush(STDOUT))throw new \RuntimeException();
        return json_decode(fgets(STDIN,4194304)?:'',true,4,JSON_THROW_ON_ERROR);
    }

    /** One SSH exchange. Never print the ledger to a terminal or accept a receipt from argv. */
    public static function exchange(string $local,bool $restore,callable $transport): array
    {
        $nonce=bin2hex(random_bytes(32));
        $packet=['epoch'=>self::generation(),'nonce'=>$nonce,'restore'=>$restore,'ledger'=>$local];
        $reply=$transport($packet);
        $ledger=$restore?$reply['ledger']:$local;
        if(!is_string($ledger))throw new \RuntimeException();
        self::verifySignature(hash('sha256',$ledger),$nonce,$reply['signature']);
        return [$ledger,json_encode(['length'=>strlen($ledger),'nonce'=>$nonce,'signature'=>$reply['signature']],JSON_THROW_ON_ERROR)];
    }
}
