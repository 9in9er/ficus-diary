<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Unpublished creation coordinator. No HTTP routes; files use the existing ticket pipeline. */
final class PhotoDrafts
{
    public function __construct(private AuthRepository $db,private SessionRepository $sessions,private DomainMutations $mutations,private PlantDomainService $plants,private PhotoTickets $photos,private int $lifetime=86400)
    {
        if($lifetime<300||$lifetime>604800)throw new \InvalidArgumentException('Draft lifetime must be 5 minutes to 7 days');
    }
    public function create(string $sid,string $key,array $input):array
    {
        PlantFields::creation($input);
        $result=$this->mutations->run($sid,'photo-draft-create',$key,$input,null,function($owner,$user)use($input){
            $active=(int)$this->db->execute("SELECT COUNT(*) FROM plants WHERE user_id=? AND publication_state='draft' AND draft_expires_at>UTC_TIMESTAMP(6)",[$owner])->fetchColumn();
            $quota=$this->db->execute('SELECT parallel_uploads FROM user_quotas WHERE user_id=?',[$owner])->fetchColumn();
            if($quota===false)throw new HttpError(503,'quota_unavailable');
            if($active>=(int)$quota)throw new HttpError(429,'photo_draft_quota');
            $id=$this->plants->createRow($owner,$user,$input,$this->lifetime);
            return ['status'=>201,'data'=>['id'=>$id,'revision'=>1]];
        });
        // A replay never revives a cancelled/expired draft. Published replay returns current DTO.
        return ['status'=>$result['status']??201,'data'=>$this->get($sid,$result['data']['id'])];
    }
    public function get(string $sid,string $id):array
    {
        $owner=$this->sessions->resolve($sid)['user_id'];Validation::id($id);
        $p=(new PlantRepository($this->db->pdo))->photoParent($owner,$id);
        if(!$p)throw new HttpError(404,'not_found');
        if($p['publication_state']==='cancelled'||($p['publication_state']==='draft'&&!(bool)$p['draft_valid'])||$p['deleted_at']!==null)throw new HttpError(410,'photo_draft_unavailable');
        return ['plant'=>(new PlantRepository($this->db->pdo))->hydrate($owner,[$p])[0],'state'=>$p['publication_state'],'expiresAt'=>AuthRepository::iso($p['draft_expires_at'])];
    }
    public function ticket(string $sid,string $key,string $id,array $input,?int $revision):array
    {
        $draft=$this->get($sid,$id);
        if($draft['state']!=='draft')throw new HttpError(409,'photo_draft_published');
        return $this->photos->issue($sid,$key,$id,$input,$revision,true);
    }
    public function publish(string $sid,string $key,string $id,string $uploadId,?int $revision,\Ficus\LocalFiles $files):array
    {
        $this->get($sid,$id);
        $receipt=$this->photos->commit($sid,$key,$id,$uploadId,$revision,$files);
        return ['data'=>['receipt'=>$receipt['data'],'plant'=>$this->get($sid,$id)['plant']]];
    }
    public function cancel(string $sid,string $key,string $id):array
    {
        Validation::id($id);
        return $this->mutations->run($sid,'photo-draft-cancel:'.$id,$key,[],null,function($owner)use($id){
            $p=(new PlantRepository($this->db->pdo))->photoParent($owner,$id,true);
            if(!$p)throw new HttpError(404,'not_found');
            if($p['publication_state']==='published')throw new HttpError(409,'photo_draft_published');
            if($p['publication_state']!=='cancelled'){
                $this->db->execute("UPDATE plants SET publication_state='cancelled',draft_cleanup_safe_at=UTC_TIMESTAMP(6),revision=revision+1 WHERE user_id=? AND id=?",[$owner,$id]);
                // Parent lock precedes every ticket lock, matching prepare/commit.
                $this->photos->retireTickets($owner,$id);
            }
            return ['data'=>['id'=>$id,'state'=>'cancelled']];
        });
    }
}
