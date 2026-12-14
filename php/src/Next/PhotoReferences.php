<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** Reference-only mutations. External URLs are never fetched, probed or proxied. */
final class PhotoReferences
{
    public function __construct(private AuthRepository $db,private DomainMutations $mutations,private PlantDomainService $plants,private PlantRepository $repository) {}

    public static function externalUrl(mixed $url):string
    {
        if(!is_string($url)||!mb_check_encoding($url,'UTF-8')||mb_strlen($url)>2048
            ||preg_match('/[\x00-\x20\x7f]|\p{C}/u',$url)||preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i',$url)
            ||str_contains($url,'\\')||!filter_var($url,FILTER_VALIDATE_URL))throw new HttpError(422,'invalid_external_photo');
        $parts=parse_url($url);
        if(!$parts||strtolower($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))throw new HttpError(422,'invalid_external_photo');
        return $url;
    }

    public function create(string $sid,string $key,array $form,mixed $url):array
    {
        $url=self::externalUrl($url);PlantFields::creation($form);
        return $this->mutations->run($sid,'photo-external-create',$key,['form'=>$form,'photo'=>$url],null,function($owner,$user)use($form,$url){
            $id=$this->plants->createRow($owner,$user,$form);
            $this->db->execute('UPDATE plants SET external_photo_url=?,photo_generation=1 WHERE user_id=? AND id=?',[$url,$owner,$id]);
            return ['status'=>201,'data'=>['id'=>$id,'revision'=>1,'photoGeneration'=>1]];
        });
    }

    public function external(string $sid,string $key,string $plant,mixed $url,?int $revision,int $generation):array
    {
        return $this->change($sid,$key,$plant,self::externalUrl($url),$revision,$generation);
    }
    public function detach(string $sid,string $key,string $plant,?int $revision,int $generation):array
    {
        return $this->change($sid,$key,$plant,null,$revision,$generation);
    }
    private function change(string $sid,string $key,string $plant,?string $url,?int $revision,int $generation):array
    {
        Validation::id($plant);if($generation<0)throw new HttpError(422,'invalid_photo_generation');
        return $this->mutations->run($sid,($url===null?'photo-detach:':'photo-external:').$plant,$key,['photo'=>$url,'photoGeneration'=>$generation],$revision,function($owner)use($plant,$url,$revision,$generation){
            $p=$this->repository->get($owner,$plant,true);
            if(!$p)throw new HttpError(404,'not_found');
            if($p['deleted_at']!==null)throw new HttpError(409,'photo_unavailable');
            if($revision===null||(int)$p['revision']!==$revision||(int)$p['photo_generation']!==$generation)throw new HttpError(409,'revision_conflict');
            $same=$p['photo_key']===null&&$p['photo_thumb_key']===null&&$p['external_photo_url']===$url;
            if(!$same){
                foreach(array_unique([$p['photo_key'],$p['photo_thumb_key']]) as $old){
                    if($old===null)continue;
                    if(!LocalFiles::owns($owner,$plant,$old))throw new HttpError(409,'photo_integrity_conflict');
                    $this->db->execute('INSERT INTO photo_file_jobs(user_id,plant_id,storage_key,reason) VALUES (?,?,?,?)',[$owner,$plant,$old,$url===null?'detached':'superseded']);
                }
                $this->db->execute('UPDATE plants SET photo_key=NULL,photo_thumb_key=NULL,external_photo_url=?,revision=revision+1,photo_generation=photo_generation+1 WHERE user_id=? AND id=?',[$url,$owner,$plant]);
            }
            return ['data'=>['id'=>$plant,'revision'=>$revision+(int)!$same,'photoGeneration'=>$generation+(int)!$same,'changed'=>!$same]];
        });
    }
}
