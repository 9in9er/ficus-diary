<?php
declare(strict_types=1);
namespace Ficus\Next;

final class BulkCare
{
    public function __construct(private AuthRepository $db,private PlantRepository $plants,private DomainMutations $mutations,private CareService $care) {}
    public function run(string $sid,array $input):array
    {
        PlantFields::keys($input,['operationId','ids','kind','at','days','cycles','maxGroups']);
        $budget=$input['maxGroups']??200;if(!is_int($budget)||$budget<1||$budget>200)throw new HttpError(422,'invalid_group_budget');unset($input['maxGroups']);$processed=0;
        $key=$input['operationId']??null;$ids=$input['ids']??null;
        if(!is_string($key)||!preg_match('/^[A-Za-z0-9._:-]{16,128}$/D',$key)||!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>1000)throw new HttpError(422,'invalid_bulk');
        foreach($ids as $id){if(!is_string($id))throw new HttpError(422,'invalid_id');Validation::id($id);}
        if(!in_array($input['kind']??null,['water','postpone'],true)||!is_string($input['at']??null))throw new HttpError(422,'invalid_bulk');
        Validation::instant($input['at']);if(!preg_match('/\.\d{3}Z$/D',$input['at'])||new \DateTimeImmutable($input['at'])>new \DateTimeImmutable())throw new HttpError(422,'invalid_date');
        if($input['kind']==='postpone'&&!in_array($input['days']??null,[1,2,3,5],true))throw new HttpError(422,'invalid_delay');
        $cycles=$input['cycles']??[];if(!is_array($cycles))throw new HttpError(422,'invalid_cycles');
        foreach($cycles as $id=>$cycle)if(!in_array($id,$ids,true)||($cycle!==null&&!is_string($cycle)))throw new HttpError(422,'invalid_cycles');
        $ids=array_values(array_unique($ids));$groups=array_chunk($ids,5);
        $start=$this->mutations->run($sid,'care-bulk-start',$key,$input,null,function($owner)use($groups):array{
            // Only 16 recent unfinished operations per owner. Expired manifests and
            // receipts stay durable; expiration releases capacity, never replay safety.
            $open=$this->db->execute('SELECT COUNT(*) FROM domain_operations a WHERE a.user_id=? AND a.route_hash=? AND a.created_at>UTC_TIMESTAMP()-INTERVAL 7 DAY AND NOT EXISTS (SELECT 1 FROM domain_operations b WHERE b.user_id=a.user_id AND b.route_hash=? AND b.request_key=a.request_key)',[$owner,hash('sha256','care-bulk-start',true),hash('sha256','care-bulk-complete',true)])->fetchColumn();
            if((int)$open>=16)throw new HttpError(429,'bulk_capacity');
            return ['data'=>['groups'=>count($groups),'expiresAt'=>(new \DateTimeImmutable('+7 days',new \DateTimeZone('UTC')))->format(DATE_ATOM)]];
        });
        $result=['succeeded'=>[],'skipped'=>[],'failed'=>[],'groups'=>[],'complete'=>false];
        foreach($groups as $index=>$group){
            try{
                $fresh=false;
                $reply=$this->mutations->run($sid,'care-bulk-group/'.$index,$key,$input,null,function($owner)use($group,$input,$cycles,$start,&$fresh):array{
                    $fresh=true;
                    if(new \DateTimeImmutable($start['data']['expiresAt'])<new \DateTimeImmutable())throw new HttpError(410,'bulk_expired');
                    $ordered=$group;sort($ordered,SORT_STRING);$locked=[];foreach($ordered as $id)$locked[$id]=$this->plants->get($owner,$id,true);
                    $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');$at=new \DateTimeImmutable($input['at']);$out=['succeeded'=>[],'skipped'=>[]];
                    foreach($group as $id){
                        $p=$locked[$id];$reason=null;
                        if(!$p){$out['skipped'][]=['id'=>$id,'reason'=>'unavailable'];continue;}
                        if((int)$p['care_history_version']>1)throw new HttpError(409,'care_history_version_mismatch');
                        $state=json_decode($p['care_state'],true);$override=json_decode($p['watering_check_override']??'null',true);$log=$state['wateringLog']??[];
                        $type=$input['kind']==='water'?'watering':'checkPostponed';$event=$type.'_'.preg_replace('/[^0-9]/','',$input['at']);
                        if($this->db->execute('SELECT id FROM care_events WHERE user_id=? AND plant_id=? AND id=?',[$owner,$id,$event])->fetchColumn()){$out['succeeded'][]=$id;continue;}
                        if($p['deleted_at']||$p['sold_at']||$p['is_wishlisted']||$p['hidden'])$reason='unavailable';
                        elseif(array_filter($log,static fn($v)=>ReadOnlyForecast::validWater($v)&&new \DateTimeImmutable($v,$zone)>$at)||($override&&isset($override['createdAt'])&&ReadOnlyForecast::validWater($override['createdAt'])&&new \DateTimeImmutable($override['createdAt'])>$at))$reason='changed';
                        $cycle=ReadOnlyForecast::cycle($log,$at->setTimezone($zone));
                        if(!$reason&&array_key_exists($id,$cycles)&&$cycles[$id]!==$cycle)$reason='changed';
                        if(!$reason&&$input['kind']==='postpone'){
                            $forecast=ReadOnlyForecast::calculate(['wateringLog'=>$log,'soilCheckLog'=>$state['soilCheckLog']??[],'wateringSettings'=>json_decode($p['watering_settings']??'null',true),'wateringCheckOverride'=>$override],$at->setTimezone($zone));
                            if($forecast['daysUntilCheck']===null)$reason='unsupported';elseif($forecast['daysUntilCheck']>$input['days'])$reason='later';
                        }
                        if($reason){$out['skipped'][]=['id'=>$id,'reason'=>$reason];continue;}
                        $command=['kind'=>$input['kind'],'at'=>$input['at']];if($input['kind']==='postpone')$command+=['days'=>$input['days'],'wateringAt'=>$cycle];
                        $this->care->apply($owner,$id,$command,(int)$p['revision']);$out['succeeded'][]=$id;
                    }
                    return ['data'=>$out];
                });
                foreach(['succeeded','skipped']as $field)$result[$field]=[...$result[$field],...$reply['data'][$field]];
                $result['groups'][]=['index'=>$index,...$reply['data']];
                if($fresh&&++$processed>=$budget&&$index<count($groups)-1){$result['pending']=array_merge(...array_slice($groups,$index+1));return ['data'=>$result];}
            }catch(\Throwable $e){$result['failed']=array_merge(...array_slice($groups,$index));$result['error']=$e instanceof HttpError?$e->errorCode:'service_unavailable';return ['data'=>$result];}
        }
        $this->mutations->run($sid,'care-bulk-complete',$key,$input,null,static fn()=>['data'=>['complete'=>true]]);
        $result['complete']=true;return ['data'=>$result];
    }
}
