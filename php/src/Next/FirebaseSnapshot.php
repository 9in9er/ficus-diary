<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\Firestore;

/** Offline input only. Fixed paths and bounded, hashed JSON Lines. */
final readonly class FirebaseSnapshot
{
    public const FORMAT='ficus-firebase-mysql/v1';
    private const DATASETS=['accounts','profiles','plants','care-events','photos'];
    private const MAX_BYTES=33554432;
    private const MAX_ROWS=30000;
    public string $root;
    public array $manifest;
    public string $digest;

    public static function privateRoot(string $path): string
    {
        $root=realpath($path);
        $temp=realpath(sys_get_temp_dir());
        if(!$root||!$temp||is_link($path)||!is_dir($root)||dirname($root)!==$temp
            ||!preg_match('/^ficus-migration-[a-z0-9-]{8,80}$/D',basename($root))
            ||(PHP_OS_FAMILY!=='Windows'&&(fileperms($root)&0077)!==0))throw new FirebaseMigrationError('private_fixture_root_required');
        return $root;
    }

    public static function realRoot(string $path): string
    {
        $root=realpath($path);
        if(!$root)throw new FirebaseMigrationError('private_snapshot_root_required');
        if(PHP_OS_FAMILY!=='Windows'){
            if($root!==$path||!is_dir($root)||!function_exists('posix_geteuid')
                ||fileowner($root)!==posix_geteuid()||(fileperms($root)&0077)!==0)
                throw new FirebaseMigrationError('private_snapshot_root_required');
            for($parent=$root;;$parent=dirname($parent)){
                if(file_exists($parent.'/.git')||is_link($parent.'/.git'))throw new FirebaseMigrationError('private_snapshot_root_required');
                if(dirname($parent)===$parent)break;
            }
            return $root;
        }
        $checker=dirname(__DIR__,3).'/scripts/capture-firebase-snapshot.cjs';
        $process=@proc_open(['node',$checker,'--check-private-workspace',$root],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
        if(!is_resource($process))throw new FirebaseMigrationError('private_snapshot_root_required');
        foreach($pipes as $pipe)fclose($pipe);
        if(proc_close($process)!==0)throw new FirebaseMigrationError('private_snapshot_root_required');
        return $root;
    }

    public function __construct(string $root,public bool $real=false,?string $expectedDigest=null)
    {
        $this->root=$real?self::realRoot($root):self::privateRoot($root);
        $bytes=$this->smallFile('manifest.json');
        $this->digest=hash('sha256',$bytes);
        if($real&&($expectedDigest===null||!hash_equals($expectedDigest,$this->digest)))
            throw new FirebaseMigrationError('snapshot_manifest_digest_mismatch');
        $this->manifest=self::object($bytes);
        self::keys($this->manifest,['format','snapshotId','projectId','readTime','authCapturedAt','coverage','counts','files']);
        self::metadata(array_diff_key($this->manifest,['files'=>true]),$real);
        if(!is_array($this->manifest['files']))throw new FirebaseMigrationError('invalid_manifest');
        self::keys($this->manifest['files'],self::DATASETS);
        $size=0;
        foreach(self::DATASETS as $name){
            $item=$this->manifest['files'][$name];
            if(!is_array($item))throw new FirebaseMigrationError('invalid_manifest',$name);
            self::keys($item,['bytes','sha256','records']);
            if(!is_int($item['bytes'])||$item['bytes']<0||$item['bytes']>self::MAX_BYTES
                ||!is_string($item['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$item['sha256'])
                ||$item['records']!==$this->manifest['counts'][$name])throw new FirebaseMigrationError('invalid_manifest',$name);
            $size+=$item['bytes'];
        }
        if($size>self::MAX_BYTES)throw new FirebaseMigrationError('snapshot_budget_exceeded');
    }

    public static function seal(string $root,bool $real=false): void
    {
        $root=$real?self::realRoot($root):self::privateRoot($root);
        $meta=self::object(self::readSmall($root,'source.json'));
        self::metadata($meta,$real);
        $items=[];$total=0;
        foreach(self::DATASETS as $name){
            $item=self::inspect($root,$name,null);
            $total+=$item['bytes'];
            if($total>self::MAX_BYTES||$item['records']!==$meta['counts'][$name])throw new FirebaseMigrationError('snapshot_count_or_budget',$name);
            $items[$name]=$item;
        }
        $file=$root.DIRECTORY_SEPARATOR.'manifest.json';
        $stream=@fopen($file,'xb');
        if(!$stream)throw new FirebaseMigrationError('manifest_already_exists');
        try {
            chmod($file,0600);
            $json=Validation::json($meta+['files'=>$items])."\n";
            if(fwrite($stream,$json)!==strlen($json)||!fflush($stream)||!fsync($stream))throw new FirebaseMigrationError('manifest_write_failed');
        } finally {fclose($stream);}
    }

    public function read(string $name,callable $consume): void
    {
        $expected=$this->manifest['files'][$name];
        // Check before consuming. A second digest of the parsed bytes detects changes during the pass.
        if(self::inspect($this->root,$name,null)!=$expected||self::inspect($this->root,$name,$consume)!=$expected)
            throw new FirebaseMigrationError('snapshot_integrity_mismatch',$name);
    }

    private static function inspect(string $root,string $name,?callable $consume): array
    {
        $path=self::file($root,$name.'.ndjson',self::MAX_BYTES);
        $stream=@fopen($path,'rb');
        if(!$stream)throw new FirebaseMigrationError('snapshot_file_unavailable',$name);
        $hash=hash_init('sha256');$bytes=0;$records=0;
        try {
            while(($line=fgets($stream,2097154))!==false){
                $bytes+=strlen($line);
                if(++$records>self::MAX_ROWS||$bytes>self::MAX_BYTES||!str_ends_with($line,"\n"))throw new FirebaseMigrationError('snapshot_record_budget',$name,$records);
                hash_update($hash,$line);
                try {
                    $value=self::object($line);
                    if($consume)$consume($value,$records);
                } catch (HttpError $e) {throw new FirebaseMigrationError($e->errorCode,$name,$records);}
                catch (FirebaseMigrationError $e) {throw new FirebaseMigrationError($e->codeName,$name,$records);}
            }
            if(!feof($stream))throw new FirebaseMigrationError('snapshot_read_failed',$name);
        } finally {fclose($stream);}
        return ['bytes'=>$bytes,'sha256'=>hash_final($hash),'records'=>$records];
    }

    public function document(array $doc,string $collection): array
    {
        $prefix='projects/'.$this->manifest['projectId'].'/databases/(default)/documents/plants/';
        if(!is_string($doc['name']??null)||!str_starts_with($doc['name'],$prefix))throw new FirebaseMigrationError('document_path_conflict');
        $path=explode('/',substr($doc['name'],strlen($prefix)));
        if(($collection==='plants'&&count($path)!==1)||($collection==='care-events'&&(count($path)!==3||$path[1]!=='careEvents')))
            throw new FirebaseMigrationError('document_path_conflict');
        foreach($path as $piece)self::sourceId($piece);
        self::time($doc['createTime']??null);$updated=self::time($doc['updateTime']??null);
        if($updated>self::time($this->manifest['readTime']))throw new FirebaseMigrationError('document_after_snapshot');
        $fields=$doc['fields']??[];
        if(!is_array($fields)||($fields!==[]&&array_is_list($fields)))throw new FirebaseMigrationError('invalid_document_fields');
        return [$path,$fields];
    }

    /** Firestore int64 stays a string for money. Other supported values reuse the application decoder. */
    public static function value(array $value,bool $decimal=false): mixed
    {
        if(count($value)!==1)throw new FirebaseMigrationError('invalid_firestore_value');
        $type=array_key_first($value);$raw=$value[$type];
        if($type==='integerValue'){
            if(!is_string($raw)||!preg_match('/^-?(?:0|[1-9][0-9]{0,18})$/D',$raw)||((string)(int)$raw!==$raw&&$raw!=='-0'))
                throw new FirebaseMigrationError('invalid_firestore_integer');
            return $decimal?$raw:(int)$raw;
        }
        if($type==='mapValue'||$type==='arrayValue'){
            $member=$type==='mapValue'?'fields':'values';
            $children=is_array($raw)?($raw[$member]??[]):null;
            if(!is_array($children)||($type==='arrayValue'&&!array_is_list($children))||($type==='mapValue'&&$children!==[]&&array_is_list($children)))
                throw new FirebaseMigrationError('invalid_firestore_container');
            $out=[];
            foreach($children as $k=>$child){
                if(!is_array($child))throw new FirebaseMigrationError('invalid_firestore_value');
                $out[$k]=self::value($child);
            }
            return $out;
        }
        $valid=match($type){
            'stringValue','timestampValue'=>is_string($raw),
            'doubleValue'=>(is_float($raw)||is_int($raw))&&is_finite((float)$raw),
            'booleanValue'=>is_bool($raw),
            'nullValue'=>$raw===null||$raw==='NULL_VALUE',
            default=>false,
        };
        if(!$valid)throw new FirebaseMigrationError('unsupported_firestore_value');
        return Firestore::decode($value);
    }

    public static function keys(array $row,array $required,array $optional=[]): void
    {
        if(array_diff($required,array_keys($row))||array_diff(array_keys($row),$required,$optional))
            throw new FirebaseMigrationError('unexpected_record_fields');
    }

    public static function sourceId(mixed $id): string
    {
        if(!is_string($id)||$id===''||strlen($id)>1500||$id==='.'||$id==='..'||preg_match('~[/\x00-\x1f\x7f]~',$id))
            throw new FirebaseMigrationError('invalid_source_id');
        return $id;
    }

    public static function time(mixed $time): string
    {
        if(!is_string($time)||!preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?Z$/D',$time,$m))
            throw new FirebaseMigrationError('invalid_source_timestamp');
        $fraction=$m[2]??'';
        Validation::instant($m[1].'.'.str_pad(substr($fraction,0,6),6,'0').'Z');
        return $m[1].'.'.str_pad($fraction,9,'0').'Z';
    }

    private static function metadata(array $meta,bool $real): void
    {
        self::keys($meta,['format','snapshotId','projectId','readTime','authCapturedAt','coverage','counts']);
        $project=$meta['projectId'];
        $isDemo=is_string($project)&&preg_match('/^demo-ficus-[a-z0-9-]{1,19}$/D',$project);
        $validProject=$real?is_string($project)&&!$isDemo&&preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D',$project):$isDemo;
        if($meta['format']!==self::FORMAT||!is_string($meta['snapshotId'])||!preg_match('/^[a-f0-9]{32}$/D',$meta['snapshotId'])
            ||!$validProject||!is_array($meta['coverage'])||!is_array($meta['counts']))
            throw new FirebaseMigrationError($real?'real_snapshot_required':'synthetic_snapshot_required');
        self::time($meta['readTime']);self::time($meta['authCapturedAt']);
        self::keys($meta['coverage'],['history','profiles']);
        foreach($meta['coverage'] as $value)if(!in_array($value,['complete','partial','unavailable'],true))throw new FirebaseMigrationError('invalid_coverage');
        self::keys($meta['counts'],self::DATASETS);
        $total=0;
        foreach($meta['counts'] as $count){
            if(!is_int($count)||$count<0||$count>self::MAX_ROWS)throw new FirebaseMigrationError('invalid_counts');
            $total+=$count;
        }
        if($total>self::MAX_ROWS||($meta['coverage']['history']==='unavailable'&&$meta['counts']['care-events']!==0)
            ||($meta['coverage']['profiles']==='unavailable'&&$meta['counts']['profiles']!==0))throw new FirebaseMigrationError('invalid_counts');
    }

    private function smallFile(string $name): string {return self::readSmall($this->root,$name);}
    private static function readSmall(string $root,string $name): string
    {
        $value=file_get_contents(self::file($root,$name,32768),false,null,0,32769);
        if($value===false||strlen($value)>32768)throw new FirebaseMigrationError('snapshot_metadata_unavailable');
        return $value;
    }
    private static function file(string $root,string $name,int $limit): string
    {
        $path=$root.DIRECTORY_SEPARATOR.$name;
        clearstatcache(true,$path);$stat=@lstat($path);
        if(!$stat||realpath($path)!==$path||($stat['mode']&0170000)!==0100000||$stat['nlink']!==1
            ||$stat['size']>$limit||(PHP_OS_FAMILY!=='Windows'&&($stat['mode']&0077)!==0))
            throw new FirebaseMigrationError('private_snapshot_file_required');
        return $path;
    }
    private static function object(string $bytes): array
    {
        try {$object=json_decode($bytes,true,40,JSON_THROW_ON_ERROR);}
        catch (\JsonException) {throw new FirebaseMigrationError('invalid_snapshot_json');}
        if(!is_array($object)||array_is_list($object))throw new FirebaseMigrationError('invalid_snapshot_object');
        return $object;
    }
}
