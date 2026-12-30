<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Archive mutations share the existing owner lock, session fence and durable receipts. */
final class CareService
{
    public function __construct(private AuthRepository $db, private PlantRepository $plants, private DomainMutations $mutations, private ?\Closure $clock=null) {}

    public function mutate(string $sid,string $route,string $key,string $plant,array $input,?int $revision):array
    {
        PlantFields::keys($input,['kind','at','wateringAt','condition','days','water','eventId','eventRevision']);
        return $this->mutations->run($sid,$route,$key,$input,$revision,function(string $owner)use($plant,$input,$revision):array{
            return $this->apply($owner,$plant,$input,$revision);
        });
    }

    /** Internal transaction participant, also used by atomic five-plant groups. */
    public function apply(string $owner,string $plant,array $input,?int $revision):array
    {
            if(!$this->db->pdo->inTransaction())throw new \LogicException('Care write requires transaction');
            $p=$this->plants->get($owner,Validation::id($plant),true);
            if(!$p)throw new HttpError(404,'not_found');
            if($revision===null||(int)$p['revision']!==$revision)throw new HttpError(409,'revision_conflict');
            if($p['deleted_at']!==null||$p['sold_at']!==null||$p['is_wishlisted'])throw new HttpError(409,'care_unavailable');
            if((int)$p['care_history_version']>1)throw new HttpError(409,'care_history_version_mismatch');
            $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');
            $now=$this->clock?($this->clock)()->setTimezone($zone):new \DateTimeImmutable('now',$zone);
            $state=json_decode($p['care_state'],true,512,JSON_THROW_ON_ERROR);
            $override=$p['watering_check_override']===null?null:json_decode($p['watering_check_override'],true,512,JSON_THROW_ON_ERROR);
            // Unimported operative history must never silently disappear during a write.
            if((int)$p['care_history_version']!==1&&array_filter($state))throw new HttpError(409,'care_archive_required');
            $kind=$input['kind']??null;$eventIds=[];
            $events=new EventRepository($this->db->pdo);
            if($kind==='delete'){
                if(!is_string($input['eventId']??null)||!is_int($input['eventRevision']??null))throw new HttpError(422,'invalid_event');
                $e=$this->db->execute('SELECT * FROM care_events WHERE user_id=? AND plant_id=? AND id=?',[$owner,$plant,$input['eventId']])->fetch();
                if(!$e)throw new HttpError(404,'not_found');
                if($e['type']==='checkPostponed')throw new HttpError(422,'invalid_event');
                if($e['type']==='soilCheck'&&ReadOnlyForecast::settings(json_decode($p['watering_settings']??'null',true))['mode']==='off')throw new HttpError(409,'care_unavailable');
                $events->tombstone($owner,$plant,$e['id'],$input['eventRevision']);
                if($override&&(($e['type']==='watering'&&$override['wateringAt']===$e['source_at'])||($e['type']==='soilCheck'&&$override['reason']==='soilCheck'&&$override['createdAt']===$e['source_at'])))$override=null;
                $eventIds[]=$e['id'];
            }else{
                if(!in_array($kind,['water','fertilize','waterAndFertilize','fertilizeWatering','check','postpone'],true))throw new HttpError(422,'invalid_care_action');
                if($kind==='fertilizeWatering'){
                    $watering=$input['wateringAt']??null;
                    if(!ReadOnlyForecast::validWater($watering)||isset($input['at']))throw new HttpError(422,'invalid_event');
                    $local=(new \DateTimeImmutable($watering,$zone))->setTimezone($zone);
                    if($local>$now||$local->format('Y-m-d')!==$now->format('Y-m-d')||
                        !in_array($watering,$state['wateringLog']??[],true)||
                        !$this->db->execute("SELECT id FROM care_events WHERE user_id=? AND plant_id=? AND type='watering' AND source_at=? AND deleted=0",[$owner,$plant,$watering])->fetchColumn())
                        throw new HttpError(409,'watering_cycle_conflict');
                    $input['at']=$watering;
                }
                $at=$input['at']??$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
                if(!is_string($at))throw new HttpError(422,'invalid_date');
                if(strlen($at)===10)Validation::day($at);else{Validation::instant($at);if(!preg_match('/\.\d{3}Z$/D',$at))throw new HttpError(422,'invalid_timestamp');}
                $when=new \DateTimeImmutable($at,$zone);
                if($when>$now)throw new HttpError(422,'future_event');
                $type=match($kind){'water'=>'watering','fertilize','waterAndFertilize','fertilizeWatering'=>'fertilizing','check'=>'soilCheck','postpone'=>'checkPostponed'};
                $payload=[];
                if(in_array($kind,['check','postpone'],true)){
                    if(strlen($at)===10||ReadOnlyForecast::settings(json_decode($p['watering_settings']??'null',true))['mode']==='off')throw new HttpError(409,'care_unavailable');
                    $cycle=ReadOnlyForecast::cycle($state['wateringLog']??[],$now);
                    if(!array_key_exists('wateringAt',$input)||$input['wateringAt']!==$cycle)throw new HttpError(409,'watering_cycle_conflict');
                    if($cycle!==null&&$when<new \DateTimeImmutable($cycle,$zone))throw new HttpError(409,'watering_cycle_conflict');
                    $condition=$input['condition']??null;$water=$input['water']??false;
                    if(!is_bool($water)||($kind==='check'&&!in_array($condition,['ready','slightlyMoist','wet'],true))||($water&&($kind!=='check'||$condition!=='ready')))throw new HttpError(422,'invalid_soil_action');
                    $days=$kind==='check'&&$condition==='ready'?0:($input['days']??null);
                    if($days!==0&&!in_array($days,[1,2,3,5],true))throw new HttpError(422,'invalid_delay');
                    $payload=['wateringAt'=>$cycle];
                    if($kind==='check')$payload['condition']=$condition;
                    $override=$water?null:['until'=>$when->setTimezone($zone)->modify('+'.$days.' days')->format('Y-m-d'),'wateringAt'=>$cycle,'reason'=>$kind==='check'?'soilCheck':'postponed','createdAt'=>$at];
                    if($kind==='postpone')$payload['until']=$override['until'];
                    if($water)$eventIds[]=$this->append($events,$owner,$plant,'watering',$at,[],$zone);
                }
                if($kind==='waterAndFertilize'){
                    $eventIds[]=$this->append($events,$owner,$plant,'watering',$at,[],$zone);
                }
                $eventIds[]=$this->append($events,$owner,$plant,$type,$at,$payload,$zone);
                if($kind==='water'||$kind==='waterAndFertilize')$override=null;
            }
            $projection=$this->projection($owner,$plant);
            $this->db->execute('UPDATE plants SET care_state=?,watering_check_override=?,care_history_version=1,care_history_revision=care_history_revision+1,revision=revision+1 WHERE user_id=? AND id=?',[Validation::json($projection),$override===null?null:Validation::json($override),$owner,$plant]);
            return ['status'=>200,'data'=>['id'=>$plant,'revision'=>$revision+1,'careHistoryRevision'=>(int)$p['care_history_revision']+1,'eventIds'=>$eventIds]];
    }

    private function append(EventRepository $events,string $owner,string $plant,string $type,string $at,array $payload,\DateTimeZone $zone):string
    {
        $id=$type.'_'.preg_replace('/[^0-9]/','',$at);
        if($this->db->execute('SELECT id FROM care_retired_events WHERE user_id=? AND plant_id=? AND id=?',[$owner,$plant,$id])->fetchColumn())throw new HttpError(409,'event_exists');
        // A tombstone is also a receipt. Do not resurrect it with another request key.
        if($this->db->execute('SELECT id FROM care_events WHERE user_id=? AND plant_id=? AND id=?',[$owner,$plant,$id])->fetchColumn())throw new HttpError(409,'event_exists');
        $events->create($owner,$plant,$id,$type,$at,$payload);
        $day=(new \DateTimeImmutable($at,$zone))->setTimezone($zone)->format('Y-m-d');
        $this->db->execute('UPDATE care_events SET event_day=? WHERE user_id=? AND plant_id=? AND id=?',[$day,$owner,$plant,$id]);
        return $id;
    }

    public function projection(string $owner,string $plant):array
    {
        return (new CareProjection($this->db))->build($owner,$plant);
    }
}
