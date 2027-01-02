<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Outside the SQL/photo restore set. Only production requires a separate device. */
final readonly class DeletionJournal
{
    private string $log;
    private ?string $witness;
    private string $key;

    public function __construct()
    {
        $mode=getenv('FICUS_ACCOUNT_DELETION');
        if($mode==='beta-locked')throw new \RuntimeException('Unverified host restore');
        $directory=self::directory('FICUS_DELETION_JOURNAL_DIR');
        $this->log=$directory.DIRECTORY_SEPARATOR.'requests.ledger';
        // Local heads detect a torn write, never a coordinated host rollback.
        $local=in_array($mode,['beta','beta-recovery','beta-init'],true);
        $this->witness=match(true){
            self::operatorMode()=>null,
            $local=>$directory.DIRECTORY_SEPARATOR.'heads.ledger',
            default=>self::directory('FICUS_DELETION_WITNESS_DIR').DIRECTORY_SEPARATOR.'heads.ledger',
        };
        $key=base64_decode(getenv('FICUS_DELETION_KEY_BASE64')?:'',true);
        if((!$local&&$this->witness!==null&&dirname($this->log)===dirname($this->witness))
            ||$key===false||strlen($key)!==32||$key===AuthConfig::environment()->key){
            throw new \RuntimeException('Invalid journal configuration');
        }
        if(!$local&&$this->witness!==null&&getenv('FICUS_SQL_TESTS')!=='isolated'){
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
        foreach([dirname(__DIR__,3),getenv('FICUS_PUBLIC_ROOT'),$_SERVER['DOCUMENT_ROOT']??null,getenv('FICUS_PHOTO_STORAGE_ROOT')] as $root){
            if(!$root)continue;
            $root=realpath($root);
            if(!$root||str_starts_with($path.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR)
                ||str_starts_with($root.DIRECTORY_SEPARATOR,$path.DIRECTORY_SEPARATOR))throw new \RuntimeException();
        }
        return $path;
    }

    /** Explicit, one-time provisioning. Never create missing files on read/replay. */
    public function initialize(): void
    {
        if(in_array(getenv('FICUS_ACCOUNT_DELETION'),['beta','beta-recovery'],true))throw new \RuntimeException();
        $mask=umask(0077);
        try {
            $genesis=hash_hmac('sha256','ficus-deletions-v1',$this->key)."\n";
            foreach(array_filter([$this->log,$this->witness]) as $path){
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

    public static function operatorMode(): bool
    {
        return in_array(getenv('FICUS_ACCOUNT_DELETION'),['operator','operator-recovery'],true);
    }

    /** Verify the entire chain, including genesis. */
    private function verify(string $bytes,?string $heads): array
    {
        $head=hash_hmac('sha256','ficus-deletions-v1',$this->key);
        if(!str_starts_with($bytes,$head."\n")||(strlen($bytes)-65)%129!==0)throw new \RuntimeException();
        $expected=$head."\n";
        $seen=[];
        for($i=65;$i<strlen($bytes);$i+=129){
            $digest=substr($bytes,$i,64);
            $head=hash_hmac('sha256',$head.$digest,$this->key);
            if(!ctype_xdigit($digest)||isset($seen[$digest])||!hash_equals($head."\n",substr($bytes,$i+64,65))){
                throw new \RuntimeException();
            }
            $expected.=$head."\n";
            $seen[$digest]=true;
        }
        if($heads!==null&&!hash_equals($expected,$heads))throw new \RuntimeException();
        return [$seen,$head];
    }

    /** auth_policy serializes SQL writers. Never wait for SQL while holding flock. */
    public function entries(?string $append=null,bool $requireReceipt=false): array
    {
        $log=self::open($this->log,$append!==null);
        try {
            if(!flock($log,($append===null?LOCK_SH:LOCK_EX)|LOCK_NB))throw new \RuntimeException();
            $witness=$this->witness===null?null:self::open($this->witness,$append!==null);
            try {
                rewind($log);
                if($witness)rewind($witness);
                $bytes=stream_get_contents($log);
                [$seen,$head]=$this->verify($bytes,$witness?stream_get_contents($witness):null);
                if(!$witness){
                    DeletionApproval::verify(dirname($this->log),$bytes,$requireReceipt||getenv('FICUS_ACCOUNT_DELETION')==='operator-recovery');
                }
                if($append!==null&&!isset($seen[$append])){
                    if(strlen($append)!==64||!ctype_xdigit($append))throw new \InvalidArgumentException();
                    $head=hash_hmac('sha256',$head.$append,$this->key);
                    self::write($log,$append.$head."\n");
                    if($witness)self::write($witness,$head."\n");
                    $seen[$append]=true;
                }
                return $seen;
            } finally { if($witness)fclose($witness); }
        } finally { fclose($log); }
    }

    /** Only the private CLI exchanges snapshots. A stale prefix must never discard a newer local request. */
    public function exchange(string $action,callable $transport): void
    {
        if($this->witness!==null||PHP_SAPI!=='cli')throw new \RuntimeException();
        $restore=$action==='restore';
        if(!in_array($action,['confirm','restore'],true)||$restore!==(getenv('FICUS_ACCOUNT_DELETION')==='operator-recovery'))throw new \RuntimeException();
        $directory=dirname($this->log);
        if($restore&&!file_exists($this->log)){
            $mask=umask(0077);
            try {
                $new=fopen($this->log,'xb');
                if(!$new)throw new \RuntimeException();
                try { self::write($new,hash_hmac('sha256','ficus-deletions-v1',$this->key)."\n"); }
                finally { fclose($new); }
            } finally { umask($mask); }
        }
        $log=self::open($this->log,true);
        try {
            if(!flock($log,LOCK_EX|LOCK_NB))throw new \RuntimeException();
            rewind($log);
            $bytes=stream_get_contents($log);
            $this->verify($bytes,null);
            if(!$restore)DeletionApproval::verify($directory,$bytes,false);
            [$copy,$receipt]=DeletionApproval::exchange($bytes,$restore,$transport);
            $this->verify($copy,null);
            if(!str_starts_with($copy,$bytes)||(!$restore&&$copy!==$bytes))throw new \RuntimeException();
            if($copy!==$bytes)self::write($log,substr($copy,strlen($bytes)));
            $temp=tempnam($directory,'approval-');
            if(!$temp||dirname($temp)!==$directory)throw new \RuntimeException();
            try {
                $stream=fopen($temp,'wb');
                if(!$stream)throw new \RuntimeException();
                try { self::write($stream,$receipt); } finally { fclose($stream); }
                if(!rename($temp,$directory.DIRECTORY_SEPARATOR.'approval.ledger'))throw new \RuntimeException();
            } finally { if(is_file($temp))unlink($temp); }
        } finally { fclose($log); }
    }
}
