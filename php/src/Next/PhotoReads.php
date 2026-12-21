<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\{LocalFiles,SignedLinks};

/** No HTTP routes. Capabilities are reauthorized against current SQL references at open. */
final class PhotoReads
{
    private SignedLinks $links;
    public function __construct(private AuthRepository $db,private SessionRepository $sessions,string $signingKey,string $origin,?\Closure $clock=null)
    {
        if(strlen($signingKey)<32)throw new \InvalidArgumentException('Invalid photo signing configuration');
        $this->links=new SignedLinks(hash_hmac('sha256','sql-photo-v1',$signingKey,true),$origin,$clock);
    }
    private function item(array $item):void
    {
        PlantFields::keys($item,['plantId','variant','photoGeneration']);
        if(!is_string($item['plantId']??null)||!in_array($item['variant']??null,['original','thumbnail'],true)
            ||!is_int($item['photoGeneration']??null)||$item['photoGeneration']<0)throw new HttpError(422,'invalid_photo_read');
        Validation::id($item['plantId']);
    }
    private function local(array $p,string $owner):bool
    {
        return $p['external_photo_url']===null&&LocalFiles::owns($owner,$p['id'],$p['photo_key'])
            &&LocalFiles::owns($owner,$p['id'],$p['photo_thumb_key'])&&$p['photo_key']!==$p['photo_thumb_key'];
    }
    private function key(array $p,string $variant):?string{return $p[$variant==='original'?'photo_key':'photo_thumb_key'];}

    public function batch(string $sid,array $items):array
    {
        if(!array_is_list($items)||count($items)<1||count($items)>30)throw new HttpError(422,'invalid_photo_batch');
        foreach($items as $item){if(!is_array($item))throw new HttpError(422,'invalid_photo_read');$this->item($item);}
        $owner=$this->sessions->resolve($sid)['user_id'];$ids=array_values(array_unique(array_column($items,'plantId')));
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $rows=$this->db->execute("SELECT id,photo_key,photo_thumb_key,external_photo_url,photo_generation FROM plants WHERE user_id=? AND publication_state='published' AND id IN ($marks)",[$owner,...$ids])->fetchAll();
        $parents=array_column($rows,null,'id');$out=[];
        foreach($items as $item){
            $p=$parents[$item['plantId']]??null;$result=$item+['state'=>'unavailable'];
            if($p){
                if((int)$p['photo_generation']!==$item['photoGeneration'])$result['state']='stale_generation';
                elseif($this->local($p,$owner)){
                    $key=$this->key($p,$item['variant']);
                    $claims=['uid'=>$owner,'plantId'=>$p['id'],'key'=>$key,'variant'=>$item['variant'],'photoGeneration'=>(int)$p['photo_generation'],'session'=>hash('sha256',$sid)];
                    $result=array_replace($result,['state'=>'local','key'=>$key,'url'=>str_replace('/api/files?','/api/v1/photo-files?',$this->links->issue('read',$claims,LocalFiles::READ_SECONDS)),'expiresIn'=>LocalFiles::READ_SECONDS]);
                }elseif($p['photo_key']===null&&$p['photo_thumb_key']===null){
                    $result['state']=$p['external_photo_url']===null?'none':'external';
                    if($result['state']==='external')$result['photo']=$p['external_photo_url'];
                }
            }
            $out[]=$result;
        }
        return ['data'=>['owner'=>$owner,'items'=>$out]];
    }
    public function signed(string $sid,string $plant,string $variant,int $generation):array
    {
        $item=$this->batch($sid,[['plantId'=>$plant,'variant'=>$variant,'photoGeneration'=>$generation]])['data']['items'][0];
        if($item['state']==='unavailable')throw new HttpError(404,'not_found');
        if($item['state']==='stale_generation')throw new HttpError(409,'photo_generation_conflict');
        return ['data'=>$item];
    }
    /** Caller owns stream and must close it. Do not JSON-serialize this internal response. */
    public function open(string $sid,string $token,LocalFiles $files,?\Closure $limitOriginal=null):array
    {
        try{$claims=$this->links->verify($token,'read');}catch(\Ficus\ApiError){throw new HttpError(403,'invalid_photo_capability');}
        try{$this->item(['plantId'=>$claims['plantId'],'variant'=>$claims['variant']??null,'photoGeneration'=>$claims['photoGeneration']??null]);}
        catch(HttpError){throw new HttpError(403,'invalid_photo_capability');}
        if(!is_string($claims['session']??null)||!hash_equals(hash('sha256',$sid),$claims['session']))throw new HttpError(403,'invalid_photo_capability');
        $owner=$this->sessions->resolve($sid)['user_id'];
        if($claims['uid']!==$owner)throw new HttpError(403,'invalid_photo_capability');
        if($claims['variant']==='original'&&$limitOriginal)$limitOriginal();
        $opened=null;
        try{return Connection::transaction($this->db->pdo,function()use($sid,$owner,$claims,$files,&$opened){
            $user=$this->db->user($owner,true);$this->sessions->resolve($sid,false,true);
            if(!$user||$user['status']!=='active')throw new HttpError(401,'unauthorized');
            $p=(new PlantRepository($this->db->pdo))->get($owner,$claims['plantId'],true);
            if(!$p||!$this->local($p,$owner)||(int)$p['photo_generation']!==$claims['photoGeneration']||$this->key($p,$claims['variant'])!==$claims['key'])throw new HttpError(404,'photo_unavailable');
            try{$opened=$files->locked($owner,$p['id'],fn()=>$files->openRead($claims['key']));}
            catch(\Throwable){throw new HttpError(404,'photo_file_unavailable');}
            return $opened+['contentType'=>'image/webp','headers'=>['Content-Type'=>'image/webp','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']];
        });}catch(\Throwable $e){
            if(is_resource($opened['stream']??null))fclose($opened['stream']);
            if($e instanceof HttpError)throw $e;
            throw new HttpError(503,'photo_read_unavailable');
        }
    }
}
