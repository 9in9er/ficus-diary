<?php
declare(strict_types=1);
namespace Ficus\Next;
final class NoteService
{
    public function __construct(private AuthRepository $db,private PlantDomainService $plants,private DomainMutations $mutations,private DomainConfig $policy) {}
    public function list(string $owner,string $plant,int $limit,int $offset):array
    {
        $this->plants->owned($owner,$plant);
        if($limit<1||$limit>100||$offset<0||$offset>100000)throw new HttpError(422,'invalid_page');
        $total=(int)$this->db->execute('SELECT COUNT(*) FROM notes WHERE user_id=? AND plant_id=?',[$owner,$plant])->fetchColumn();
        $rows=$this->db->execute("SELECT id,body,created_at,ordinal,revision FROM notes WHERE user_id=? AND plant_id=? ORDER BY ordinal,id LIMIT $limit OFFSET $offset",[$owner,$plant])->fetchAll();
        return ['items'=>array_map(static fn(array $n):array=>['id'=>$n['id'],'text'=>$n['body'],'createdAt'=>AuthRepository::iso($n['created_at']),'ordinal'=>(int)$n['ordinal'],'revision'=>(int)$n['revision']],$rows),'total'=>$total];
    }
    public function mutate(string $sid,string $route,string $key,string $action,string $plant,?string $note,array $input,?int $revision):array
    {
        return $this->mutations->run($sid,$route,$key,$input,$revision,function(string $owner)use($action,$plant,$note,$input,$revision):array{
            $parent=$this->plants->owned($owner,$plant,true);
            $source=json_decode($parent['source_data'],true,512,JSON_THROW_ON_ERROR);
            if($parent['deleted_at']!==null||$parent['sold_at']!==null||\Ficus\Rules::truthy($source['_photoDeleting']??null))throw new HttpError(409,'notes_unavailable');
            $current=null;
            if($action!=='add'){
                if(!is_string($note)||$note===''||strlen($note)>128)throw new HttpError(422,'invalid_note_id');
                $current=$this->db->execute('SELECT * FROM notes WHERE user_id=? AND plant_id=? AND id=? FOR UPDATE',[$owner,$plant,$note])->fetch();
                if(!$current)throw new HttpError(404,'not_found');if($revision===null||(int)$current['revision']!==$revision)throw new HttpError(409,'revision_conflict');
            }
            if($action==='delete'){
                PlantFields::keys($input,[]);$this->db->execute('DELETE FROM notes WHERE user_id=? AND plant_id=? AND id=?',[$owner,$plant,$note]);
                $data=['id'=>$note,'plantId'=>$plant,'deleted'=>true];
            }else{
                PlantFields::keys($input,['text']);if(!isset($input['text'])||!is_string($input['text'])||\Ficus\Rules::trim($input['text'])==='')throw new HttpError(422,'invalid_text');$text=Validation::text($input['text'],$this->policy->noteBytes);
                $budget=$this->db->execute('SELECT COUNT(*) AS count,COALESCE(SUM(OCTET_LENGTH(body)),0) AS bytes,COALESCE(MAX(ordinal),0) AS last_ordinal FROM notes WHERE user_id=? AND plant_id=?',[$owner,$plant])->fetch();
                if($action==='add'&&(int)$budget['count']>=$this->policy->noteCount)throw new HttpError(429,'note_quota');
                $newBytes=(int)$budget['bytes']-strlen($current['body']??'')+strlen($text);
                if($newBytes>$this->policy->notesBytes&&$newBytes>(int)$budget['bytes'])throw new HttpError(429,'note_budget');
                if($action==='add'){
                    $note='n_'.Tokens::generate();$at=AuthRepository::iso((string)$this->db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn());
                    (new NoteRepository($this->db->pdo))->create($owner,$plant,$note,$text,(int)$budget['last_ordinal']+1,[],$at,$this->policy->noteBytes);
                }else $this->db->execute('UPDATE notes SET body=?,revision=revision+1 WHERE user_id=? AND plant_id=? AND id=?',[$text,$owner,$plant,$note]);
                $data=['id'=>$note,'plantId'=>$plant,'revision'=>$current===null?1:(int)$current['revision']+1];
            }
            $this->db->execute('UPDATE plants SET revision=revision+1 WHERE user_id=? AND id=?',[$owner,$plant]);$data['plantRevision']=(int)$parent['revision']+1;return ['status'=>$action==='add'?201:200,'data'=>$data];
        });
    }
}
