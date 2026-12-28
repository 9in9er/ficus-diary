<?php
declare(strict_types=1);
namespace Ficus\Next;

final class PlantDomainService
{
    public function __construct(private AuthRepository $db,private PlantRepository $plants,private DomainMutations $mutations,private Config $config,private DomainConfig $policy) {}
    public function get(string $owner,string $id):array
    {
        $row=$this->owned($owner,$id);return $this->plants->hydrate($owner,[$row])[0];
    }
    public function owned(string $owner,string $id,bool $lock=false):array
    {
        Validation::id($id);$row=$this->plants->get($owner,$id,$lock);if(!$row)throw new HttpError(404,'not_found');return $row;
    }
    public function usage(string $owner):array
    {
        $r=$this->db->execute("SELECT COUNT(*) AS used,COALESCE(SUM(deleted_at IS NULL AND sold_at IS NULL AND is_wishlisted=0),0) AS active FROM plants WHERE user_id=? AND publication_state='published'",[$owner])->fetch();
        $user=$this->db->user($owner);return ['used'=>(int)$r['used'],'active'=>(int)$r['active'],'limit'=>(int)($user['plant_limit_override']??$this->config->plantLimit)];
    }
    public function mutate(string $sid,string $route,string $key,string $action,?string $id,array $input,?int $revision):array
    {
        return $this->mutations->run($sid,$route,$key,$input,$revision,function(string $owner,array $user)use($action,$id,$input,$revision):array{
            if($action==='create'){
                $new=$this->createRow($owner,$user,$input);return ['status'=>201,'data'=>['id'=>$new,'revision'=>1]];
            }
            $row=$this->owned($owner,$id,true);
            if($revision===null||(int)$row['revision']!==$revision)throw new HttpError(409,'revision_conflict');
            $source=json_decode($row['source_data'],true,512,JSON_THROW_ON_ERROR);
            if(\Ficus\Rules::truthy($source['_photoDeleting']??null))throw new HttpError(409,'plant_unavailable');
            switch($action){
                case 'patch':
                    if(!$input)throw new HttpError(422,'empty_patch');
                    $fields=PlantFields::patch($input,(bool)$row['is_wishlisted']);
                    if(isset($fields['watering_settings'])){
                        if($row['deleted_at']!==null||$row['sold_at']!==null||$row['is_wishlisted'])throw new HttpError(409,'care_settings_unavailable');
                        $before=ReadOnlyForecast::settings(json_decode($row['watering_settings']??'null',true));$after=ReadOnlyForecast::settings(json_decode($fields['watering_settings'],true));
                        if($before!==$after)$fields['watering_check_override']=null;
                    }
                    break;
                case 'acquire':
                    PlantFields::keys($input,['acquiredAt']);if(!$row['is_wishlisted']||$row['deleted_at']!==null)throw new HttpError(409,'invalid_state');
                    $timezone=(new SettingsRepository($this->db->pdo))->get($owner)['timezone']??'UTC';
                    $day=array_key_exists('acquiredAt',$input)?PlantFields::day($input['acquiredAt']):(new \DateTimeImmutable('now',new \DateTimeZone($timezone)))->format('Y-m-d');
                    if($day===null)throw new HttpError(422,'acquisition_date_required');
                    $fields=['is_wishlisted'=>0,'acquired_at'=>$day,'created_at'=>$this->now(),'pinned'=>0,'hidden'=>0,'replanted'=>0,'deleted_at'=>null];break;
                case 'sale':
                    PlantFields::keys($input,['soldAt','salePrice','fields']);if(!array_key_exists('soldAt',$input)||!array_key_exists('salePrice',$input))throw new HttpError(422,'invalid_sale');
                    if($row['is_wishlisted']||$row['deleted_at']!==null)throw new HttpError(409,'invalid_state');
                    $date=PlantFields::day($input['soldAt']);$price=PlantFields::money($input['salePrice']);if($date===null||$price===null)throw new HttpError(422,'invalid_sale');
                    $extra=$input['fields']??[];if(!is_array($extra))throw new HttpError(422,'invalid_fields');PlantFields::keys($extra,['name','description','links','acquiredAt','price']);
                    $fields=PlantFields::patch($extra,false)+['sold_at'=>$date,'sale_price'=>$price,'pinned'=>0,'hidden'=>0];break;
                case 'cancel-sale':PlantFields::keys($input,[]);if($row['deleted_at']!==null||$row['is_wishlisted'])throw new HttpError(409,'invalid_state');$fields=['sold_at'=>null,'sale_price'=>null,'pinned'=>0,'hidden'=>0];break;
                case 'trash':PlantFields::keys($input,[]);$fields=['deleted_at'=>$row['deleted_at']??$this->now(),'pinned'=>0,'hidden'=>0];break;
                case 'restore':PlantFields::keys($input,[]);$fields=['deleted_at'=>null];break;
                case 'delete':
                    PlantFields::keys($input,[]);if(!$this->policy->permanentDelete)throw new HttpError(409,'permanent_delete_disabled');
                    if($row['deleted_at']===null)throw new HttpError(409,'trash_required');
                    if($row['photo_key']!==null||$row['photo_thumb_key']!==null||$row['external_photo_url']!==null||$source){
                        $snapshot=['photoKey'=>$row['photo_key'],'photoThumbKey'=>$row['photo_thumb_key'],'photo'=>$row['external_photo_url'],'sourceData'=>$source];
                        $this->db->execute('INSERT INTO file_cleanup_intents(owner_id,plant_id,reference_snapshot) VALUES (?,?,?)',[$owner,$id,Validation::json($snapshot)]);
                    }
                    $this->db->execute('DELETE FROM plants WHERE user_id=? AND id=?',[$owner,$id]);return ['data'=>['id'=>$id,'deleted'=>true]];
                default:throw new \LogicException('Unknown domain action');
            }
            $this->write($owner,$id,$fields);return ['data'=>['id'=>$id,'revision'=>$revision+1]];
        });
    }
    /** Shared creation rules. Caller holds the owner/session fence in DomainMutations. */
    public function createRow(string $owner,array $user,array $input,?int $draftSeconds=null):string
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('Creation requires transaction');
        $fields=PlantFields::creation($input);
        // Unfinished drafts reserve capacity; finalized identity fences do not.
        $used=(int)$this->db->execute('SELECT COUNT(*) FROM plants WHERE user_id=? AND draft_finalized_at IS NULL',[$owner])->fetchColumn();
        if($used>=(int)($user['plant_limit_override']??$this->config->plantLimit))throw new HttpError(429,'plant_quota');
        $new='p_'.Tokens::generate();$this->plants->create($owner,$new,$fields['name']);
        $fields+=['created_at'=>$this->now(),'care_history_version'=>1,'care_state'=>'{"wateringLog":[],"fertilizingLog":[],"soilCheckLog":[]}'];
        $this->write($owner,$new,$fields,false);
        if($draftSeconds!==null)$this->db->execute("UPDATE plants SET publication_state='draft',draft_expires_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)) WHERE user_id=? AND id=?",[$draftSeconds,$owner,$new]);
        return $new;
    }
    private function now():string{return (string)$this->db->execute('SELECT UTC_TIMESTAMP(6)')->fetchColumn();}
    private function write(string $owner,string $id,array $fields,bool $bump=true):void
    {
        $allowed=['name','description','links','acquired_at','price','price_raw','pinned','hidden','replanted','watering_settings','watering_check_override','is_wishlisted','sold_at','sale_price','deleted_at','created_at','care_history_version','care_state'];
        if(array_diff(array_keys($fields),$allowed))throw new \LogicException('Protected column');
        $parts=array_map(static fn(string $column):string=>$column.'=?',array_keys($fields));if($bump)$parts[]='revision=revision+1';
        $this->db->execute('UPDATE plants SET '.implode(',',$parts).' WHERE user_id=? AND id=?',[...array_values($fields),$owner,$id]);
    }
    public function sales(string $owner):array
    {
        $result=(new FinancialStatistics($this->db,StatisticsRead::environment($this->db)))->get($owner,[]);
        return array_intersect_key($result,array_flip(['count','revenue','purchase','difference','incomplete']));
    }
}
