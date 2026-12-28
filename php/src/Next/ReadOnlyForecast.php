<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Read-only deadline projection for global sort/filter. No care writes/statistics. */
final class ReadOnlyForecast
{
    public static function settings(mixed $value):array
    {
        $raw=is_array($value)?$value:[];$fixed=$raw['fixedIntervalDays']??null;
        $valid=(is_int($fixed)||is_float($fixed))&&is_finite((float)$fixed)&&floor($fixed)==(float)$fixed&&$fixed>=1&&$fixed<=365;
        $mode=in_array($raw['mode']??null,['smart','fixed','off'],true)?$raw['mode']:'smart';if($mode==='fixed'&&!$valid)$mode='smart';
        return ['mode'=>$mode]+($valid?['fixedIntervalDays'=>(int)$fixed]:[]);
    }
    private static function parse(mixed $value,\DateTimeZone $zone):?\DateTimeImmutable
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}(?:$|T)/',$value))return null;
        try{Validation::day(substr($value,0,10));return (new \DateTimeImmutable($value,$zone))->setTimezone($zone);}catch(\Throwable){return null;}
    }
    private static function day(\DateTimeImmutable $date):int{return (int)((new \DateTimeImmutable($date->format('Y-m-d'),new \DateTimeZone('UTC')))->getTimestamp()/86400);}
    public static function validWater(mixed $value):bool
    {
        if(!is_string($value))return false;
        try{if(strlen($value)===10)return Validation::day($value)!==null;return preg_match('/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D',$value)===1&&(new \DateTimeImmutable($value))->format('Y-m-d\TH:i:s.v\Z')===$value;}catch(\Throwable){return false;}
    }
    public static function cycle(array $log,\DateTimeImmutable $now):?string
    {
        $past=array_values(array_filter($log,static fn($v)=>self::validWater($v)&&self::parse($v,$now->getTimezone())<=$now));sort($past,SORT_STRING);return $past?end($past):null;
    }
    private static function checks(mixed $raw):array
    {
        if(!is_array($raw))return [];
        return array_slice(array_values(array_filter($raw,static fn($c):bool=>is_array($c)&&count($c)===3&&isset($c['checkedAt'],$c['condition'])&&is_string($c['checkedAt'])&&strlen($c['checkedAt'])>10&&self::validWater($c['checkedAt'])&&array_key_exists('wateringAt',$c)&&($c['wateringAt']===null||self::validWater($c['wateringAt']))&&in_array($c['condition'],['ready','slightlyMoist','wet'],true))),-32);
    }
    private static function median(array $values):float
    {
        usort($values,static fn($a,$b)=>$a['value']<=>$b['value']);$half=array_sum(array_column($values,'weight'))/2;$sum=0;
        foreach($values as $i=>$v){$sum+=$v['weight'];if($sum>=$half)return $sum==$half&&isset($values[$i+1])?($v['value']+$values[$i+1]['value'])/2:(float)$v['value'];}
        return (float)$values[0]['value'];
    }
    public static function calculate(array $plant,\DateTimeImmutable $now,bool $details=false):array
    {
        $zone=$now->getTimezone();$log=$plant['wateringLog']??[];if(!is_array($log))$log=[];$entries=[];
        foreach($log as $raw){$date=self::parse($raw,$zone);if($date&&$date<=$now)$entries[]=$date;}
        usort($entries,static fn($a,$b)=>$a<=>$b);$unique=[];foreach($entries as $date)$unique[self::day($date)]=$date;
        $days=array_keys($unique);$last=$unique?end($unique):null;$intervals=[];
        for($i=1;$i<count($days);$i++)$intervals[]=$days[$i]-$days[$i-1];$intervals=array_slice($intervals,-7);
        $base=count($days)<4?null:max(1,(int)floor(self::median(array_map(static fn($v,$i)=>['value'=>$v,'weight'=>$i+1],$intervals,array_keys($intervals)))+.5));
        $settings=self::settings($plant['wateringSettings']??null);$mode=$settings['mode'];$fixed=$settings['fixedIntervalDays']??null;
        $meta=['count'=>count($days),'lastWatering'=>$last?$last->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'):null,'elapsedDays'=>$last?self::day($now)-self::day($last):null,'intervals'=>$mode==='smart'?$intervals:[],'minDays'=>$mode==='smart'&&$intervals?min($intervals):null,'maxDays'=>$mode==='smart'&&$intervals?max($intervals):null,'nextCheck'=>null,'progress'=>null,'mode'=>$mode];
        if($mode==='off')return ['state'=>'off','daysUntilCheck'=>null,'intervalDays'=>null]+($details?$meta:[]);
        $checks=self::checks($plant['soilCheckLog']??[]);$interval=$mode==='fixed'&&$last?$fixed:$base;
        if($mode==='smart'){
            $waterings=array_values(array_unique(array_filter($log,static fn($v)=>self::validWater($v)&&self::parse($v,$zone)<=$now)));
            usort($waterings,static fn($a,$b)=>self::parse($a,$zone)<=>self::parse($b,$zone));$observations=[];
            for($i=0;$i<count($waterings)-1;$i++){
                $start=self::parse($waterings[$i],$zone);$end=self::parse($waterings[$i+1],$zone);if(self::day($start)===self::day($end))continue;
                $cycle=array_values(array_filter($checks,static fn($c)=>$c['wateringAt']===$waterings[$i]));usort($cycle,static fn($a,$b)=>strcmp($a['checkedAt'],$b['checkedAt']));
                if(!$cycle||array_filter($cycle,static fn($c)=>self::parse($c['checkedAt'],$zone)<$start||self::parse($c['checkedAt'],$zone)>$end))continue;
                $ready=null;foreach($cycle as $j=>$c)if($c['condition']==='ready'){$ready=$j;break;}
                if($ready!==null&&array_filter(array_slice($cycle,$ready+1),static fn($c)=>$c['condition']!=='ready'))continue;
                $upper=$ready!==null?self::parse($cycle[$ready]['checkedAt'],$zone):$end;$wet=array_values(array_filter($cycle,static fn($c)=>$c['condition']!=='ready'));
                $lower=$wet?self::parse($wet[count($wet)-1]['checkedAt'],$zone):null;$upperDays=self::day($upper)-self::day($start);
                if($upperDays<1||($lower!==null&&$lower>=$upper))continue;
                $observations[]=['value'=>$lower===null?$upperDays:(self::day($lower)-self::day($start)+$upperDays)/2,'reliability'=>$ready!==null?1:.5];
            }
            if($observations){$meta['baseIntervalDays']=$base;$meta['informativeCycles']=count($observations);}
            if($base!==null&&count($observations)>=2){$weighted=[];foreach(array_slice($observations,-7)as $i=>$o)$weighted[]=['value'=>$o['value'],'weight'=>($i+1)*$o['reliability']];$bound=max(1,(int)floor($base*.3));$interval=max(1,min($base+$bound,max($base-$bound,(int)floor(self::median($weighted)+.5))));}
        }
        $until=$last&&$interval!==null?self::day($last)+$interval-self::day($now):null;
        if($interval!==null&&$last)$meta['progress']=max(0,min(100,$meta['elapsedDays']/$interval*100));
        $override=$plant['wateringCheckOverride']??null;$validCycle=array_values(array_filter($log,static fn($v)=>self::validWater($v)&&self::parse($v,$zone)<=$now));sort($validCycle,SORT_STRING);$cycle=$validCycle?end($validCycle):null;
        if(is_array($override)&&count($override)===4&&isset($override['until'],$override['createdAt'],$override['reason'])&&array_key_exists('wateringAt',$override)
            &&self::validWater($override['until'])&&strlen($override['until'])===10&&self::validWater($override['createdAt'])&&strlen($override['createdAt'])>10
            &&in_array($override['reason'],['soilCheck','postponed'],true)&&$override['wateringAt']===$cycle){
            $created=self::parse($override['createdAt'],$zone);$bound=$cycle===null?null:self::parse($cycle,$zone);
            $exists=$override['reason']==='postponed'||array_filter($checks,static fn($c)=>$c['checkedAt']===$override['createdAt']&&$c['wateringAt']===$cycle);
            if($created<=$now&&($bound===null||$created>=$bound)&&$exists){$until=self::day(self::parse($override['until'],$zone))-self::day($now);$meta['overrideReason']=$override['reason'];$start=$last??$created;$total=self::day(self::parse($override['until'],$zone))-self::day($start);$meta['progress']=$total<=0?100:max(0,min(100,(self::day($now)-self::day($start))/$total*100));}
        }
        if($until!==null)$meta['nextCheck']=$now->setTime(0,0)->modify(($until>=0?'+':'').$until.' days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        return ['state'=>$until===null?($last?'learning':'empty'):($until<0?'overdue':($until===0?'today':($until===1?'soon':'waiting'))),'daysUntilCheck'=>$until,'intervalDays'=>$interval]+($details?$meta:[]);
    }
}
