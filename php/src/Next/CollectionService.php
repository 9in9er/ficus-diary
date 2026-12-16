<?php
declare(strict_types=1);
namespace Ficus\Next;
final class CollectionService
{
    public function __construct(private AuthRepository $db,private PlantRepository $plants,private PlantDomainService $domain) {}
    public function list(string $owner,array $query):array
    {
        PlantFields::keys($query,['limit','offset','search','state','section','sort','hidden','needsReplant','due','timezone','asOf']);
        foreach($query as $value)if(!is_string($value)||strlen($value)>2048)throw new HttpError(422,'invalid_query');
        foreach(['limit','offset']as $key)if(isset($query[$key])&&!ctype_digit($query[$key]))throw new HttpError(422,'invalid_page');
        $limit=(int)($query['limit']??50);$offset=(int)($query['offset']??0);if($limit<1||$limit>100||$offset<0||$offset>100000)throw new HttpError(422,'invalid_page');
        $state=$query['state']??'active';$sort=$query['sort']??($state==='sold'?'recent':'date');$hidden=$query['hidden']??(in_array($state,['trash','sold','all'],true)?'all':'visible');$section=$query['section']??'all';
        $scopes=['active'=>'deleted_at IS NULL AND sold_at IS NULL AND is_wishlisted=0','wishlist'=>'deleted_at IS NULL AND is_wishlisted=1','sold'=>'deleted_at IS NULL AND sold_at IS NOT NULL AND is_wishlisted=0','trash'=>'deleted_at IS NOT NULL','all'=>'1=1'];
        if(!isset($scopes[$state])||!in_array($hidden,['all','visible','only'],true)||!in_array($section,['all','collection','wishlist'],true))throw new HttpError(422,'invalid_filter');
        $search=$query['search']??'';if(!mb_check_encoding($search,'UTF-8')||strlen($search)>1020)throw new HttpError(422,'invalid_search');if($state==='sold')$search=trim($search);
        $where="publication_state='published' AND user_id=? AND ".$scopes[$state];$args=[$owner];
        if($search!==''){$where.=" AND LOWER(name) COLLATE utf8mb4_0900_as_cs LIKE LOWER(?) COLLATE utf8mb4_0900_as_cs ESCAPE '!'";$args[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';}
        if($hidden!=='all'){$where.=' AND hidden=?';$args[]=(int)($hidden==='only');}
        if($section!=='all'){$where.=' AND is_wishlisted=?';$args[]=(int)($section==='wishlist');}
        foreach(['needsReplant','due']as $key)if(isset($query[$key])&&!in_array($query[$key],['true','false'],true))throw new HttpError(422,'invalid_filter');
        if(($query['needsReplant']??'false')==='true')$where.=' AND replanted=1';
        $orders=['date'=>"COALESCE(created_at,CAST(acquired_at AS DATETIME)) DESC",'newest'=>"COALESCE(created_at,CAST(acquired_at AS DATETIME)) DESC",'name'=>'name COLLATE '.($state==='sold'?'utf8mb4_ru_0900_as_cs':'utf8mb4_ru_0900_ai_ci'),
            'watering'=>"JSON_UNQUOTE(JSON_EXTRACT(care_state,'$.wateringLog[last]')) ASC",'price'=>'COALESCE(price,0) ASC','priceAsc'=>'COALESCE(sale_price,0) ASC','priceDesc'=>'COALESCE(sale_price,0) DESC','oldest'=>'sold_at ASC','recent'=>'sold_at DESC','check'=>'id'];
        if(!isset($orders[$sort]))throw new HttpError(422,'invalid_sort');
        if($state==='sold'&&in_array($sort,['newest','date'],true))$orders[$sort]='sold_at DESC';
        if($state==='trash')$orders[$sort]='deleted_at DESC';$pin=in_array($state,['active','wishlist'],true)?'pinned DESC,':'';
        $deadlineSort=$sort==='check'&&$state!=='trash';$forecast=$deadlineSort||($query['due']??'false')==='true';
        $accountNow = null;
        if ($offset === 0 || ($forecast && !isset($query['timezone']))) {
            $accountTimezone = (new SettingsRepository($this->db->pdo))->get($owner)['timezone'] ?? 'UTC';
            $accountNow = new \DateTimeImmutable('now', new \DateTimeZone($accountTimezone));
        }
        if($forecast){
            $timezone=$query['timezone']??$accountNow->getTimezone()->getName();
            if(!in_array($timezone,\DateTimeZone::listIdentifiers(),true))throw new HttpError(422,'invalid_timezone');
            $now=new \DateTimeImmutable('now',new \DateTimeZone($timezone));if(isset($query['asOf'])){$raw=Validation::instant($query['asOf']);$now=(new \DateTimeImmutable($raw,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($timezone));}
            // Only bounded operative projection; no archive or notes for unselected cards.
            $rows=$this->db->execute('SELECT '.PlantRepository::COLUMNS.' FROM plants WHERE '.$where.' ORDER BY '.$pin.'id',$args)->fetchAll();
            $rank=[];foreach($rows as $row){$care=json_decode($row['care_state'],true);if(!is_array($care))$care=[];$rank[$row['id']]=ReadOnlyForecast::calculate(array_replace($care,['wateringSettings'=>json_decode($row['watering_settings']??'null',true),'wateringCheckOverride'=>json_decode($row['watering_check_override']??'null',true)]),$now);}
            if(($query['due']??'false')==='true')$rows=array_values(array_filter($rows,static fn($r)=>in_array($rank[$r['id']]['state'],['today','overdue'],true)));
            if($deadlineSort)usort($rows,static function($a,$b)use($rank,$pin){$p=$pin!==''?((int)$b['pinned']<=>(int)$a['pinned']):0;return $p?: (($rank[$a['id']]['daysUntilCheck']??PHP_INT_MAX)<=>($rank[$b['id']]['daysUntilCheck']??PHP_INT_MAX))?:strcmp($a['id'],$b['id']);});
            elseif(($query['due']??'false')==='true'){
                $ids=array_column($rows,'id');if($ids){$marks=implode(',',array_fill(0,count($ids),'?'));$rows=$this->db->execute('SELECT '.PlantRepository::COLUMNS." FROM plants WHERE publication_state='published' AND user_id=? AND id IN (".$marks.') ORDER BY '.$pin.$orders[$sort].',id',[$owner,...$ids])->fetchAll();}
            }
            $total=count($rows);$rows=array_slice($rows,$offset,$limit);
        }else{
            $total=(int)$this->db->execute('SELECT COUNT(*) FROM plants WHERE '.$where,$args)->fetchColumn();
            $rows=$this->db->execute('SELECT '.PlantRepository::COLUMNS.' FROM plants WHERE '.$where.' ORDER BY '.$pin.$orders[$sort].",id LIMIT $limit OFFSET $offset",$args)->fetchAll();
        }
        $counts = $offset === 0 ? ['navigation' => $this->navigation($owner, $accountNow)] : [];
        return $counts + ['items'=>$this->plants->hydrate($owner,$rows,$now??$accountNow),'total'=>$total,'limit'=>$limit,'offset'=>$offset,'quota'=>$this->domain->usage($owner)];
    }
    private function navigation(string $owner, \DateTimeImmutable $now): array
    {
        $totals = $this->db->execute("SELECT
            COUNT(CASE WHEN deleted_at IS NULL AND sold_at IS NOT NULL AND is_wishlisted=0 THEN 1 END) AS sold,
            COUNT(CASE WHEN deleted_at IS NOT NULL AND is_wishlisted=0 THEN 1 END) AS trash,
            COUNT(CASE WHEN deleted_at IS NOT NULL AND is_wishlisted=1 THEN 1 END) AS wishlistTrash
            FROM plants WHERE user_id=? AND publication_state='published'", [$owner])->fetch();
        $active = $this->db->execute("SELECT care_state,watering_settings,watering_check_override FROM plants
            WHERE user_id=? AND publication_state='published' AND deleted_at IS NULL AND sold_at IS NULL
            AND hidden=0 AND is_wishlisted=0", [$owner]);
        $attention = 0;
        while ($row = $active->fetch()) {
            $care = json_decode($row['care_state'], true) ?? [];
            $care['wateringSettings'] = json_decode($row['watering_settings'] ?? 'null', true);
            $care['wateringCheckOverride'] = json_decode($row['watering_check_override'] ?? 'null', true);
            $days = ReadOnlyForecast::calculate($care, $now, true)['daysUntilCheck'];
            if ($days !== null && $days <= 0) ++$attention;
        }
        return ['attention' => $attention] + array_map('intval', $totals);
    }
}
