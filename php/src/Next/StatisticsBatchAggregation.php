<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Disjoint parent batches bound window working sets. Histograms merge exactly. */
final class StatisticsBatchAggregation
{
    public function __construct(private StatisticsRead $read) {}
    public function get(string $where,array $args,string $from,string $to,array $ids):array
    {
        $first=$this->read->select('',"MIN(e.event_day) first_day FROM care_events e FORCE INDEX (care_owner_read) STRAIGHT_JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE $where AND e.event_day>=? AND e.event_day<?",[...$args,$from,$to])[0]['first_day'];
        $activityFrom=$from==='1000-01-01'?($first??$to):$from;$span=(new \DateTimeImmutable($activityFrom))->diff(new \DateTimeImmutable($to))->days;$bucket=$span<=$this->read->points?'day':($span/28<=$this->read->points?'month':'year');
        $counts=array_fill_keys(CareRead::TYPES,0);$conditions=array_fill_keys(['ready','slightlyMoist','wet'],0);$unique=0;$hist=[];$months=[];$activity=[];$points=[];$n=0;
        foreach(array_chunk($ids,100)as $batch){
            $marks=implode(',',array_fill(0,count($batch),'?'));
            $part=(new StatisticsAggregation($this->read))->get($where." AND e.plant_id IN ($marks)",[...$args,...$batch],$from,$to,true,$n<=$this->read->points,$bucket,$activityFrom);
            foreach($counts as $type=>$unused)$counts[$type]+=$part['counts'][$type];foreach($conditions as $c=>$unused)$conditions[$c]+=$part['conditions'][$c];$unique+=$part['uniquePlants'];
            foreach($part['_frequency']as $row){$d=(int)$row['days'];$hist[$d]=($hist[$d]??0)+(int)$row['n'];$n+=(int)$row['n'];}
            foreach($part['_monthly']as $row){$month=$row['month'];$months[$month]??=['sum'=>0,'n'=>0];$months[$month]['sum']+=(int)$row['total_days'];$months[$month]['n']+=(int)$row['n'];}
            foreach($part['activity']as $row){$b=$row['bucket'];$activity[$b]??=array_fill_keys(CareRead::TYPES,0);foreach(CareRead::TYPES as $t)$activity[$b][$t]+=$row[$t];}
            if($n<=$this->read->points)$points=[...$points,...$part['_points']];else $points=[];
            if(count($activity)>$this->read->points||count($months)>$this->read->points||count($hist)>100000)throw new HttpError(503,'statistics_response_budget');
        }
        ksort($hist,SORT_NUMERIC);$sum=0;$cum=0;$lo=null;$hi=null;$lower=intdiv($n+1,2);$upper=intdiv($n+2,2);
        foreach($hist as $d=>$frequency){$sum+=$d*$frequency;$cum+=$frequency;if($lo===null&&$cum>=$lower)$lo=$d;if($hi===null&&$cum>=$upper)$hi=$d;}
        ksort($months,SORT_STRING);$monthRows=[];foreach($months as $month=>$r)$monthRows[]=['month'=>$month,'average'=>$r['sum']/$r['n']];
        ksort($activity,SORT_STRING);$days=[];$activityRows=[];foreach($activity as $b=>$r){if($bucket==='day')$days[$b]=$r;$activityRows[]=['bucket'=>$b,...$r];}
        usort($points,static function($a,$b){foreach($a['sort']as $i=>$v){$c=strcmp((string)$v,(string)$b['sort'][$i]);if($c)return $c;}return 0;});foreach($points as &$point)unset($point['sort']);unset($point);
        $complete=$n<=$this->read->points;$chart=$complete?array_map(static fn($v)=>['label'=>$v['at'],'value'=>$v['days']],$points):array_map(static fn($v)=>['label'=>$v['month'],'value'=>$v['average']],$monthRows);
        return ['counts'=>$counts,'days'=>(object)$days,'conditions'=>$conditions,'uniquePlants'=>$unique,'average'=>$n?$sum/$n:null,'median'=>$n?($lo+$hi)/2:null,'min'=>$n?(float)array_key_first($hist):null,'max'=>$n?(float)array_key_last($hist):null,'intervals'=>$points,'intervalsComplete'=>$complete,'intervalChart'=>$chart,'intervalChartGrouping'=>$complete?'event':'month','months'=>$monthRows,'activity'=>$activityRows,'activityGrouping'=>$bucket,'activityFrom'=>$activityFrom];
    }
}
