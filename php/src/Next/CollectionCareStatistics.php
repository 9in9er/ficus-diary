<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Collection activity has no interval windows or reads before the requested period. */
final class CollectionCareStatistics
{
    public function __construct(private StatisticsRead $read) {}
    public function get(string $where,array $args,string $from,string $to):array
    {
        $rows=$this->read->bounded('',"e.event_day bucket,SUM(e.type='watering') watering,SUM(e.type='fertilizing') fertilizing FROM care_events e JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE $where AND e.type IN ('watering','fertilizing') AND e.event_day>=? AND e.event_day<? GROUP BY e.event_day ORDER BY e.event_day",[...$args,$from,$to]);
        $unique=$this->read->select('',"COUNT(DISTINCT e.plant_id) n FROM care_events e JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE $where AND e.type IN ('watering','fertilizing') AND e.event_day>=? AND e.event_day<?",[...$args,$from,$to])[0]['n'];
        $counts=['watering'=>0,'fertilizing'=>0];$days=[];
        foreach($rows as &$row){foreach($counts as $type=>$unused){$row[$type]=(int)$row[$type];$counts[$type]+=$row[$type];}$days[$row['bucket']]=array_intersect_key($row,$counts);}unset($row);
        return ['counts'=>$counts,'uniquePlants'=>(int)$unique,'days'=>(object)$days,'activity'=>$rows,'activityGrouping'=>'day','activityFrom'=>$from];
    }
}
