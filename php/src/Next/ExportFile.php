<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Unlinked, private scratch stream on Linux. No export path is addressable by HTTP. */
final class ExportFile
{
    public readonly mixed $stream;

    public function __construct(private int $maxBytes,private float $deadline)
    {
        $root=realpath(sys_get_temp_dir());
        if($root===false)throw new HttpError(503,'export_storage_unavailable');
        foreach([dirname(__DIR__,2).'/next-public',dirname(__DIR__,3).'/public',getenv('FICUS_PUBLIC_ROOT'),$_SERVER['DOCUMENT_ROOT']??null] as $path){
            if(!$path||($public=realpath($path))===false)continue;
            $prefix=rtrim(str_replace('\\','/',$public),'/').'/';
            $temp=rtrim(str_replace('\\','/',$root),'/').'/';
            if(PHP_OS_FAMILY==='Windows'){$prefix=strtolower($prefix);$temp=strtolower($temp);}
            if(str_starts_with($temp,$prefix))throw new HttpError(503,'export_storage_unavailable');
        }
        $stream=@tmpfile();
        if($stream===false)throw new HttpError(503,'export_storage_unavailable');
        if(PHP_OS_FAMILY!=='Windows'&&!@unlink(stream_get_meta_data($stream)['uri'])){
            fclose($stream);
            throw new HttpError(503,'export_storage_unavailable');
        }
        $this->stream=$stream;
    }

    public function checkpoint():void
    {
        if(connection_aborted()||microtime(true)>=$this->deadline)throw new HttpError(503,'export_timeout');
    }

    public function write(string $bytes):void
    {
        $this->checkpoint();
        $length=strlen($bytes);
        if($this->size()+$length>$this->maxBytes)throw new HttpError(413,'export_too_large');
        if($length>0&&@fwrite($this->stream,$bytes)!==$length)throw new HttpError(503,'export_storage_unavailable');
    }

    public function size():int
    {
        $offset=ftell($this->stream);
        if($offset===false)throw new HttpError(503,'export_storage_unavailable');
        return $offset;
    }

    public function truncate(int $offset):void
    {
        if(!ftruncate($this->stream,$offset)||fseek($this->stream,$offset)!==0)throw new HttpError(503,'export_storage_unavailable');
    }

    public function close():void
    {
        if(is_resource($this->stream))fclose($this->stream);
    }
}
