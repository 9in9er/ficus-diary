<?php
declare(strict_types=1);
namespace Ficus\Next;

/** The single projection builder for care commands and maintenance. */
final class CareProjection
{
    public function __construct(private AuthRepository $db) {}
    public function build(string $owner,string $plant):array
    {
        $result=[];
        foreach(['watering'=>'wateringLog','fertilizing'=>'fertilizingLog','soilCheck'=>'soilCheckLog']as $type=>$field){
            $limit=$type==='soilCheck'?32:8;
            $rows=$this->db->execute("SELECT source_at,payload FROM care_events WHERE user_id=? AND plant_id=? AND type=? AND deleted=0 ORDER BY source_at DESC,id DESC LIMIT $limit",[$owner,$plant,$type])->fetchAll();
            $result[$field]=array_map(static fn($e)=>$type==='soilCheck'?['checkedAt'=>$e['source_at'],...json_decode($e['payload'],true,512,JSON_THROW_ON_ERROR)]:$e['source_at'],array_reverse($rows));
        }
        return $result;
    }
}
