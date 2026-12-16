<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** Owner-scoped operational counters for the trusted CLI. */
final readonly class AccountUsage
{
    public function __construct(private AuthRepository $db,private Config $config,private LocalFiles $files) {}

    public function report(string $owner): array
    {
        Validation::id($owner);
        $snapshot=Connection::transaction($this->db->pdo,function()use($owner):array{
            $quota=$this->db->execute('SELECT u.plant_limit_override,q.upload_hourly,q.upload_daily,q.parallel_uploads
                FROM users u LEFT JOIN user_quotas q ON q.user_id=u.id WHERE u.id=?',[$owner])->fetch();
            if(!$quota)throw new HttpError(404,'not_found');
            $quota['plant_limit']=(int)($quota['plant_limit_override']??$this->config->plantLimit);
            foreach($quota as &$value)if($value!==null)$value=(int)$value;
            unset($value);

            $plants=$this->db->execute("SELECT COALESCE(SUM(publication_state='published' AND is_wishlisted=0),0) AS plants,
                COALESCE(SUM(publication_state='published' AND is_wishlisted=1),0) AS wishlist,
                COALESCE(SUM(draft_finalized_at IS NULL),0) AS plant_quota_used FROM plants WHERE user_id=?",[$owner])->fetch();
            $records=$this->db->execute('SELECT
                (SELECT COUNT(*) FROM care_events WHERE user_id=? AND deleted=0) AS care_events,
                (SELECT COUNT(*) FROM care_events WHERE user_id=? AND deleted=1) AS deleted_care_events,
                (SELECT COUNT(*) FROM care_retired_events WHERE user_id=?) AS retained_care_fences,
                (SELECT COUNT(*) FROM notes WHERE user_id=?) AS notes',[$owner,$owner,$owner,$owner])->fetch();
            $uploads=$this->db->execute("SELECT COUNT(*) AS unfinished_uploads,
                COALESCE(SUM(expires_at>UTC_TIMESTAMP(6)),0) AS active_uploads,
                COALESCE(SUM(IF(expires_at>UTC_TIMESTAMP(6),byte_size,0)),0) AS reserved_upload_bytes
                FROM photo_uploads WHERE user_id=? AND state IN ('issued','uploaded','prepared')",[$owner])->fetch();
            $photos=$this->db->execute('SELECT id,photo_key,photo_thumb_key FROM plants WHERE user_id=? AND (photo_key IS NOT NULL OR photo_thumb_key IS NOT NULL)',[$owner])->fetchAll();
            $jobs=$this->db->execute("SELECT state,COUNT(*) AS total FROM photo_file_jobs WHERE user_id=? AND state<>'done' GROUP BY state",[$owner])->fetchAll();
            $held=(int)$this->db->execute('SELECT COUNT(*) FROM file_cleanup_intents WHERE owner_id=?',[$owner])->fetchColumn();
            return ['quotas'=>$quota,'usage'=>array_map('intval',$plants+$records+$uploads),'photos'=>$photos,'jobs'=>$jobs,'held'=>$held];
        });

        $bytes=['original_bytes'=>0,'thumbnail_bytes'=>0,'photo_bytes'=>0,'unavailable_photo_files'=>0];
        $seen=[];
        foreach($snapshot['photos'] as $photo){
            foreach(['photo_key'=>'original_bytes','photo_thumb_key'=>'thumbnail_bytes'] as $column=>$counter){
                $key=$photo[$column];
                if($key===null)continue;
                if(!LocalFiles::owns($owner,$photo['id'],$key)){$bytes['unavailable_photo_files']++;continue;}
                try {
                    if(!isset($seen[$key])){
                        $opened=$this->files->openRead($key);
                        fclose($opened['stream']);
                        $seen[$key]=$opened['length'];
                    }
                    $bytes[$counter]+=$seen[$key];
                } catch(\RuntimeException|\Ficus\ApiError){
                    $bytes['unavailable_photo_files']++;
                }
            }
        }
        $bytes['photo_bytes']=array_sum($seen);
        $jobs=['pending'=>0,'leased'=>0,'diagnostic'=>0];
        foreach($snapshot['jobs'] as $row)$jobs[$row['state']]=(int)$row['total'];
        return ['quotas'=>$snapshot['quotas'],'usage'=>$snapshot['usage']+$bytes,
            'photo_cleanup'=>$jobs+['total'=>array_sum($jobs),'held_intents'=>$snapshot['held']]];
    }
}
