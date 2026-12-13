<?php
declare(strict_types=1);
namespace Ficus\Next;

final class CareStatistics
{
    public function __construct(private AuthRepository $db,private StatisticsRead $read,private ?\Closure $clock=null,private ?\Closure $afterCounts=null) {}
    public function get(string $owner,array $query):array
    {
        PlantFields::keys($query,['plantId','state','type','period','from','to']);
        [$where,$args,$state]=CareRead::scope($query,$owner,isset($query['plantId'])?'all':'visible');
        return $this->read->snapshot(function()use($owner,$query,$where,$args,$state):array{
            CareRead::plant($this->db,$owner,$query['plantId']??null);
            $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');
            $now=($this->clock?($this->clock)():new \DateTimeImmutable())->setTimezone($zone);[$from,$to]=CareRead::bounds($query,$now,isset($query['plantId'])?90:30);
            $forecast=null;
            if(isset($query['plantId'])){
                $parent=$this->read->select('','care_state,watering_settings,watering_check_override FROM plants WHERE user_id=? AND id=?',[$owner,$query['plantId']])[0];
                $forecast=ReadOnlyForecast::calculate([...json_decode($parent['care_state'],true),'wateringSettings'=>json_decode($parent['watering_settings']??'null',true),'wateringCheckOverride'=>json_decode($parent['watering_check_override']??'null',true)],$now,true);
            }
            $parentWhere='p.user_id=? AND '.CareRead::state($state);$parentArgs=[$owner];if(isset($query['plantId'])){$parentWhere.=' AND p.id=?';$parentArgs[]=$query['plantId'];}
            $parents=$this->read->select('',"COUNT(*) total,COALESCE(SUM(p.care_history_version IS NULL OR p.care_history_version<>1),0) n FROM plants p WHERE $parentWhere",$parentArgs)[0];$historyIncomplete=(int)$parents['n'];
            if((int)$parents['total']>100){$ids=array_column($this->read->select('',"p.id FROM plants p WHERE $parentWhere ORDER BY p.id",$parentArgs),'id');$aggregate=(new StatisticsBatchAggregation($this->read))->get($where,$args,$from,$to,$ids);}else $aggregate=(new StatisticsAggregation($this->read))->get($where,$args,$from,$to);
            if($this->afterCounts)($this->afterCounts)();
            return [...$aggregate,'historyIncomplete'=>$historyIncomplete,'historyCoverageComplete'=>$historyIncomplete===0,'forecast'=>$forecast,'from'=>$from,'to'=>$to,'state'=>$state,'timezone'=>$zone->getName(),'calendar'=>'persisted-event-day'];
        });
    }
}
