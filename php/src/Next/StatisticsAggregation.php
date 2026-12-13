<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Materialize the validated population and LAG once for all output series. */
final class StatisticsAggregation
{
    public function __construct(private StatisticsRead $read) {}
    public function get(string $where,array $args,string $from,string $to,bool $distribution=false,bool $emitPoints=true,?string $bucketOverride=null,?string $activityFromOverride=null):array
    {
        $limit=$this->read->points+1;
        $index=str_contains($where,'e.plant_id IN')?' FORCE INDEX (care_plant_archive)':(str_contains($where,'e.plant_id=?')?'':' FORCE INDEX (care_owner_read)');
        $emit=$emitPoints?'1=1':'0=1';
        $span="DATEDIFF((SELECT to_day FROM bounds),IF((SELECT from_day FROM bounds)='1000-01-01',COALESCE((SELECT first_day FROM calendar),(SELECT to_day FROM bounds)),(SELECT from_day FROM bounds)))";
        $format="IF($span<=(SELECT point_limit FROM bounds),'%Y-%m-%d',IF($span/28<=(SELECT point_limit FROM bounds),'%Y-%m','%Y'))";
        $prefix="WITH bounds AS (SELECT ? from_day,? to_day,? point_limit,? owner_id), valid AS (
            SELECT e.plant_id,e.id,e.type,e.source_at,e.event_day,e.at_kind,e.occurred_at,e.soil_condition condition_value
            FROM care_events e$index STRAIGHT_JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE $where AND e.event_day<(SELECT to_day FROM bounds)
        ), selected AS (SELECT * FROM valid WHERE event_day>=(SELECT from_day FROM bounds)), calendar AS (
            SELECT MIN(event_day) first_day,COUNT(DISTINCT plant_id) unique_plants FROM selected
        ), water_days AS (SELECT DISTINCT plant_id,event_day FROM valid WHERE type='watering'),
        lagged AS (SELECT plant_id,event_day,LAG(event_day) OVER(PARTITION BY plant_id ORDER BY event_day) previous_day FROM water_days),
        gaps AS (SELECT *,DATEDIFF(event_day,previous_day) gap_days FROM lagged WHERE event_day>=(SELECT from_day FROM bounds) AND previous_day<event_day),
        frequencies AS (SELECT gap_days,COUNT(*) frequency FROM gaps GROUP BY gap_days),
        ranked AS (SELECT gap_days,frequency,SUM(frequency) OVER(ORDER BY gap_days ROWS UNBOUNDED PRECEDING) cumulative,SUM(frequency) OVER() n FROM frequencies),
        activity AS (SELECT DATE_FORMAT(event_day,$format) bucket,SUM(type='watering') watering,SUM(type='fertilizing') fertilizing,SUM(type='soilCheck') soilCheck,SUM(type='checkPostponed') checkPostponed,SUM(type='soilCheck' AND condition_value='ready') ready,SUM(type='soilCheck' AND condition_value='slightlyMoist') slightlyMoist,SUM(type='soilCheck' AND condition_value='wet') wet FROM selected GROUP BY bucket),
        monthly AS (SELECT DATE_FORMAT(event_day,'%Y-%m') month,SUM(gap_days) total_days,COUNT(*) n FROM gaps GROUP BY month),
        point_source AS (SELECT g.plant_id,g.event_day,g.gap_days,SUBSTRING_INDEX(MIN(CONCAT(IF(e.at_kind='date','0','1'),COALESCE(DATE_FORMAT(e.occurred_at,'%Y-%m-%d %H:%i:%s.%f'),''),'|',e.source_at)),'|',-1) source_at FROM gaps g JOIN care_events e FORCE INDEX (care_plant_archive) ON e.user_id=? AND e.plant_id=g.plant_id AND e.event_day=g.event_day AND e.deleted=0 AND e.source_valid=1 AND e.type='watering' WHERE $emit GROUP BY g.plant_id,g.event_day,g.gap_days LIMIT $limit)
        ";
        $select="'counts' kind,JSON_OBJECT('first_day',first_day,'uniquePlants',unique_plants) body FROM calendar
        UNION ALL SELECT 'summary',JSON_OBJECT('n',COALESCE(SUM(frequency),0),'total_days',SUM(gap_days*frequency),'minimum',MIN(gap_days),'maximum',MAX(gap_days),'median',IF(COUNT(*)=0,NULL,(SUM(IF(cumulative>=FLOOR((n+1)/2) AND cumulative-frequency<FLOOR((n+1)/2),gap_days,0))+SUM(IF(cumulative>=FLOOR((n+2)/2) AND cumulative-frequency<FLOOR((n+2)/2),gap_days,0)))/2)) FROM ranked
        UNION ALL SELECT 'month',body FROM (SELECT JSON_OBJECT('month',month,'total_days',total_days,'n',n) body FROM monthly ORDER BY month LIMIT $limit) month_output";
        if($distribution)$select.=" UNION ALL SELECT 'frequency',body FROM (SELECT JSON_OBJECT('days',gap_days,'n',frequency) body FROM frequencies LIMIT 100001) frequency_output";
        $parts=['activity'=>[],'month'=>[],'point'=>[],'frequency'=>[]];
        foreach($this->read->select($prefix,$select,[$from,$to,$this->read->points,$args[0],...$args,$args[0]])as $row){$value=json_decode($row['body'],true,512,JSON_THROW_ON_ERROR);if(isset($parts[$row['kind']])){$parts[$row['kind']][]=$value;if(count($parts[$row['kind']])>($row['kind']==='frequency'?100000:$this->read->points))throw new HttpError(503,'statistics_response_budget');}else $parts[$row['kind']]=$value;}
        if($emitPoints&&(int)$parts['summary']['n']<=$this->read->points){
            foreach($this->read->bounded($prefix,"JSON_OBJECT('at',source_at,'days',gap_days,'sort',JSON_ARRAY(event_day,IF(CHAR_LENGTH(source_at)=10,'0','1'),source_at,plant_id)) body FROM point_source",[$from,$to,$this->read->points,$args[0],...$args,$args[0]]) as $pointRow)$parts['point'][]=json_decode($pointRow['body'],true,512,JSON_THROW_ON_ERROR);
        }
        $row=$parts['counts'];$summary=$parts['summary'];$counts=array_fill_keys(CareRead::TYPES,0);$conditions=array_fill_keys(['ready','slightlyMoist','wet'],0);
        $activityFrom=$from==='1000-01-01'?($row['first_day']??$to):$from;$daysSpan=(new \DateTimeImmutable($activityFrom))->diff(new \DateTimeImmutable($to))->days;$bucket=$daysSpan<=$this->read->points?'day':($daysSpan/28<=$this->read->points?'month':'year');
        $bucket=$bucketOverride??$bucket;$activityFrom=$activityFromOverride??$activityFrom;
        $literal=match($bucket){'day'=>"'%Y-%m-%d'",'month'=>"'%Y-%m'",default=>"'%Y'"};
        $activityPrefix=str_replace($format,$literal,$prefix);
        if($bucket==='day')$activityPrefix=str_replace("DATE_FORMAT(event_day,'%Y-%m-%d')",'event_day',$activityPrefix);
        $activity=$this->read->bounded($activityPrefix,'bucket,watering,fertilizing,soilCheck,checkPostponed,ready,slightlyMoist,wet FROM activity ORDER BY bucket',[$from,$to,$this->read->points,$args[0],...$args,$args[0]]);
        usort($activity,static fn($a,$b)=>strcmp($a['bucket'],$b['bucket']));$days=[];foreach($activity as &$r){foreach(CareRead::TYPES as $t){$r[$t]=(int)$r[$t];$counts[$t]+=$r[$t];}foreach($conditions as $c=>$unused){$conditions[$c]+=(int)$r[$c];unset($r[$c]);}if($bucket==='day')$days[$r['bucket']]=array_intersect_key($r,$counts);}unset($r);
        $months=$parts['month'];usort($months,static fn($a,$b)=>strcmp($a['month'],$b['month']));foreach($months as &$m){$m=['month'=>$m['month'],'average'=>(float)$m['total_days']/(int)$m['n']];}unset($m);
        $points=$parts['point'];usort($points,static function($a,$b){foreach($a['sort']as $i=>$v){$c=strcmp((string)$v,(string)$b['sort'][$i]);if($c)return $c;}return 0;});foreach($points as &$point){unset($point['sort']);$point['days']=(int)$point['days'];}unset($point);
        $complete=(int)$summary['n']<=$this->read->points;$chart=$complete?array_map(static fn($v)=>['label'=>$v['at'],'value'=>$v['days']],$points):array_map(static fn($v)=>['label'=>$v['month'],'value'=>$v['average']],$months);$number=static fn($v)=>$v===null?null:(float)$v;
        return ['counts'=>$counts,'days'=>(object)$days,'conditions'=>$conditions,'uniquePlants'=>(int)$row['uniquePlants'],'average'=>(int)$summary['n']>0?(float)$summary['total_days']/(int)$summary['n']:null,'median'=>$number($summary['median']),'min'=>$number($summary['minimum']),'max'=>$number($summary['maximum']),'intervals'=>$points,'intervalsComplete'=>$complete,'intervalChart'=>$chart,'intervalChartGrouping'=>$complete?'event':'month','months'=>$months,'activity'=>$activity,'activityGrouping'=>$bucket,'activityFrom'=>$activityFrom]+($distribution?['_frequency'=>$parts['frequency'],'_monthly'=>$parts['month'],'_points'=>$parts['point']]:[]);
    }
}
