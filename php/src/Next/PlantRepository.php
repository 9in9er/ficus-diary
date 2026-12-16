<?php
declare(strict_types=1);
namespace Ficus\Next;
final class PlantRepository
{
    public const COLUMNS='id,name,description,links,price,price_raw,sale_price,acquired_at,sold_at,deleted_at,created_at,is_wishlisted,hidden,pinned,replanted,watering_settings,watering_check_override,care_state,care_history_version,care_history_revision,photo_key,photo_thumb_key,external_photo_url,photo_generation,revision';
    public function __construct(private \PDO $pdo) {}
    public function create(string $owner, string $id, string $name, ?string $price = null, ?string $acquired = null, array $source = []): void
    {
        Validation::id($id); Validation::text($name,1020);
        if (mb_strlen($name)>255) throw new HttpError(422,'invalid_name');
        $q=$this->pdo->prepare('INSERT INTO plants(id,user_id,name,price,acquired_at,links,care_state,source_data) VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([$id,$owner,$name,Validation::money($price),Validation::day($acquired),'[]','{}',Validation::json($source)]);
    }
    public function get(string $owner,string $id,bool $lock = false): ?array
    {
        return $this->lookup($owner,$id,$lock,false);
    }
    /** Internal photo/draft services only; ordinary reads always require publication. */
    public function photoParent(string $owner,string $id,bool $lock=false):?array
    {
        return $this->lookup($owner,$id,$lock,true);
    }
    private function lookup(string $owner,string $id,bool $lock,bool $unpublished):?array
    {
        if ($lock && !$this->pdo->inTransaction()) throw new \LogicException('Row lock requires a transaction');
        $q=$this->pdo->prepare("SELECT *,draft_expires_at>UTC_TIMESTAMP(6) draft_valid FROM plants WHERE user_id=? AND id=?".($unpublished?'':" AND publication_state='published'").($lock?' FOR UPDATE':''));$q->execute([$owner,$id]);return $q->fetch() ?: null;
    }
    public function rename(string $owner,string $id,int $revision,string $name): void
    {
        Validation::text($name,1020);if (mb_strlen($name)>255) throw new HttpError(422,'invalid_name');
        $q=$this->pdo->prepare("UPDATE plants SET name=?,revision=revision+1 WHERE user_id=? AND id=? AND revision=? AND publication_state='published'");$q->execute([$name,$owner,$id,$revision]);
        if ($q->rowCount()!==1) {
            if ($this->get($owner,$id)===null) throw new HttpError(404,'not_found');
            throw new HttpError(409,'revision_conflict');
        }
    }

    /** One page SELECT and bounded hydration: notes, account timezone and operative care references. */
    public function cards(string $owner,int $limit=50,int $offset=0,string $search='',string $state='active',string $sort='name'): array
    {
        if ($limit<1 || $limit>100 || $offset<0 || $offset>100000 || strlen($search)>255) throw new HttpError(422,'invalid_page');
        $scopes=[
            'active'=>'deleted_at IS NULL AND is_wishlisted=0 AND sold_at IS NULL',
            'wishlist'=>'deleted_at IS NULL AND is_wishlisted=1',
            'sold'=>'deleted_at IS NULL AND is_wishlisted=0 AND sold_at IS NOT NULL',
            'trash'=>'deleted_at IS NOT NULL', 'all'=>'1=1'];
        $sorts=['name'=>'name,id','newest'=>'created_at DESC,id','price'=>'price,id'];
        if (!isset($scopes[$state],$sorts[$sort])) throw new HttpError(422,'invalid_filter');
        $columns='id,name,description,links,price,price_raw,sale_price,acquired_at,sold_at,deleted_at,created_at,is_wishlisted,hidden,pinned,replanted,watering_settings,watering_check_override,care_state,care_history_version,care_history_revision,photo_key,photo_thumb_key,external_photo_url,photo_generation,revision';
        $q=$this->pdo->prepare('SELECT '.$columns." FROM plants WHERE publication_state='published' AND user_id=? AND ".$scopes[$state]." AND name LIKE ? ESCAPE '!' ORDER BY ".$sorts[$sort].' LIMIT ? OFFSET ?');
        $q->bindValue(1,$owner);$q->bindValue(2,'%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%');$q->bindValue(3,$limit,\PDO::PARAM_INT);$q->bindValue(4,$offset,\PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll();
        return $this->hydrate($owner,$rows);
    }
    public function hydrate(string $owner,array $rows,?\DateTimeImmutable $now=null):array
    {
        if(!$rows)return [];
        $ids=array_column($rows,'id');$marks=implode(',',array_fill(0,count($ids),'?'));
        $notes=$this->pdo->prepare("SELECT * FROM (SELECT plant_id,id,body,created_at,ordinal,revision,COUNT(*) OVER(PARTITION BY plant_id) AS note_count,ROW_NUMBER() OVER(PARTITION BY plant_id ORDER BY created_at DESC,ordinal DESC,id DESC) AS position FROM notes WHERE user_id=? AND plant_id IN ($marks)) ranked WHERE position<=3 ORDER BY created_at DESC,ordinal DESC,id DESC");
        $notes->execute([$owner,...$ids]);$group=[];$counts=[];foreach ($notes->fetchAll() as $n) {
            $group[$n['plant_id']][]=['id'=>$n['id'],'text'=>$n['body'],'createdAt'=>self::iso($n['created_at']),'revision'=>(int)$n['revision']];
            $counts[$n['plant_id']]=(int)$n['note_count'];
        }
        $items = array_map(static function(array $p) use($group,$counts): array {
            $care=json_decode($p['care_state'],true,512,JSON_THROW_ON_ERROR);
            return ['id'=>$p['id'],'name'=>$p['name'],'description'=>$p['description'],'links'=>json_decode($p['links'],true,512,JSON_THROW_ON_ERROR),
                'price'=>$p['price_raw']!==null?json_decode($p['price_raw'],true,512,JSON_THROW_ON_ERROR):$p['price'],
                'acquiredAt'=>$p['acquired_at'],'soldAt'=>$p['sold_at'],'salePrice'=>$p['sale_price'],'deletedAt'=>self::iso($p['deleted_at']),'createdAt'=>self::iso($p['created_at']),
                'isWishlisted'=>(bool)$p['is_wishlisted'],'hidden'=>(bool)$p['hidden'],'pinned'=>(bool)$p['pinned'],'replanted'=>(bool)$p['replanted'],
                'notes'=>$group[$p['id']]??[], 'notesCount'=>$counts[$p['id']]??0,'wateringLog'=>$care['wateringLog']??[],
                'fertilizingLog'=>$care['fertilizingLog']??[], 'soilCheckLog'=>$care['soilCheckLog']??[],
                'wateringSettings'=>$p['watering_settings']===null?null:json_decode($p['watering_settings'],true,512,JSON_THROW_ON_ERROR),
                'wateringCheckOverride'=>$p['watering_check_override']===null?null:json_decode($p['watering_check_override'],true,512,JSON_THROW_ON_ERROR),
                'careHistoryVersion'=>$p['care_history_version'],'careHistoryRevision'=>$p['care_history_revision'],
                'photoKey'=>$p['photo_key'],'photoThumbKey'=>$p['photo_thumb_key'],'photo'=>$p['external_photo_url'],'photoGeneration'=>(int)$p['photo_generation'],'revision'=>$p['revision']];
        },$rows);
        $active = array_filter($items, static fn(array $p): bool => !$p['isWishlisted'] && $p['soldAt'] === null && $p['deletedAt'] === null);
        if (!$active) return $items;
        if ($now === null) {
            $timezone = (new SettingsRepository($this->pdo))->get($owner)['timezone'] ?? 'UTC';
            $now = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
        }
        $withReferences = CareCardFields::withReferences($this->pdo, $owner, $active);
        foreach ($active as $index => $plant) $items[$index] = $withReferences[$index] + CareCardFields::forecast($plant, $now);
        return $items;
    }
    private static function iso(?string $value): ?string { return $value===null?null:(new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'); }
}
