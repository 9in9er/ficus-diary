<?php
declare(strict_types=1);
namespace Ficus\Next;

final class ProjectionMaintenance
{
    public function __construct(private AuthRepository $db) {}
    public function inspect(array $p):array
    {
        $owner=$p['user_id'];$plant=$p['id'];$issues=[];$ambiguous=false;$invalid=0;
        if(array_key_exists('owner_ref',$p)&&$p['owner_ref']===null){$issues['owner_missing']=1;$ambiguous=true;}
        $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');$now=new \DateTimeImmutable('now',$zone);
        $expected=(new CareProjection($this->db))->build($owner,$plant);$actual=json_decode($p['care_state'],true,512,JSON_THROW_ON_ERROR);
        if((int)$p['care_history_version']!==1){$issues['uninitialized']=1;$ambiguous=true;}
        $count=(int)$this->db->execute('SELECT COUNT(*) FROM care_events WHERE plant_id=?',[$plant])->fetchColumn();
        // Drafts have initialized empty care state. Audit them without repairing or publishing.
        if(($p['publication_state']??'published')!=='published'){
            if($count>0){$issues['unpublished_archive']=1;$ambiguous=true;}
            if($actual!=['wateringLog'=>[],'fertilizingLog'=>[],'soilCheckLog'=>[]]||$p['watering_check_override']!==null||($p['photo_key']??null)!==null||($p['photo_thumb_key']??null)!==null||($p['sold_at']??null)!==null||($p['deleted_at']??null)!==null){$issues['unpublished_state']=1;$ambiguous=true;}
        }

        // At most 500 archive rows per read, even for one very large plant history.
        $live=[];$dead=[]; // bounded membership checks below use projection references only.
        foreach($actual as $field=>$entries)if(is_array($entries))foreach($entries as $entry){$at=is_array($entry)?($entry['checkedAt']??null):$entry;if(is_string($at))$live[$field.'|'.$at]=false;}
        $eventAfter='';
        do{
        $rows=$this->db->execute('SELECT user_id,id,type,source_at,event_day,at_kind,occurred_at,payload,deleted,revision FROM care_events WHERE plant_id=? AND id>? ORDER BY id LIMIT 500',[$plant,$eventAfter])->fetchAll();
        foreach($rows as $e){$eventAfter=$e['id'];
            if($e['user_id']!==$owner){$issues['owner_mismatch']=1;$ambiguous=true;}
            $valid=ReadOnlyForecast::validWater($e['source_at']);
            try{Validation::day($e['event_day']);if($e['at_kind']==='instant')$valid=$valid&&strlen($e['source_at'])>10&&Validation::instant($e['source_at'])===$e['occurred_at'];else $valid=$valid&&strlen($e['source_at'])===10&&$e['occurred_at']===null&&$e['event_day']===$e['source_at'];}catch(\Throwable){$valid=false;}
            $payload=json_decode($e['payload'],true);if($e['type']==='soilCheck')$valid=$valid&&is_array($payload)&&isset($payload['condition'])&&in_array($payload['condition'],['ready','slightlyMoist','wet'],true)&&array_key_exists('wateringAt',$payload)&&($payload['wateringAt']===null||ReadOnlyForecast::validWater($payload['wateringAt']));
            if(!$valid){$invalid++;$issues['invalid_legacy_event']=1;$ambiguous=true;}
            elseif(!$e['deleted']&&new \DateTimeImmutable($e['source_at'],$zone)>$now){$issues['future_event']=1;$ambiguous=true;}
            if((int)$e['revision']<1){$issues['event_revision']=1;$ambiguous=true;}
            $field=['watering'=>'wateringLog','fertilizing'=>'fertilizingLog','soilCheck'=>'soilCheckLog'][$e['type']]??null;$ref=$field.'|'.$e['source_at'];
            if(array_key_exists($ref,$live)){if($e['deleted'])$dead[$ref]=true;else $live[$ref]=true;}
        }
        }while(count($rows)===500);
        foreach($live as $ref=>$exists)if(!$exists){if(isset($dead[$ref]))$issues['tombstone_in_projection']=1;else{$issues['archive_gap']=1;$ambiguous=true;}}
        foreach(['wateringLog'=>8,'fertilizingLog'=>8,'soilCheckLog'=>32]as $field=>$limit){
            $entries=$actual[$field]??[];
            if(!is_array($entries)||!array_is_list($entries)){$issues['invalid_projection']=1;continue;}
            if(count($entries)>$limit)$issues['projection_limit']=1;
            if($entries!=$expected[$field]){
                $issues[$field]=1;
                $sort=$entries;usort($sort,static fn($a,$b)=>strcmp(is_array($a)?($a['checkedAt']??''):(string)$a,is_array($b)?($b['checkedAt']??''):(string)$b));if($sort!=$entries)$issues['projection_order']=1;
            }
        }
        if(ReadOnlyForecast::cycle(is_array($actual['wateringLog']??null)?$actual['wateringLog']:[],$now)!==ReadOnlyForecast::cycle($expected['wateringLog'],$now))$issues['watering_cycle']=1;
        $override=$p['watering_check_override']===null?null:json_decode($p['watering_check_override'],true);
        if($override!==null){
            $ok=is_array($override)&&count($override)===4&&isset($override['until'],$override['createdAt'],$override['reason'])&&array_key_exists('wateringAt',$override)&&ReadOnlyForecast::validWater($override['until'])&&strlen($override['until'])===10&&ReadOnlyForecast::validWater($override['createdAt'])&&strlen($override['createdAt'])>10&&in_array($override['reason'],['soilCheck','postponed'],true)&&$override['wateringAt']===ReadOnlyForecast::cycle($expected['wateringLog'],$now);
            if($ok){$type=$override['reason']==='soilCheck'?'soilCheck':'checkPostponed';$ref=$this->db->execute('SELECT source_at,payload FROM care_events WHERE user_id=? AND plant_id=? AND type=? AND source_at=? AND deleted=0',[$owner,$plant,$type,$override['createdAt']])->fetch();$payload=$ref?json_decode($ref['payload'],true):null;$ok=$ref&&($payload['wateringAt']??null)===$override['wateringAt']&&($type!=='checkPostponed'||($payload['until']??null)===$override['until']);}
            if($ok){$created=new \DateTimeImmutable($override['createdAt']);$cycle=$override['wateringAt']===null?null:new \DateTimeImmutable($override['wateringAt'],$zone);$ok=$created<=$now&&($cycle===null||$created>=$cycle)&&$override['until']>=$created->setTimezone($zone)->format('Y-m-d');}
            if(!$ok){$issues['ambiguous_override']=1;$ambiguous=true;}
        }
        if($count>0&&(int)$p['care_history_revision']===0){$issues['care_revision']=1;$ambiguous=true;}
        return ['issues'=>$issues,'ambiguous'=>$ambiguous,'events'=>$count,'invalid'=>$invalid,'expected'=>$expected,'different'=>$actual!=$expected];
    }
    public function run(?string $owner,?string $plant,bool $apply=false,int $limit=PHP_INT_MAX):array
    {
        $report=['plants'=>0,'unpublished'=>0,'events'=>0,'consistent'=>0,'divergent'=>0,'uninitialized'=>0,'invalidLegacyEvents'=>0,'analysisRequired'=>0,'wouldRepair'=>0,'repaired'=>0,'errors'=>0,'categories'=>[],'apply'=>$apply];$after='';
        while($report['plants']<$limit){
            $where='id>?';$args=[$after];if($owner!==null){$where.=' AND user_id=?';$args[]=Validation::id($owner);}if($plant!==null){$where.=' AND id=?';$args[]=Validation::id($plant);}
            $batch=$this->db->execute('SELECT id,user_id FROM plants WHERE '.$where.' ORDER BY id LIMIT 100',$args)->fetchAll();if(!$batch)break;
            foreach($batch as $id){if($report['plants']>=$limit)break;$after=$id['id'];$report['plants']++;
                try{
                    $work=function()use($id,$apply):array{
                        if($apply&&!$this->db->execute('SELECT id FROM users WHERE id=? FOR UPDATE',[$id['user_id']])->fetchColumn())throw new \RuntimeException('Owner unavailable');
                        $p=$this->db->execute('SELECT p.id,p.user_id,p.publication_state,p.photo_key,p.photo_thumb_key,p.sold_at,p.deleted_at,p.care_state,p.watering_check_override,p.care_history_version,p.care_history_revision,p.revision,u.id owner_ref FROM plants p LEFT JOIN users u ON u.id=p.user_id WHERE p.user_id=? AND p.id=?'.($apply?' FOR UPDATE':''),[$id['user_id'],$id['id']])->fetch();if(!$p)return ['missing'=>true];$check=$this->inspect($p);$changed=false;
                        if($apply&&$p['publication_state']==='published'&&$check['different']&&!$check['ambiguous']){
                            if($this->db->execute('UPDATE plants SET care_state=?,revision=revision+1,care_history_revision=care_history_revision+1 WHERE user_id=? AND id=? AND revision=?',[Validation::json($check['expected']),$id['user_id'],$id['id'],$p['revision']])->rowCount()!==1)throw new \RuntimeException('Revision changed');$changed=true;
                        }
                        return [...$check,'changed'=>$changed,'unpublished'=>$p['publication_state']!=='published'];
                    };
                    if($apply){for($attempt=0;;$attempt++){try{$check=Connection::transaction($this->db->pdo,$work);break;}catch(\PDOException $e){if(!in_array((int)($e->errorInfo[1]??0),[1213,1205],true)||$attempt>=2)throw $e;usleep(10000);}}}else $check=(new StatisticsRead($this->db))->snapshot($work);
                    if(isset($check['missing'])){$report['analysisRequired']++;$report['divergent']++;$report['categories']['parent_disappeared']=($report['categories']['parent_disappeared']??0)+1;continue;}
                    $report['unpublished']+=(int)$check['unpublished'];$report['events']+=$check['events'];$report['invalidLegacyEvents']+=$check['invalid'];$report['uninitialized']+=isset($check['issues']['uninitialized'])?1:0;
                    if($check['issues'])$report['divergent']++;else $report['consistent']++;
                    if($check['ambiguous'])$report['analysisRequired']++;elseif($check['different'])$report['wouldRepair']++;
                    if($check['changed'])$report['repaired']++;
                    foreach($check['issues']as $category=>$unused)$report['categories'][$category]=($report['categories'][$category]??0)+1;
                }catch(\Throwable){$report['errors']++;}
            }
        }
        $report['orphanedEvents']=0;$report['misownedEvents']=0;$report['ownershipChecked']=0;
        if($report['plants']<$limit){try{
            $lastPlant='';$lastEvent='';
            do{
                $read=new StatisticsRead($this->db);
                $rows=$read->snapshot(fn()=>$read->select('',"e.plant_id,e.id,e.user_id,p.id parent_id,p.user_id parent_owner FROM (SELECT plant_id,id,user_id FROM care_events FORCE INDEX(PRIMARY) WHERE plant_id>? OR (plant_id=? AND id>?) ORDER BY plant_id,id LIMIT 500) e LEFT JOIN plants p ON p.id=e.plant_id ORDER BY e.plant_id,e.id",[$lastPlant,$lastPlant,$lastEvent]));
                foreach($rows as $e){$lastPlant=$e['plant_id'];$lastEvent=$e['id'];if($plant!==null&&$plant!==$e['plant_id'])continue;if($owner!==null&&$owner!==$e['user_id']&&$owner!==$e['parent_owner'])continue;$report['ownershipChecked']++;if($e['parent_id']===null)$report['orphanedEvents']++;elseif($e['user_id']!==$e['parent_owner'])$report['misownedEvents']++;}
            }while(count($rows)===500);
            $report['events']+=$report['orphanedEvents'];
            if($report['orphanedEvents']||$report['misownedEvents']){$report['categories']['archive_ownership']=$report['orphanedEvents']+$report['misownedEvents'];$report['analysisRequired']++;}
        }catch(\Throwable){$report['errors']++;}}
        $report['categories']=(object)$report['categories'];$report['remaining']=$report['divergent']-$report['repaired']+(($report['orphanedEvents']||$report['misownedEvents'])?1:0);$report['limitReached']=$report['plants']>=$limit;return $report;
    }
}
