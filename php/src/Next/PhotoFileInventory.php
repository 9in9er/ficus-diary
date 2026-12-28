<?php
declare(strict_types=1);
namespace Ficus\Next;
use Ficus\LocalFiles;

/** Bounded metadata-only walk. Internal entries never leave the aggregate CLI. */
final readonly class PhotoFileInventory
{
    public function __construct(private LocalFiles $files,private PhotoLifecycleCursor $cursors) {}
    public function scope(?string $owner):string {return hash('sha256',$this->files->root.'|files|'.($owner??'*'));}
    public function scan(?string $owner,int $limit,float $deadline,?string $cursor=null):array
    {
        if($owner!==null)Validation::id($owner);
        $scope=$this->scope($owner);$state=$this->cursors->decode($scope,$cursor);
        $start=$owner===null?'plants':'plants/'.hash('sha256',$owner);
        $frames=$state['frames']??[['path'=>$start,'offset'=>0]];
        $out=['entries'=>[],'unsafe'=>0,'visited'=>0,'cursor'=>null];
        while($frames&&$out['visited']<$limit&&microtime(true)<$deadline){
            $i=count($frames)-1;$frame=&$frames[$i];$relative=$frame['path'];
            // Validate every resumed component; never trust even an authenticated old path.
            if(!preg_match('~^plants(?:/[a-f0-9]{64}(?:/[A-Za-z0-9_-]{1,128}(?:/(?:photos|uploads))?)?)?$~D',$relative)
                ||!str_starts_with($relative,$start)||!is_int($frame['offset'])||$frame['offset']<0)throw new \InvalidArgumentException('Invalid inventory position');
            $directory=$this->files->root;$safe=true;$missing=false;
            foreach(explode('/',$relative) as $component){
                $directory.=DIRECTORY_SEPARATOR.$component;clearstatcache(true,$directory);
                if(is_link($directory)||(@lstat($directory)!==false&&(!is_dir($directory)||realpath($directory)!==$directory))){$safe=false;break;}
                if(!file_exists($directory)){$missing=true;break;}
            }
            if(!$safe){$out['unsafe']++;$out['visited']++;array_pop($frames);unset($frame);continue;}
            if($missing){array_pop($frames);unset($frame);continue;}
            $handle=@opendir($directory);if($handle===false){$out['unsafe']++;$out['visited']++;array_pop($frames);unset($frame);continue;}
            try{
                $offset=0;
                while($offset<$frame['offset']&&($name=readdir($handle))!==false){$offset++;if(microtime(true)>=$deadline)break;}
                if(microtime(true)>=$deadline)break;
                $descend=false;
                while($out['visited']<$limit&&microtime(true)<$deadline&&($name=readdir($handle))!==false){
                    $frame['offset']++;if($name==='.'||$name==='..')continue;$out['visited']++;
                    $entry=$directory.DIRECTORY_SEPARATOR.$name;$rel=$relative.'/'.$name;clearstatcache(true,$entry);$stat=@lstat($entry);
                    if(!$stat||is_link($entry)||realpath($entry)!==$entry){$out['unsafe']++;continue;}
                    $depth=count(explode('/',$rel));$type=$stat['mode']&0170000;
                    if($type===0040000){
                        $valid=match($depth){2=>preg_match('/^[a-f0-9]{64}$/D',$name)===1,3=>\Ficus\Rules::id($name),4=>in_array($name,['photos','uploads'],true),default=>false};
                        if(!$valid){$out['unsafe']++;continue;}
                        $frames[]=['path'=>$rel,'offset'=>0];$descend=true;break;
                    }
                    $base=preg_replace('/\.[a-f0-9]{24}\.part$/D','',$rel);
                    if($type!==0100000||$stat['nlink']!==1||$depth!==5||!LocalFiles::validKey($base)){$out['unsafe']++;continue;}
                    $out['entries'][]=$rel;
                }
                if(!$descend&&isset($name)&&$name===false)array_pop($frames);
            }finally{closedir($handle);unset($frame);}
        }
        if($frames)$out['cursor']=$this->cursors->encode($scope,['frames'=>$frames]);
        return $out;
    }
    /** Finalization needs a complete, empty plant namespace under its SQL/file fences. */
    public function emptyPlant(string $owner,string $plant,int $limit,float $deadline):bool
    {
        if(!is_dir($this->files->root)||realpath($this->files->root)!==$this->files->root)return false;
        $prefix=LocalFiles::prefix($owner,$plant);$visited=0;
        foreach(['photos','uploads'] as $directory){
            $probe=$prefix.$directory.'/'.str_repeat('0',36).'.webp';$path=dirname($this->files->path($probe));
            if(!file_exists($path))continue;
            if(is_link($path)||!is_dir($path)||realpath($path)!==$path)return false;
            $handle=@opendir($path);if(!$handle)return false;
            try{while(($name=readdir($handle))!==false){if($name==='.'||$name==='..')continue;if(++$visited>$limit||microtime(true)>=$deadline)return false;return false;}}
            finally{closedir($handle);}
        }
        // Unexpected files/directories at plant root also block release.
        $path=$this->files->root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,rtrim($prefix,'/'));
        if(!file_exists($path))return true;
        if(is_link($path)||realpath($path)!==$path)return false;
        $handle=@opendir($path);if(!$handle)return false;
        try{while(($name=readdir($handle))!==false){if($name==='.'||$name==='..')continue;if(++$visited>$limit||microtime(true)>=$deadline||!in_array($name,['photos','uploads'],true))return false;}}
        finally{closedir($handle);}
        return true;
    }
}
