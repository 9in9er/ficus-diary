<?php
declare(strict_types=1);
namespace Ficus\Next;
use Ficus\LocalFiles;

/** Private immutable generations. Images stream in bounded chunks; metadata is bounded separately. */
final readonly class PhotoBackupFiles
{
    public string $root;
    public function __construct(string $root)
    {
        if(!is_dir($root)||is_link($root)||!is_writable($root))throw new \RuntimeException('backup_destination_unavailable');
        $this->root=realpath($root)?:throw new \RuntimeException('backup_destination_unavailable');
    }
    public static function id(string $id):void
    {if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$id))throw new \InvalidArgumentException('Invalid backup identity');}
    public function generation(string $id,bool $create=false):?LocalFiles
    {
        self::id($id);$path=$this->root.DIRECTORY_SEPARATOR.$id;clearstatcache();
        if(realpath($this->root)!==$this->root||is_link($path))throw new \RuntimeException('unsafe_backup_path');
        if(!file_exists($path)){if(!$create)return null;if(!mkdir($path,0700))throw new \RuntimeException('backup_destination_unavailable');}
        if(!is_dir($path)||realpath($path)!==$path)throw new \RuntimeException('unsafe_backup_path');
        return new LocalFiles($path);
    }
    public static function digest(LocalFiles $files,string $key,float $deadline):array
    {
        if($files->cleanupFile($key,false)['missing'])throw new \RuntimeException('backup_source_missing');
        $opened=$files->openRead($key);$hash=hash_init('sha256');$bytes=0;
        try{while(!feof($opened['stream'])){if(microtime(true)>=$deadline)throw new \RuntimeException('backup_deadline');$chunk=fread($opened['stream'],65536);if($chunk===false)throw new \RuntimeException('backup_read_failed');$bytes+=strlen($chunk);hash_update($hash,$chunk);}}
        finally{fclose($opened['stream']);}
        if($bytes!==$opened['length'])throw new \RuntimeException('backup_size_mismatch');
        return ['byte_size'=>$bytes,'sha256'=>hash_final($hash)];
    }
    public static function verify(LocalFiles $files,array $item,float $deadline):void
    {
        $digest=self::digest($files,$item['storage_key'],$deadline);
        if($digest['byte_size']!==(int)$item['byte_size']||!hash_equals($item['sha256'],$digest['sha256']))throw new \RuntimeException('backup_integrity_mismatch');
    }
    public function copy(string $id,LocalFiles $source,array $item,float $deadline):int
    {
        if($source->cleanupFile($item['storage_key'],false)['missing'])throw new \RuntimeException('backup_source_missing');
        $destination=$this->generation($id,true);$key=$item['storage_key'];$path=$destination->path($key,true);
        if(file_exists($path)){self::verify($destination,$item,$deadline);return 0;}
        $opened=$source->openRead($key);$temporary=$path.'.'.bin2hex(random_bytes(12)).'.part';$output=@fopen($temporary,'xb');
        if(!$output){fclose($opened['stream']);throw new \RuntimeException('backup_write_failed');}
        $hash=hash_init('sha256');$bytes=0;
        try{
            chmod($temporary,0600);
            while(!feof($opened['stream'])){
                if(microtime(true)>=$deadline)throw new \RuntimeException('backup_deadline');$chunk=fread($opened['stream'],65536);if($chunk===false)throw new \RuntimeException('backup_read_failed');
                $bytes+=strlen($chunk);if($bytes>LocalFiles::MAX_BYTES)throw new \RuntimeException('backup_size_mismatch');hash_update($hash,$chunk);
                for($offset=0;$offset<strlen($chunk);){$n=fwrite($output,substr($chunk,$offset));if(!$n)throw new \RuntimeException('backup_write_failed');$offset+=$n;}
            }
            if($bytes!==(int)$item['byte_size']||!hash_equals($item['sha256'],hash_final($hash)))throw new \RuntimeException('backup_integrity_mismatch');
            if(!fflush($output)||!fsync($output))throw new \RuntimeException('backup_write_failed');fclose($output);$output=null;
            $destination->path($key);clearstatcache(true,$path);
            if(file_exists($path)||!rename($temporary,$path))throw new \RuntimeException('backup_publish_failed');
            self::verify($destination,$item,$deadline);return $bytes;
        }finally{fclose($opened['stream']);if(is_resource($output))fclose($output);if(is_file($temporary)&&!is_link($temporary))unlink($temporary);}
    }
    public function manifest(string $id,string $json,bool $apply):void
    {
        $generation=$this->generation($id,$apply);if(!$generation)return;$path=$generation->root.DIRECTORY_SEPARATOR.'manifest.json';clearstatcache();
        if(is_link($path))throw new \RuntimeException('unsafe_backup_manifest');
        if(file_exists($path)){
            if(!is_file($path)||realpath($path)!==$path||lstat($path)['nlink']!==1||filesize($path)!==strlen($json)||!hash_equals(hash('sha256',$json),hash_file('sha256',$path)))throw new \RuntimeException('backup_manifest_mismatch');return;
        }
        if(!$apply)return;$temporary=$path.'.'.bin2hex(random_bytes(12)).'.part';$handle=@fopen($temporary,'xb');if(!$handle)throw new \RuntimeException('backup_write_failed');
        try{chmod($temporary,0600);for($offset=0;$offset<strlen($json);){$n=fwrite($handle,substr($json,$offset));if(!$n)throw new \RuntimeException('backup_write_failed');$offset+=$n;}if(!fflush($handle)||!fsync($handle))throw new \RuntimeException('backup_write_failed');fclose($handle);$handle=null;if(file_exists($path)||!rename($temporary,$path))throw new \RuntimeException('backup_publish_failed');}
        finally{if(is_resource($handle))fclose($handle);if(is_file($temporary)&&!is_link($temporary))unlink($temporary);}
    }
}
