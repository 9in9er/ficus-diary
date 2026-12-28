<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** Match source references before deriving a destination key. No URL fetches. */
final class FirebaseMigrationPhotos
{
    private array $inventory=[];
    private array $plan=[];
    private ?LocalFiles $source=null;

    public function __construct(FirebaseSnapshot $snapshot)
    {
        $snapshot->read('photos',function(array $row,int $record){
            FirebaseSnapshot::keys($row,['uid','plantId','variant','key','size','sha256']);
            $uid=FirebaseSnapshot::sourceId($row['uid']);$plant=FirebaseSnapshot::sourceId($row['plantId']);
            if(!in_array($row['variant'],['original','thumbnail'],true)||!is_string($row['key'])||!is_int($row['size'])
                ||$row['size']<12||$row['size']>LocalFiles::MAX_BYTES||!is_string($row['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$row['sha256']))
                throw new FirebaseMigrationError('invalid_photo_inventory');
            $identity=self::identity($uid,$plant,$row['variant']);
            if(isset($this->inventory[$identity]))throw new FirebaseMigrationError('duplicate_photo_inventory');
            $this->inventory[$identity]=$row+['record'=>$record];
        });
        if($this->inventory){
            $root=$snapshot->root.DIRECTORY_SEPARATOR.'source-photos';
            try{$this->source=new LocalFiles($root);}
            catch(\RuntimeException){throw new FirebaseMigrationError('source_photo_storage_required');}
            if($this->source->root!==$root)throw new FirebaseMigrationError('source_photo_storage_required');
        }
    }

    public function register(string $uid,string $plant,string $ownerId,string $plantId,?string $original,?string $thumbnail): array
    {
        if($original===null){
            if($thumbnail!==null)throw new FirebaseMigrationError('thumbnail_without_original');
            return [null,null];
        }
        $keys=[];
        foreach(['original'=>$original,'thumbnail'=>$thumbnail] as $variant=>$sourceKey){
            $identity=self::identity($uid,$plant,$variant);
            if($variant==='thumbnail'&&($sourceKey===null||$sourceKey===$original)){
                $item=$keys['original'];
                if($sourceKey!==null){
                    $alias=$this->consume($identity,$original);
                    if($alias['size']!==$item['byte_size']||$alias['sha256']!==$item['sha256'])throw new FirebaseMigrationError('photo_manifest_conflict');
                }
                $item['storage_key']=self::mappedKey($ownerId,$plantId,$item['source_key'],'thumbnail-alias');
            } else {
                $file=$this->consume($identity,$sourceKey);
                $sourcePlant=\Ficus\Rules::id($plant)?$plant:$plantId;
                $legacy=str_starts_with($sourceKey,'legacy/');
                if(!$legacy&&$sourcePlant!==$plant)throw new FirebaseMigrationError('photo_owner_conflict');
                $canonical=$legacy?'plants/'.substr($sourceKey,7):$sourceKey;
                if(!LocalFiles::owns($uid,$sourcePlant,$canonical))throw new FirebaseMigrationError('photo_owner_conflict');
                $target=LocalFiles::owns($ownerId,$plantId,$canonical)?$canonical:self::mappedKey($ownerId,$plantId,$canonical,$variant);
                $item=['source_key'=>$canonical,'storage_key'=>$target,'byte_size'=>$file['size'],'sha256'=>$file['sha256'],'owner'=>$ownerId,'plant'=>$plantId,'record'=>$file['record']];
            }
            if(isset($this->plan[$item['storage_key']]))throw new FirebaseMigrationError('duplicate_photo_destination');
            $this->plan[$item['storage_key']]=$keys[$variant]=$item;
        }
        return [$keys['original']['storage_key'],$keys['thumbnail']['storage_key']];
    }

    public function assertInventoryComplete(): void
    {
        if($this->inventory)throw new FirebaseMigrationError('unreferenced_photo_inventory','photos');
    }

    public function check(?LocalFiles $target,bool $requireTarget=false,bool $copy=false): array
    {
        $counts=['files'=>count($this->plan),'reuse'=>0,'copyRequired'=>0,'written'=>0];
        if(!$this->plan)return $counts;
        $destination=$target??$this->source;
        if($copy&&(!$target||$target->root===$this->source->root))throw new FirebaseMigrationError('distinct_photo_destination_required','photos');
        $checked=[];$deadline=microtime(true)+120;
        foreach($this->plan as $item){
            $sourceKey=$item['source_key'];$key=$item['storage_key'];
            try{
                if(!isset($checked[$sourceKey])){
                    PhotoBackupFiles::verify($this->source,array_replace($item,['storage_key'=>$sourceKey]),$deadline);
                    $image=@getimagesize($this->source->path($sourceKey));
                    if(!$image||$image[2]!==IMAGETYPE_WEBP||min($image[0],$image[1])<1)throw new FirebaseMigrationError('invalid_webp');
                    $checked[$sourceKey]=$item;
                }elseif($item['sha256']!==$checked[$sourceKey]['sha256']||$item['byte_size']!==$checked[$sourceKey]['byte_size']){
                    throw new FirebaseMigrationError('photo_manifest_conflict');
                }
            }catch(\Throwable){throw new FirebaseMigrationError('photo_source_integrity','photos',$item['record']);}
            try {
                if(!$destination->cleanupFile($key,false)['missing']){
                    PhotoBackupFiles::verify($destination,$item,$deadline);$counts['reuse']++;continue;
                }
                $counts['copyRequired']++;
                if($copy){
                    $destination->locked($item['owner'],$item['plant'],function()use($destination,$key,$item,$deadline){
                        $opened=$this->source->openRead($item['source_key']);
                        try {$bytes=stream_get_contents($opened['stream'],LocalFiles::MAX_BYTES+1);}
                        finally {fclose($opened['stream']);}
                        if($bytes===false||strlen($bytes)!==$item['byte_size']||!hash_equals($item['sha256'],hash('sha256',$bytes)))
                            throw new FirebaseMigrationError('photo_source_integrity');
                        $destination->accept($key,$bytes,$item['byte_size']);
                        PhotoBackupFiles::verify($destination,$item,$deadline);
                    },$deadline);
                    $counts['written']++;
                }
            }catch(\Throwable){throw new FirebaseMigrationError('photo_target_integrity','photos',$item['record']);}
        }
        if($requireTarget&&$counts['copyRequired']>$counts['written'])throw new FirebaseMigrationError('photo_copy_required','photos');
        return $counts;
    }

    private static function identity(string $owner,string $plant,string $variant): string
    {return Validation::json([$owner,$plant,$variant]);}

    private function consume(string $identity,string $key): array
    {
        $item=$this->inventory[$identity]??null;
        if(!$item||$item['key']!==$key)throw new FirebaseMigrationError('photo_manifest_missing_or_mismatch');
        unset($this->inventory[$identity]);
        return $item;
    }

    private static function mappedKey(string $owner,string $plant,string $source,string $variant): string
    {
        $id=substr(hash('sha256',Validation::json(['firebase-mysql-photo-v1',$owner,$plant,$source,$variant])),0,32);
        return LocalFiles::prefix($owner,$plant).'photos/'.implode('-', [substr($id,0,8),substr($id,8,4),substr($id,12,4),substr($id,16,4),substr($id,20)]).'.webp';
    }
}
