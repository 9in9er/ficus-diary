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

    public function issue(string $sid,string $requestKey,string $plant,array $input,?int $revision,bool $renewDraft=false):array
    {
        PlantFields::keys($input,['size']);Validation::id($plant);
        $size=$input['size']??null;if(!is_int($size)||$size<1||$size>LocalFiles::MAX_BYTES)throw new HttpError(422,'invalid_photo_size');
        // Store only the ticket identifier in durable receipts. Capabilities are reissued below.
        $result=$this->mutations->run($sid,($renewDraft?'photo-draft-ticket:':'photo-ticket:').$plant,$requestKey,$input,$revision,function($owner)use($sid,$plant,$size,$revision,$renewDraft){
            $p=(new PlantRepository($this->db->pdo))->photoParent($owner,$plant,true);
            if(!$p)throw new HttpError(404,'not_found');
            $this->availableParent($p);
            if($revision===null||(int)$p['revision']!==$revision)throw new HttpError(409,'revision_conflict');
            if($p['deleted_at']!==null)throw new HttpError(409,'photo_unavailable');
            if($renewDraft){
                if($p['publication_state']!=='draft')throw new HttpError(409,'photo_draft_published');
                $this->retireTickets($owner,$plant);
            }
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
        $parent=(new PlantRepository($this->db->pdo))->photoParent($session['user_id'],$t['plant_id']);
        if(!$parent)throw new HttpError(404,'not_found');$this->availableParent($parent);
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
            $parent=(new PlantRepository($this->db->pdo))->photoParent($owner,$plant,true);
            if(!$parent)throw new HttpError(404,'not_found');$this->availableParent($parent);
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
                $this->db->execute("UPDATE photo_uploads SET state='uploaded',upload_sha256=? WHERE id=?",[hash('sha256',$bytes),$ticket['id']]);
                return ['data'=>['uploadId'=>$ticket['id'],'state'=>'uploaded']];
            });
        });
    }

    private function ticket(string $sid,string $owner,string $plant,string $id,bool $lock=true):array
    {
        $t=$this->db->execute('SELECT *,expires_at>UTC_TIMESTAMP(6) valid FROM photo_uploads WHERE user_id=? AND plant_id=? AND id=?'.($lock?' FOR UPDATE':''),[$owner,$plant,$id])->fetch();
        if(!$t||!hash_equals($t['session_hash'],Tokens::digest($sid)))throw new HttpError(404,'not_found');
        return $t;
    }

    private function current(array $parent,array $ticket):void
    {
        $this->availableParent($parent);
        if(!(bool)$ticket['valid'])throw new HttpError(410,'photo_ticket_expired');
        if($parent['deleted_at']!==null)throw new HttpError(409,'photo_unavailable');
        if((int)$parent['revision']!==(int)$ticket['expected_revision']||(int)$parent['photo_generation']!==(int)$ticket['expected_generation'])throw new HttpError(409,'revision_conflict');
    }

    private function availableParent(array $parent):void
    {
        if($parent['publication_state']==='cancelled'||($parent['publication_state']==='draft'&&!(bool)$parent['draft_valid']))throw new HttpError(410,'photo_draft_unavailable');
        if($parent['deleted_at']!==null)throw new HttpError(409,'photo_unavailable');
    }

    public static function preparedKeys(string $owner,string $plant,string $id):array
    {
        $keys=[];
        foreach(['photoKey','photoThumbKey'] as $variant){
            // Stable, domain-separated keys let retries reuse files even after SQL rollback.
            $h=substr(hash('sha256','sql-photo-prepared-v1:'.$id.':'.$variant),0,32);
            $uuid=substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
            $keys[$variant]=LocalFiles::prefix($owner,$plant).'photos/'.$uuid.'.webp';
        }
        return $keys;
    }

    /** Caller holds owner and parent locks. Retain even partial-output keys for stage 6B. */
    public function retireTickets(string $owner,string $plant):void
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('Ticket retirement requires transaction');
        $tickets=$this->db->execute("SELECT * FROM photo_uploads WHERE user_id=? AND plant_id=? AND state IN ('issued','uploaded','prepared') ORDER BY id FOR UPDATE",[$owner,$plant])->fetchAll();
        foreach($tickets as $t)self::retire($this->db,$t);
    }

    public static function cleanupKeys(array $ticket):array
    {
        return array_values(array_unique(array_filter([$ticket['upload_key'],$ticket['prepared_key'],$ticket['prepared_thumb_key'],...array_values(self::preparedKeys($ticket['user_id'],$ticket['plant_id'],$ticket['id']))])));
    }

    /** Caller holds owner/parent/ticket locks. Terminal transitions and jobs are atomic. */
    public static function retire(AuthRepository $db,array $ticket,bool $preserveJobs=false):void
    {
        if(!$db->pdo->inTransaction())throw new \LogicException('Retirement requires transaction');
        if(!in_array($ticket['state'],['issued','uploaded','prepared'],true))return;
        $db->execute("UPDATE photo_uploads SET state='failed',cleanup_safe_at=UTC_TIMESTAMP(6) WHERE id=?",[$ticket['id']]);
        foreach(self::cleanupKeys($ticket) as $key){
            $job=$db->execute('SELECT user_id,plant_id FROM photo_file_jobs WHERE storage_key=? FOR UPDATE',[$key])->fetch();
            if($job&&($job['user_id']!==$ticket['user_id']||$job['plant_id']!==$ticket['plant_id']))throw new HttpError(409,'photo_integrity_conflict');
            if(!$job||!$preserveJobs)PhotoCleanupPolicy::enqueue($db,$ticket['user_id'],$ticket['plant_id'],$key,'uncommitted',$ticket['id']);
        }
    }

    private function verifyPrepared(LocalFiles $files,string $owner,string $plant,array $ticket):void
    {
        if($ticket['prepared_metadata']===null)throw new HttpError(409,'photo_not_prepared');
        $metadata=json_decode($ticket['prepared_metadata'],true,16,JSON_THROW_ON_ERROR);
        $actual=$files->metadata($owner,$plant,['photoKey'=>$ticket['prepared_key'],'photoThumbKey'=>$ticket['prepared_thumb_key']]);
        if($actual!=$metadata)throw new HttpError(409,'photo_integrity_conflict');
    }

    /** No references become visible here. A failed SQL transaction leaves reusable private files. */
    public function prepare(string $sid,string $plant,string $id,LocalFiles $files):array
    {
        Validation::id($plant);
        $owner=$this->sessions->resolve($sid)['user_id'];
        return Connection::transaction($this->db->pdo,function()use($sid,$owner,$plant,$id,$files){
            $user=$this->db->user($owner,true);$this->sessions->resolve($sid,false,true);
            if(!$user||$user['status']!=='active')throw new HttpError(401,'unauthorized');
            $parent=(new PlantRepository($this->db->pdo))->photoParent($owner,$plant,true);
            if(!$parent)throw new HttpError(404,'not_found');
            $ticket=$this->ticket($sid,$owner,$plant,$id);
            $this->current($parent,$ticket);
            if(!in_array($ticket['state'],['uploaded','prepared'],true))throw new HttpError(409,'photo_ticket_state');
            return $files->locked($owner,$plant,function()use($files,$owner,$plant,$ticket){
                if($ticket['state']==='prepared')$this->verifyPrepared($files,$owner,$plant,$ticket);
                else{
                    $path=$files->path($ticket['upload_key']);
                    if(!is_file($path)||$ticket['upload_sha256']===null||!hash_equals($ticket['upload_sha256'],hash_file('sha256',$path)))throw new HttpError(409,'photo_upload_integrity');
                    $keys=self::preparedKeys($owner,$plant,$ticket['id']);
                    try{$files->versions($owner,$plant,$ticket['upload_key'],(int)$ticket['byte_size'],$keys);}
                    catch(\Ficus\ApiError $e){throw new HttpError($e->status,'invalid_photo_upload');}
                    $metadata=$files->metadata($owner,$plant,$keys);
                    $this->db->execute("UPDATE photo_uploads SET state='prepared',prepared_key=?,prepared_thumb_key=?,prepared_metadata=? WHERE id=?",[$keys['photoKey'],$keys['photoThumbKey'],Validation::json($metadata),$ticket['id']]);
                }
                return ['data'=>['uploadId'=>$ticket['id'],'state'=>'prepared']];
            });
        });
    }

    /** Internal service only. Owner/session -> parent -> ticket -> filesystem lock. */
    public function commit(string $sid,string $requestKey,string $plant,string $id,?int $revision,LocalFiles $files):array
    {
        Validation::id($plant);
        // Check issuing-session binding even when DomainMutations returns a durable replay.
        $owner=$this->sessions->resolve($sid)['user_id'];
        $this->ticket($sid,$owner,$plant,$id,false);
        return $this->mutations->run($sid,'photo-commit:'.$plant,$requestKey,['uploadId'=>$id],$revision,function($owner)use($sid,$plant,$id,$revision,$files){
            $parent=(new PlantRepository($this->db->pdo))->photoParent($owner,$plant,true);
            if(!$parent)throw new HttpError(404,'not_found');
            $ticket=$this->ticket($sid,$owner,$plant,$id);
            if($revision===null||$revision!==(int)$ticket['expected_revision'])throw new HttpError(409,'revision_conflict');
            // A completed ticket is a receipt, never an instruction to restore old references.
            if($ticket['state']==='committed')return ['data'=>json_decode($ticket['committed_receipt'],true,16,JSON_THROW_ON_ERROR)];
            $this->current($parent,$ticket);
            if($ticket['state']!=='prepared')throw new HttpError(409,'photo_not_prepared');
            return $files->locked($owner,$plant,function()use($files,$owner,$plant,$parent,$ticket){
                $this->verifyPrepared($files,$owner,$plant,$ticket);
                $receipt=['uploadId'=>$ticket['id'],'revision'=>(int)$parent['revision']+1,'photoGeneration'=>(int)$parent['photo_generation']+1];
                $this->db->execute("UPDATE plants SET photo_key=?,photo_thumb_key=?,external_photo_url=NULL,publication_state='published',draft_expires_at=NULL,revision=revision+1,photo_generation=photo_generation+1 WHERE user_id=? AND id=?",[$ticket['prepared_key'],$ticket['prepared_thumb_key'],$owner,$plant]);
                $this->db->execute("UPDATE photo_uploads SET state='committed',cleanup_safe_at=UTC_TIMESTAMP(6),committed_receipt=? WHERE id=?",[Validation::json($receipt),$ticket['id']]);
                foreach(array_unique([$parent['photo_key'],$parent['photo_thumb_key']]) as $key){
                    if($key===null)continue;
                    if(!LocalFiles::owns($owner,$plant,$key))throw new HttpError(409,'photo_integrity_conflict');
                    PhotoCleanupPolicy::enqueue($this->db,$owner,$plant,$key,'superseded');
                }
                // Retain staging keys for the future cleanup worker as well.
                PhotoCleanupPolicy::enqueue($this->db,$owner,$plant,$ticket['upload_key'],'uncommitted',$ticket['id']);
                return ['data'=>$receipt];
            });
        });
    }
}
