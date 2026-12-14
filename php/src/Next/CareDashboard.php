<?php
declare(strict_types=1);
namespace Ficus\Next;
final class CareDashboard
{
    public function __construct(private AuthRepository $db,private ?\Closure $clock=null) {}
    public function get(string $owner,array $query):array
    {
        PlantFields::keys($query,['mode','filter','search','limit','offset']);
        foreach($query as $v)if(!is_string($v)||strlen($v)>1020)throw new HttpError(422,'invalid_query');
        $mode=$query['mode']??'attention';$filter=$query['filter']??'';$search=mb_strtolower(trim($query['search']??''));
        if(!in_array($mode,['attention','all','upcoming'],true)||!in_array($filter,['','overdue','today','upcoming','wateredToday'],true))throw new HttpError(422,'invalid_filter');
        foreach(['limit','offset']as $k)if(isset($query[$k])&&!ctype_digit($query[$k]))throw new HttpError(422,'invalid_page');
        $limit=(int)($query['limit']??50);$offset=(int)($query['offset']??0);if($limit<1||$limit>100||$offset<0||$offset>100000)throw new HttpError(422,'invalid_page');
        $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');$now=($this->clock?($this->clock)():new \DateTimeImmutable())->setTimezone($zone);
        // SQL Russian collation establishes the tie order before stable PHP sorting.
        $rows=$this->db->execute("SELECT id,name,hidden,care_state,watering_settings,watering_check_override,revision,care_history_revision,photo_thumb_key,photo_key,external_photo_url,photo_generation FROM plants WHERE publication_state='published' AND user_id=? AND deleted_at IS NULL AND sold_at IS NULL AND is_wishlisted=0 ORDER BY name COLLATE utf8mb4_ru_0900_ai_ci,id",[$owner])->fetchAll();
        $groups=['overdue'=>[],'today'=>[],'upcoming'=>[],'unplanned'=>[]];$counts=['overdue'=>0,'today'=>0,'upcoming'=>0,'wateredToday'=>0,'attention'=>0,'total'=>0];
        foreach($rows as $p){
            $care=json_decode($p['care_state'],true);$log=$care['wateringLog']??[];$today=false;$past=[];
            foreach($log as $v){if(!ReadOnlyForecast::validWater($v))continue;try{$date=new \DateTimeImmutable($v,$zone);}catch(\Throwable){continue;}
                if($date<=$now)$past[]=$v;if(($date<=$now||strlen($v)===10)&&$date->setTimezone($zone)->format('Y-m-d')===$now->format('Y-m-d'))$today=true;
            }
            if($today)$counts['wateredToday']++;if($p['hidden'])continue;
            sort($past,SORT_STRING);$cycle=$past?end($past):null;$settings=json_decode($p['watering_settings']??'null',true);$override=json_decode($p['watering_check_override']??'null',true);
            $forecast=ReadOnlyForecast::calculate([...$care,'wateringSettings'=>$settings,'wateringCheckOverride'=>$override],$now,true);$days=$forecast['daysUntilCheck'];
            $group=$days===null?'unplanned':($days<0?'overdue':($days===0?'today':'upcoming'));
            $counts['total']++;if($group==='overdue'||$group==='today')$counts[$group]++;if($days!==null&&$days>0&&$days<=7)$counts['upcoming']++;
            $groups[$group][]=['id'=>$p['id'],'name'=>$p['name'],'photoThumbKey'=>$p['photo_thumb_key'],'photoKey'=>$p['photo_key'],'photo'=>$p['external_photo_url'],'photoGeneration'=>(int)$p['photo_generation'],'wateringLog'=>$log,'fertilizingLog'=>$care['fertilizingLog']??[],'soilCheckLog'=>$care['soilCheckLog']??[],'wateringAt'=>$cycle,'wateringSettings'=>$settings,'wateringCheckOverride'=>$override,'revision'=>(int)$p['revision'],'careHistoryRevision'=>(int)$p['care_history_revision'],'forecast'=>$forecast,'nextCheck'=>$days===null?null:$now->modify(($days>=0?'+':'').$days.' days')->format('Y-m-d'),'actions'=>['water'=>true,'fertilize'=>true,'check'=>ReadOnlyForecast::settings($settings)['mode']!=='off','bulkPostpone'=>$days!==null],'wateredToday'=>$today];
        }
        $counts['attention']=$counts['overdue']+$counts['today'];$keys=$mode==='all'?array_keys($groups):($mode==='upcoming'?['upcoming']:['overdue','today']);$visible=[];$groupCounts=[];
        foreach($groups as $g=>&$items)usort($items,static fn($a,$b)=>($a['forecast']['daysUntilCheck']??PHP_INT_MAX)<=>($b['forecast']['daysUntilCheck']??PHP_INT_MAX));unset($items);
        foreach($keys as $g){$selected=array_values(array_filter($groups[$g],static fn($p)=>($search===''||str_contains(mb_strtolower($p['name']),$search))&&match($filter){'overdue','today'=>$g===$filter,'upcoming'=>$p['forecast']['daysUntilCheck']!==null&&$p['forecast']['daysUntilCheck']>0&&$p['forecast']['daysUntilCheck']<=7,'wateredToday'=>$p['wateredToday'],default=>true}));$groupCounts[$g]=count($selected);foreach($selected as $p)$visible[]=['group'=>$g,...$p];}
        return ['counts'=>$counts,'groups'=>$groupCounts,'total'=>count($visible),'items'=>CareCardFields::withReferences($this->db->pdo,$owner,array_slice($visible,$offset,$limit)),'timezone'=>$zone->getName(),'asOf'=>$now->format(DATE_ATOM)];
    }
}
