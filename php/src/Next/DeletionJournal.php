<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Outside the SQL/photo restore set. The witness lives on independent storage. */
final readonly class DeletionJournal
{
    private string $log;
    private string $witness;
    private string $key;

    public function __construct()
    {
        $this->log=self::directory('FICUS_DELETION_JOURNAL_DIR').DIRECTORY_SEPARATOR.'requests.ledger';
        $this->witness=self::directory('FICUS_DELETION_WITNESS_DIR').DIRECTORY_SEPARATOR.'heads.ledger';
        $key=base64_decode(getenv('FICUS_DELETION_KEY_BASE64')?:'',true);
        if($this->log===$this->witness||dirname($this->log)===dirname($this->witness)
            ||$key===false||strlen($key)!==32||$key===AuthConfig::environment()->key){
            throw new \RuntimeException('Invalid journal configuration');
        }
        if(getenv('FICUS_SQL_TESTS')!=='isolated'){
            $primary=stat(dirname($this->log));
            $remote=stat(dirname($this->witness));
            if(!$primary||!$remote||$primary['dev']===$remote['dev'])throw new \RuntimeException('Independent witness required');
        }
        $this->key=$key;
    }

    private static function directory(string $name): string
    {
        $path=getenv($name);
        if(!$path||realpath($path)!==$path||!is_dir($path)||is_link($path)
            ||(PHP_OS_FAMILY!=='Windows'&&(fileperms($path)&0077)!==0))throw new \RuntimeException();
        foreach([dirname(__DIR__,3),getenv('FICUS_PUBLIC_ROOT'),getenv('FICUS_PHOTO_STORAGE_ROOT')] as $root){
            if(!$root)continue;
            $root=realpath($root);
            if(!$root||str_starts_with($path.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR))throw new \RuntimeException();
        }
        return $path;
    }

    /** Explicit, one-time provisioning. Never create missing files on read/replay. */
    public function initialize(): void
    {
        $mask=umask(0077);
        try {
            $genesis=hash_hmac('sha256','ficus-deletions-v1',$this->key)."\n";
            foreach([$this->log,$this->witness] as $path){
                $stream=fopen($path,'xb');
                if(!$stream)throw new \RuntimeException();
                try { self::write($stream,$genesis); } finally { fclose($stream); }
            }
        } finally { umask($mask); }
    }

    private static function write($stream,string $bytes): void
    {
        if(fwrite($stream,$bytes)!==strlen($bytes)||!fflush($stream)||!fsync($stream))throw new \RuntimeException();
    }

    private static function open(string $path,bool $write)
    {
        clearstatcache(true,$path);
        if(is_link($path)||!is_file($path)||(PHP_OS_FAMILY!=='Windows'&&(fileperms($path)&0077)!==0)){
            throw new \RuntimeException();
        }
        $stream=fopen($path,$write?'a+b':'rb');
        if(!$stream)throw new \RuntimeException();
        return $stream;
    }

    /** auth_policy serializes SQL writers. Never wait for SQL while holding flock. */
    public function entries(?string $append=null): array
    {
        $log=self::open($this->log,$append!==null);
        try {
            if(!flock($log,($append===null?LOCK_SH:LOCK_EX)|LOCK_NB))throw new \RuntimeException();
            $witness=self::open($this->witness,$append!==null);
            try {
                rewind($log);
                rewind($witness);
                $head=hash_hmac('sha256','ficus-deletions-v1',$this->key);
                if(fgets($log,67)!==$head."\n"||fgets($witness,67)!==$head."\n")throw new \RuntimeException();
                $seen=[];
                while(($line=fgets($log,131))!==false){
                    $digest=substr($line,0,64);
                    $head=hash_hmac('sha256',$head.$digest,$this->key);
                    if(!ctype_xdigit($digest)||strlen($digest)!==64||isset($seen[$digest])
                        ||!hash_equals($head."\n",substr($line,64))||fgets($witness,67)!==$head."\n"){
                        throw new \RuntimeException();
                    }
                    $seen[$digest]=true;
                }
                if(!feof($log)||fgets($witness,67)!==false||!feof($witness))throw new \RuntimeException();
                if($append!==null&&!isset($seen[$append])){
                    if(strlen($append)!==64||!ctype_xdigit($append))throw new \InvalidArgumentException();
                    $head=hash_hmac('sha256',$head.$append,$this->key);
                    if(fseek($log,0,SEEK_END)!==0||fseek($witness,0,SEEK_END)!==0)throw new \RuntimeException();
                    self::write($log,$append.$head."\n");
                    self::write($witness,$head."\n");
                    $seen[$append]=true;
                }
                return $seen;
            } finally { fclose($witness); }
        } finally { fclose($log); }
    }
}
