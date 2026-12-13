<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Shared owner/state/calendar predicates. No timezone tables or archive hydration. */
final class CareRead
{
    public const TYPES=['watering','fertilizing','soilCheck','checkPostponed'];
    public static function scope(array $query,string $owner,string $defaultState='all'):array
    {
        foreach($query as $value)if(!is_string($value)||strlen($value)>2048)throw new HttpError(422,'invalid_query');
        $state=$query['state']??$defaultState;
        $where='e.user_id=? AND e.deleted=0 AND '.self::state($state);$args=[$owner];
        if(isset($query['plantId'])){$where.=' AND e.plant_id=?';$args[]=Validation::id($query['plantId']);}
        $type=$query['type']??'all';if($type!=='all'){if(!in_array($type,self::TYPES,true))throw new HttpError(422,'invalid_event');$where.=' AND e.type=?';$args[]=$type;}
        // STR_TO_DATE alone accepts some invalid legacy dates. Check month/day explicitly.
        $valid="e.source_at REGEXP '^[1-9][0-9]{3}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])($|T([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9][.][0-9]{3}Z$)' AND CAST(SUBSTRING(e.source_at,9,2) AS UNSIGNED)<=DAY(LAST_DAY(CONCAT(SUBSTRING(e.source_at,1,7),'-01')))";
        return [$where.' AND '.$valid,$args,$state];
    }
    public static function state(string $state):string
    {
        $states=['all'=>'1=1','active'=>'p.deleted_at IS NULL AND p.sold_at IS NULL AND p.is_wishlisted=0','visible'=>'p.deleted_at IS NULL AND p.sold_at IS NULL AND p.is_wishlisted=0 AND p.hidden=0','hidden'=>'p.deleted_at IS NULL AND p.sold_at IS NULL AND p.is_wishlisted=0 AND p.hidden=1','sold'=>'p.deleted_at IS NULL AND p.is_wishlisted=0 AND p.sold_at IS NOT NULL','wishlist'=>'p.deleted_at IS NULL AND p.is_wishlisted=1','trash'=>'p.deleted_at IS NOT NULL'];
        if(!isset($states[$state]))throw new HttpError(422,'invalid_state');return $states[$state];
    }
    public static function bounds(array $query,\DateTimeImmutable $now,?int $defaultDays=null):array
    {
        if(isset($query['period'])&&!in_array($query['period'],['7','30','90','365','all'],true))throw new HttpError(422,'invalid_period');
        if(isset($query['period'])&&(isset($query['from'])||isset($query['to'])))throw new HttpError(422,'invalid_period');
        if(isset($query['from'])||isset($query['to'])){$from=Validation::day($query['from']??'1000-01-01');$to=Validation::day($query['to']??'9999-12-31');}
        else{
            $period=$query['period']??($defaultDays===null?'unbounded':(string)$defaultDays);
            if(!in_array($period,['7','30','90','365','all','unbounded'],true))throw new HttpError(422,'invalid_period');
            $to=$period==='unbounded'?'9999-12-31':$now->modify('+1 day')->format('Y-m-d');
            $from=in_array($period,['all','unbounded'],true)?'1000-01-01':(new \DateTimeImmutable($to,$now->getTimezone()))->modify('-'.$period.' days')->format('Y-m-d');
        }
        if($from>=$to)throw new HttpError(422,'invalid_period');return [$from,$to];
    }
    public static function plant(AuthRepository $db,string $owner,?string $id):void
    {
        if($id!==null&&!$db->execute('SELECT id FROM plants WHERE user_id=? AND id=?',[$owner,Validation::id($id)])->fetchColumn())throw new HttpError(404,'not_found');
    }
    public static function payload():string
    {
        $cycle="LEFT(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.wateringAt')),'null'),40)";
        return "CASE e.type WHEN 'soilCheck' THEN JSON_OBJECT('condition',IF(JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.condition')) IN ('ready','slightlyMoist','wet'),JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.condition')),NULL),'wateringAt',$cycle) WHEN 'checkPostponed' THEN JSON_OBJECT('until',LEFT(JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.until')),10),'wateringAt',$cycle) ELSE JSON_OBJECT() END";
    }
}
