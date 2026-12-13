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
            $historyIncomplete=(int)$this->read->select('',"COALESCE(SUM(p.care_history_version IS NULL OR p.care_history_version<>1),0) n FROM plants p WHERE $parentWhere",$parentArgs)[0]['n'];
            $base="WITH valid AS (SELECT e.plant_id,e.id,e.type,e.source_at,e.event_day,e.at_kind,e.occurred_at,e.payload FROM care_events e JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE $where AND e.event_day<?), selected AS (SELECT * FROM valid WHERE event_day>=?)";
            $params=[...$args,$to,$from];
            $row=$this->read->select($base,"MIN(event_day) first_day,COUNT(*) total,COUNT(DISTINCT plant_id) unique_plants,COALESCE(SUM(type='watering'),0) watering,COALESCE(SUM(type='fertilizing'),0) fertilizing,COALESCE(SUM(type='soilCheck'),0) soilCheck,COALESCE(SUM(type='checkPostponed'),0) checkPostponed,COALESCE(SUM(type='soilCheck' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.condition'))='ready'),0) ready,COALESCE(SUM(type='soilCheck' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.condition'))='slightlyMoist'),0) slightlyMoist,COALESCE(SUM(type='soilCheck' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.condition'))='wet'),0) wet FROM selected",$params)[0];
            if($this->afterCounts)($this->afterCounts)(); // Test-only connection hook; never exposed through HTTP.
            $counts=[];foreach(CareRead::TYPES as $t)$counts[$t]=(int)$row[$t];$conditions=[];foreach(['ready','slightlyMoist','wet']as $c)$conditions[$c]=(int)$row[$c];
            $activityFrom=$from==='1000-01-01'?($row['first_day']??$to):$from;
            $span=(new \DateTimeImmutable($activityFrom))->diff(new \DateTimeImmutable($to))->days;
            $bucket=$span<=$this->read->points?'day':($span/28<=$this->read->points?'month':'year');
            $expr=match($bucket){'day'=>'event_day','month'=>"DATE_FORMAT(event_day,'%Y-%m')",default=>"DATE_FORMAT(event_day,'%Y')"};
            $activity=$this->read->bounded($base,"$expr bucket, SUM(type='watering') watering,SUM(type='fertilizing') fertilizing,SUM(type='soilCheck') soilCheck,SUM(type='checkPostponed') checkPostponed FROM selected GROUP BY bucket ORDER BY bucket",$params);
            $days=[];foreach($activity as &$r){foreach(CareRead::TYPES as $t)$r[$t]=(int)$r[$t];if($bucket==='day')$days[$r['bucket']]=array_intersect_key($r,$counts);}unset($r);
            $intervals=$base.", lagged AS (SELECT *,LAG(event_day) OVER(PARTITION BY plant_id ORDER BY event_day,at_kind,occurred_at,id) previous_day FROM valid WHERE type='watering'), gaps AS (SELECT *,DATEDIFF(event_day,previous_day) gap_days FROM lagged WHERE event_day>=? AND previous_day<event_day), ranked AS (SELECT gap_days,ROW_NUMBER() OVER(ORDER BY gap_days) rn,COUNT(*) OVER() n FROM gaps)";
            $ip=[...$params,$from];$summary=$this->read->select($intervals,'COUNT(*) n,SUM(gap_days) total_days,MIN(gap_days) minimum,MAX(gap_days) maximum,AVG(IF(rn IN (FLOOR((n+1)/2),FLOOR((n+2)/2)),gap_days,NULL)) median FROM ranked',$ip)[0];
            $number=static fn($v)=>$v===null?null:(float)$v;
            $months=$this->read->bounded($intervals,"DATE_FORMAT(event_day,'%Y-%m') month,SUM(gap_days) total_days,COUNT(*) n FROM gaps GROUP BY month ORDER BY month",$ip);foreach($months as &$m){$m['average']=(float)$m['total_days']/(int)$m['n'];unset($m['total_days'],$m['n']);}unset($m);
            $complete=(int)$summary['n']<=$this->read->points;
            $points=$complete?$this->read->bounded($intervals,'source_at at,gap_days days FROM gaps ORDER BY event_day,at_kind,occurred_at,plant_id,id',$ip):[];
            foreach($points as &$point)$point['days']=(int)$point['days'];unset($point);
            // Dense long-period charts use monthly averages; overall median/mean above
            // always come from all individual intervals, never averages of averages.
            $chart=$complete?array_map(static fn($v)=>['label'=>$v['at'],'value'=>$v['days']],$points):array_map(static fn($v)=>['label'=>$v['month'],'value'=>$v['average']],$months);
            return ['counts'=>$counts,'days'=>(object)$days,'conditions'=>$conditions,'uniquePlants'=>(int)$row['unique_plants'],'average'=>(int)$summary['n']>0?(float)$summary['total_days']/(int)$summary['n']:null,'median'=>$number($summary['median']),'min'=>$number($summary['minimum']),'max'=>$number($summary['maximum']),'intervals'=>$points,'intervalsComplete'=>$complete,'intervalChart'=>$chart,'intervalChartGrouping'=>$complete?'event':'month','months'=>$months,'activity'=>$activity,'activityGrouping'=>$bucket,'activityFrom'=>$activityFrom,'historyIncomplete'=>$historyIncomplete,'historyCoverageComplete'=>$historyIncomplete===0,'forecast'=>$forecast,'from'=>$from,'to'=>$to,'state'=>$state,'timezone'=>$zone->getName(),'calendar'=>'persisted-event-day'];
        });
    }
}
