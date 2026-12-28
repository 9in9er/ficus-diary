<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** Resolve the current authorized immutable image before evaluating its cache validator. */
final class PhotoReads
{
    public function __construct(private AuthRepository $db,private SessionRepository $sessions) {}
    private function local(array $p,string $owner):bool
    {
        return $p['external_photo_url']===null&&LocalFiles::owns($owner,$p['id'],$p['photo_key'])
            &&LocalFiles::owns($owner,$p['id'],$p['photo_thumb_key'])&&$p['photo_key']!==$p['photo_thumb_key'];
    }
    private function key(array $p,string $variant):?string{return $p[$variant==='original'?'photo_key':'photo_thumb_key'];}

    /** Caller owns stream and must close it. Do not JSON-serialize this internal response. */
    public function open(string $sid,string $plant,string $variant,int $generation,LocalFiles $files,?\Closure $limitOriginal=null,string $ifNoneMatch=''):array
    {
        Validation::id($plant);
        if(!in_array($variant,['original','thumbnail'],true)||$generation<0)throw new HttpError(422,'invalid_photo_read');
        $owner=$this->sessions->resolve($sid)['user_id'];
        if($variant==='original'&&$limitOriginal)$limitOriginal();
        $opened=null;
        try{return Connection::transaction($this->db->pdo,function()use($sid,$owner,$plant,$variant,$generation,$files,$ifNoneMatch,&$opened){
            $user=$this->db->user($owner,true);$this->sessions->resolve($sid,false,true);
            if(!$user||$user['status']!=='active')throw new HttpError(401,'unauthorized');
            $p=(new PlantRepository($this->db->pdo))->get($owner,$plant,true);
            if(!$p||!$this->local($p,$owner)||(int)$p['photo_generation']!==$generation)throw new HttpError(404,'photo_unavailable');
            $key=$this->key($p,$variant);
            try{$opened=$files->locked($owner,$plant,fn()=>$files->openRead($key));}
            catch(\Throwable){throw new HttpError(404,'photo_file_unavailable');}
            // Keys refer to immutable bytes. Never hash the content again for revalidation.
            $etag='"'.hash('sha256',Validation::json([$owner,$plant,$variant,$generation,$key,$opened['length']])).'"';
            $headers=['Content-Type'=>'image/webp','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer',
                'Cross-Origin-Resource-Policy'=>'same-origin','Cache-Control'=>'private, no-cache','Vary'=>'Cookie','ETag'=>$etag];
            if(self::matches($ifNoneMatch,$etag)){
                fclose($opened['stream']);$opened=null;
                return ['status'=>304,'headers'=>$headers];
            }
            return $opened+['status'=>200,'contentType'=>'image/webp','headers'=>$headers];
        });}catch(\Throwable $e){
            if(is_resource($opened['stream']??null))fclose($opened['stream']);
            if($e instanceof HttpError)throw $e;
            throw new HttpError(503,'photo_read_unavailable');
        }
    }

    private static function matches(string $value,string $etag):bool
    {
        if(strlen($value)>8192)return false;
        if(trim($value)==='*')return true;
        foreach(explode(',',$value) as $candidate){
            $candidate=trim($candidate);
            if(str_starts_with($candidate,'W/'))$candidate=substr($candidate,2);
            if($candidate===$etag)return true;
        }
        return false;
    }
}
