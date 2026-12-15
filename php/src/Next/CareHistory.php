<?php
declare(strict_types=1);
namespace Ficus\Next;
final class CareHistory
{
    public function __construct(private AuthRepository $db,private AuthConfig $security,private ?StatisticsRead $read=null) {}
    public function page(string $owner,array $query):array
    {
        PlantFields::keys($query,['plantId','state','type','period','from','to','limit','cursor']);
        [$where,$args,$state]=CareRead::scope($query,$owner);
        $limit=$query['limit']??'50';if(!ctype_digit($limit)||(int)$limit<1||(int)$limit>100)throw new HttpError(422,'invalid_page');$limit=(int)$limit;
        $read=$this->read??StatisticsRead::environment($this->db);
        return $read->snapshot(function()use($owner,$query,$where,$args,$state,$limit,$read):array{
            CareRead::plant($this->db,$owner,$query['plantId']??null);
            $parentArgs=[$owner];$parents='p.user_id=? AND '.CareRead::state($state);
            if(isset($query['plantId'])){$parents.=' AND p.id=?';$parentArgs[]=$query['plantId'];}
            $incomplete=(int)$read->select('',"COUNT(*) n FROM plants p WHERE $parents AND (p.care_history_version IS NULL OR p.care_history_version<>1)",$parentArgs)[0]['n'];
            $zone=new \DateTimeZone($this->db->execute('SELECT timezone FROM user_settings WHERE user_id=?',[$owner])->fetchColumn()?:'UTC');
            [$from,$to]=CareRead::bounds($query,new \DateTimeImmutable('now',$zone));
            $scope=hash('sha256',Validation::json([$owner,$query['plantId']??null,$state,$query['type']??'all',$from,$to]));$after=null;
            if(isset($query['cursor'])){
                $parts=explode('.',$query['cursor']);
                if(count($parts)!==2||!hash_equals(hash_hmac('sha256','care-history-v2:'.$parts[0],$this->security->key),$parts[1]))throw new HttpError(422,'invalid_cursor');
                try{$cursor=json_decode(base64_decode($parts[0],true)?:'',true,8,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new HttpError(422,'invalid_cursor');}
                if(!is_array($cursor)||($cursor['v']??null)!==2||($cursor['scope']??null)!==$scope||!is_array($cursor['after']??null)||count($cursor['after'])!==4||!array_is_list($cursor['after'])||array_filter($cursor['after'],static fn($v)=>!is_string($v)))throw new HttpError(422,'invalid_cursor');
                $after=$cursor['after'];Validation::day($after[0]);Validation::id($after[2]);Validation::id($after[3]);if(strlen($after[1])>32)throw new HttpError(422,'invalid_cursor');
            }
            $time="CONCAT(IF(e.at_kind='date','0','1'),COALESCE(DATE_FORMAT(e.occurred_at,'%Y-%m-%d %H:%i:%s.%f'),''))";
            $where.=' AND e.event_day>=? AND e.event_day<?';$args[]=$from;$args[]=$to;
            if($after!==null){$where.=" AND (e.event_day,$time,e.plant_id,e.id)<(?,?,?,?)";$args=[...$args,...$after];}
            $payload=CareRead::payload();
            $canDelete="p.deleted_at IS NULL AND p.sold_at IS NULL AND p.is_wishlisted=0 AND p.care_history_version=1 AND e.type<>'checkPostponed' AND (e.type<>'soilCheck' OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.watering_settings,'$.mode')),'smart')<>'off')";
            $rows=$read->select('',"e.plant_id,e.id,e.type,e.source_at,e.event_day,$payload payload,e.revision,p.name,p.revision plant_revision,($canDelete) can_delete,$time time_key FROM care_events e JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE $where ORDER BY e.event_day DESC,time_key DESC,e.plant_id DESC,e.id DESC LIMIT ".($limit+1),$args);
            $more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$last=$rows?end($rows):null;$next=null;
            if($more){$raw=base64_encode(Validation::json(['v'=>2,'scope'=>$scope,'after'=>[$last['event_day'],$last['time_key'],$last['plant_id'],$last['id']]]));$next=$raw.'.'.hash_hmac('sha256','care-history-v2:'.$raw,$this->security->key);}
            return ['items'=>array_map(static fn($e)=>['id'=>$e['id'],'plantId'=>$e['plant_id'],'plantName'=>$e['name'],'plantRevision'=>(int)$e['plant_revision'],'canDelete'=>(bool)$e['can_delete'],'type'=>$e['type'],'at'=>$e['source_at'],'day'=>$e['event_day'],'revision'=>(int)$e['revision'],'payload'=>json_decode($e['payload'],true,512,JSON_THROW_ON_ERROR)],$rows),'cursor'=>$next,'historyIncomplete'=>$incomplete,'limitedHistory'=>(CareRetentionPolicy::environment())->coverage(new \DateTimeImmutable('now',$zone)),'from'=>$from,'to'=>$to,'state'=>$state,'calendar'=>'persisted-event-day'];
        });
    }
}
