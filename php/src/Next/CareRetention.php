<?php
declare(strict_types=1);
namespace Ficus\Next;

/** One bounded page per call; owner then parent locks serialize with care/rebuild. */
final class CareRetention
{
    public function __construct(private AuthRepository $db,private CareRetentionPolicy $policy,private ?\Closure $clock=null) {}
    public function run(?string $owner=null,bool $apply=false,int $batch=100,string $after=''):array
    {
        if($batch<1||$batch>500)throw new \InvalidArgumentException('Invalid retention batch');
        if($owner!==null)Validation::id($owner);
        $parents=$this->db->execute("SELECT user_id,id FROM plants WHERE publication_state='published' AND id>?".($owner===null?'':' AND user_id=?').' ORDER BY id LIMIT '.$batch,$owner===null?[$after]:[$after,$owner])->fetchAll();
        $report=['plants'=>0,'eligible'=>0,'preserved'=>0,'deleted'=>0,'skippedPlants'=>0,'apply'=>$apply,'next'=>null,'complete'=>count($parents)<$batch];
        foreach($parents as $id){
            $part=Connection::transaction($this->db->pdo,function()use($id,$apply,$batch){
                if(($this->db->user($id['user_id'],true)['status']??null)==='deleting')return ['skip'=>true];
                $p=(new PlantRepository($this->db->pdo))->get($id['user_id'],$id['id'],true);
                if(!$p)return ['skip'=>true];
                // Never use retention to hide an existing archive/projection discrepancy.
                $audit=(new ProjectionMaintenance($this->db))->inspect($p);
                if($audit['issues'])return ['skip'=>true];
                $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$id['user_id']])->fetchColumn()?:'UTC');
                $now=($this->clock?($this->clock)():new \DateTimeImmutable())->setTimezone($zone);$coverage=$this->policy->coverage($now);
                $protected=array_column($this->db->execute("SELECT id FROM care_events WHERE user_id=? AND plant_id=? AND type='soilCheck' AND deleted=0 ORDER BY source_at DESC,id DESC LIMIT 32",[$id['user_id'],$id['id']])->fetchAll(),'id');
                $override=json_decode($p['watering_check_override']??'null',true);$kept=0;$deleted=0;
                // Exclude dependencies in SQL so even batch=1 can progress past them.
                $exclusions=$protected?(' AND id NOT IN ('.implode(',',array_fill(0,count($protected),'?')).')'):'';
                $exclusionArgs=$protected;
                if($override!==null){$exclusions.=' AND source_at<>?';$exclusionArgs[]=$override['createdAt'];}
                $predicate="user_id=? AND plant_id=? AND deleted=0 AND source_valid=1 AND ((type='soilCheck' AND event_day<?) OR (type='checkPostponed' AND event_day<?))";
                $args=[$id['user_id'],$id['id'],$coverage['soilCheck']['from'],$coverage['checkPostponed']['from']];
                $kept=(int)$this->db->execute('SELECT COUNT(*) FROM care_events WHERE '.$predicate.' AND NOT (1=1'.$exclusions.')',[...$args,...$exclusionArgs])->fetchColumn();
                $rows=$this->db->execute('SELECT id,type,source_at FROM care_events WHERE '.$predicate.$exclusions.' ORDER BY id LIMIT '.$batch,[...$args,...$exclusionArgs])->fetchAll();
                foreach($rows as $e){
                    if(in_array($e['id'],$protected,true)||($override!==null&&$e['source_at']===($override['createdAt']??null))){$kept++;continue;}
                    if($apply){
                        $this->db->execute('INSERT INTO care_retired_events(user_id,plant_id,id) VALUES (?,?,?)',[$id['user_id'],$id['id'],$e['id']]);
                        $deleted+=$this->db->execute('DELETE FROM care_events WHERE user_id=? AND plant_id=? AND id=? AND deleted=0',[$id['user_id'],$id['id'],$e['id']])->rowCount();
                    }
                }
                return ['eligible'=>count($rows),'preserved'=>$kept,'deleted'=>$deleted,'full'=>count($rows)===$batch];
            });
            $report['plants']++;
            if(isset($part['skip']))$report['skippedPlants']++;
            else foreach(['eligible','preserved','deleted']as $key)$report[$key]+=$part[$key];
            // Repeat this plant on apply if a page may contain more removable events.
            if($apply&&($part['full']??false)&&$part['deleted']>0){$report['complete']=false;break;}
            $after=$id['id'];
        }
        $report['next']=$report['complete']?null:$after;return $report;
    }
}
