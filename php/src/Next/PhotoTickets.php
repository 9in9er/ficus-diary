<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\{LocalFiles,SignedLinks};

/** SQL ticket foundation. Not registered with HTTP until the complete photo flow is ready. */
final class PhotoTickets
{
    private SignedLinks $links;
    public function __construct(private AuthRepository $db,private SessionRepository $sessions,private DomainMutations $mutations,string $signingKey,string $origin)
    {
        if(strlen($signingKey)<32)throw new \InvalidArgumentException('Invalid photo signing configuration');
        // Separate capabilities from the production Firebase file API even with shared configuration.
        $this->links=new SignedLinks(hash_hmac('sha256','sql-photo-v1',$signingKey,true),$origin);
    }
    private function url(string $purpose,array $claims,int $seconds):string
    {return str_replace('/api/files?','/api/v1/photo-files?',$this->links->issue($purpose,$claims,$seconds));}

    public function issue(string $sid,string $requestKey,string $plant,array $input,?int $revision):array
    {
        PlantFields::keys($input,['size']);Validation::id($plant);
        $size=$input['size']??null;if(!is_int($size)||$size<1||$size>LocalFiles::MAX_BYTES)throw new HttpError(422,'invalid_photo_size');
        // Store only the ticket identifier in durable receipts. Capabilities are reissued below.
        $result=$this->mutations->run($sid,'photo-ticket:'.$plant,$requestKey,$input,$revision,function($owner)use($sid,$plant,$size,$revision){
            $p=(new PlantRepository($this->db->pdo))->get($owner,$plant,true);
            if(!$p)throw new HttpError(404,'not_found');
            if($revision===null||(int)$p['revision']!==$revision)throw new HttpError(409,'revision_conflict');
            if($p['deleted_at']!==null)throw new HttpError(409,'photo_unavailable');
            $quota=$this->db->execute('SELECT upload_hourly,upload_daily,parallel_uploads FROM user_quotas WHERE user_id=?',[$owner])->fetch();
            if(!$quota)throw new HttpError(503,'quota_unavailable');
            $used=$this->db->execute("SELECT COALESCE(SUM(created_at>UTC_TIMESTAMP(6)-INTERVAL 1 HOUR),0) hourly,COUNT(*) daily,COALESCE(SUM(state IN ('issued','uploaded','prepared') AND expires_at>UTC_TIMESTAMP(6)),0) active FROM photo_uploads WHERE user_id=? AND created_at>UTC_TIMESTAMP(6)-INTERVAL 1 DAY",[$owner])->fetch();
            if((int)$used['hourly']>=(int)$quota['upload_hourly']||(int)$used['daily']>=(int)$quota['upload_daily']||(int)$used['active']>=(int)$quota['parallel_uploads'])throw new HttpError(429,'photo_upload_quota');
            $id=LocalFiles::uuid();$key=LocalFiles::prefix($owner,$plant).'uploads/'.$id.'.webp';
            $this->db->execute('INSERT INTO photo_uploads(id,user_id,plant_id,expected_revision,expected_generation,session_hash,upload_key,byte_size,expires_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)+INTERVAL 300 SECOND)',[$id,$owner,$plant,$revision,$p['photo_generation'],Tokens::digest($sid),$key,$size]);
            return ['data'=>['uploadId'=>$id]];
        });
        return ['data'=>$this->capability($sid,$result['data']['uploadId'])];
    }

    public function capability(string $sid,string $id):array
    {
        $session=$this->sessions->resolve($sid);
        $t=$this->db->execute('SELECT *,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) seconds_left FROM photo_uploads WHERE user_id=? AND id=?',[$session['user_id'],$id])->fetch();
        if(!$t||!hash_equals($t['session_hash'],Tokens::digest($sid)))throw new HttpError(404,'not_found');
        if((int)$t['seconds_left']<1)throw new HttpError(410,'photo_ticket_expired');
        if(!in_array($t['state'],['issued','uploaded'],true))throw new HttpError(409,'photo_ticket_state');
        $seconds=min(300,(int)$t['seconds_left']);
        return ['uploadId'=>$t['id'],'url'=>$this->url('upload',['uid'=>$t['user_id'],'plantId'=>$t['plant_id'],'key'=>$t['upload_key'],'uploadId'=>$t['id'],'size'=>(int)$t['byte_size']],$seconds),'expiresIn'=>$seconds];
    }

    /** Verification alone never authorizes filesystem access: caller must recheck session/ticket. */
    public function verifyUpload(string $token):array
    {
        try{$claims=$this->links->verify($token,'upload');}catch(\Ficus\ApiError){throw new HttpError(403,'invalid_photo_capability');}
        if(!is_string($claims['uploadId']??null)||!is_int($claims['size']??null)||$claims['size']<1||$claims['size']>LocalFiles::MAX_BYTES)throw new HttpError(403,'invalid_photo_capability');
        return $claims;
    }

    /** Caller bounds the HTTP body before constructing this string. No HTTP route yet. */
    public function upload(string $sid,string $token,string $bytes,LocalFiles $files):array
    {
        $claims=$this->verifyUpload($token);
        $owner=$this->sessions->resolve($sid)['user_id'];
        if(($claims['uid']??null)!==$owner)throw new HttpError(403,'invalid_photo_capability');
        if(strlen($bytes)!==$claims['size'])throw new HttpError(422,'invalid_photo_size');
        return Connection::transaction($this->db->pdo,function()use($sid,$claims,$owner,$bytes,$files){
            $user=$this->db->user($owner,true);
            $this->sessions->resolve($sid,false,true);
            if(!$user||$user['status']!=='active')throw new HttpError(401,'unauthorized');
            $plant=$claims['plantId']??'';Validation::id($plant);
            $parent=(new PlantRepository($this->db->pdo))->get($owner,$plant,true);
            if(!$parent||$parent['deleted_at']!==null)throw new HttpError(409,'photo_unavailable');
            $ticket=$this->db->execute('SELECT *,expires_at>UTC_TIMESTAMP(6) valid FROM photo_uploads WHERE user_id=? AND plant_id=? AND id=? FOR UPDATE',[$owner,$plant,$claims['uploadId']])->fetch();
            if(!$ticket||!hash_equals($ticket['session_hash'],Tokens::digest($sid))||($claims['key']??null)!==$ticket['upload_key']||(int)$ticket['byte_size']!==$claims['size'])throw new HttpError(403,'invalid_photo_capability');
            if(!(bool)$ticket['valid'])throw new HttpError(410,'photo_ticket_expired');
            if(!in_array($ticket['state'],['issued','uploaded'],true))throw new HttpError(409,'photo_ticket_state');
            if((int)$parent['revision']!==(int)$ticket['expected_revision']||(int)$parent['photo_generation']!==(int)$ticket['expected_generation'])throw new HttpError(409,'revision_conflict');
            return $files->locked($owner,$plant,function()use($files,$ticket,$bytes){
                try{
                    // Validate before publishing immutable staging bytes; discard normalized output here.
                    LocalFiles::normalize($bytes);
                    $files->accept($ticket['upload_key'],$bytes,(int)$ticket['byte_size']);
                }catch(\Ficus\ApiError $e){throw new HttpError($e->status,'invalid_photo_upload');}
                $this->db->execute("UPDATE photo_uploads SET state='uploaded' WHERE id=?",[$ticket['id']]);
                return ['data'=>['uploadId'=>$ticket['id'],'state'=>'uploaded']];
            });
        });
    }
}
