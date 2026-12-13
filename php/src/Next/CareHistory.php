<?php
declare(strict_types=1);
namespace Ficus\Next;

final class CareHistory
{
    public function __construct(private AuthRepository $db) {}
    public function page(string $owner,array $query):array
    {
        PlantFields::keys($query,['plantId','type','from','to','limit','cursor']);
        $args=[$owner];$where='user_id=? AND deleted=0';
        if(isset($query['plantId'])){$where.=' AND plant_id=?';$args[]=Validation::id($query['plantId']);}
        if(isset($query['type'])){if(!in_array($query['type'],['watering','fertilizing','soilCheck','checkPostponed'],true))throw new HttpError(422,'invalid_event');$where.=' AND type=?';$args[]=$query['type'];}
        foreach(['from'=>'>=','to'=>'<']as $key=>$op)if(isset($query[$key])){$where.=" AND event_day $op ?";$args[]=Validation::day($query[$key]);}
        $limit=$query['limit']??'50';if(!is_string($limit)||!ctype_digit($limit)||(int)$limit<1||(int)$limit>100)throw new HttpError(422,'invalid_page');$limit=(int)$limit;
        if(isset($query['cursor'])){
            if(!is_string($query['cursor'])||strlen($query['cursor'])>1024)throw new HttpError(422,'invalid_cursor');
            try{$cursor=json_decode(base64_decode($query['cursor'],true)?:'',true,8,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new HttpError(422,'invalid_cursor');}
            if(!is_array($cursor)||count($cursor)!==3||array_filter($cursor,static fn($v)=>!is_string($v)))throw new HttpError(422,'invalid_cursor');
            Validation::day($cursor[0]);Validation::id($cursor[1]);Validation::id($cursor[2]);
            $where.=' AND (event_day,plant_id,id)<(?,?,?)';$args=[...$args,...$cursor];
        }
        $rows=$this->db->execute('SELECT plant_id,id,type,source_at,event_day,payload,revision FROM care_events WHERE '.$where.' ORDER BY event_day DESC,plant_id DESC,id DESC LIMIT '.($limit+1),$args)->fetchAll();
        $more=count($rows)>$limit;$rows=array_slice($rows,0,$limit);$last=$rows?end($rows):null;
        return ['items'=>array_map(static fn($e)=>['id'=>$e['id'],'plantId'=>$e['plant_id'],'type'=>$e['type'],'at'=>$e['source_at'],'day'=>$e['event_day'],'revision'=>(int)$e['revision'],'payload'=>json_decode($e['payload'],true,512,JSON_THROW_ON_ERROR)],$rows),'cursor'=>$more?base64_encode(Validation::json([$last['event_day'],$last['plant_id'],$last['id']])):null];
    }
}
