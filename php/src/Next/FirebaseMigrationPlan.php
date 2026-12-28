<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Deterministic rows for schema 16. The sealed source remains the quarantine for unmapped values. */
final class FirebaseMigrationPlan
{
    public const KEYS=['users'=>['id'],'user_settings'=>['user_id'],'user_quotas'=>['user_id'],'plants'=>['id'],
        'notes'=>['plant_id','id'],'care_events'=>['plant_id','id']];
    private const LOGS=['wateringLog'=>'watering','fertilizingLog'=>'fertilizing','soilCheckLog'=>'soilCheck'];
    private const PLANT_FIELDS=['userId','name','description','links','price','salePrice','acquiredAt','soldAt','deletedAt','createdAt',
        'isWishlisted','hidden','pinned','replanted','wateringSettings','wateringCheckOverride','careHistoryVersion','careHistoryRevision',
        'wateringLog','fertilizingLog','soilCheckLog','notes','photoKey','photoThumbKey','photo','_photoDeleting'];
    private const MAX_TARGET_ROWS=60000;
    public readonly FirebaseMigrationPhotos $photos;
    public array $rows=[];
    public array $warnings=[];
    private array $owners=[];
    private array $profiles=[];
    private array $plants=[];
    private array $archive=[];
    private array $archiveIds=[];
    private array $emails=[];
    private int $targetRows=0;

    public function __construct(private readonly FirebaseSnapshot $snapshot,Config $config)
    {
        $this->rows=array_fill_keys(array_keys(self::KEYS),[]);
        $this->photos=new FirebaseMigrationPhotos($snapshot);
        $snapshot->read('accounts',fn(array $row)=>$this->account($row,$config));
        $snapshot->read('profiles',$this->profile(...));
        if($snapshot->manifest['coverage']['profiles']==='complete'&&count($this->profiles)!==count($this->owners))
            throw new FirebaseMigrationError('profile_coverage_mismatch','profiles');
        foreach($this->owners as $raw=>$id){
            $profile=$this->profiles[$raw]??['timezone'=>$snapshot->real?null:'UTC','preferences'=>[]];
            if(!isset($this->profiles[$raw])){
                $this->warn('profile_unavailable');
                if($snapshot->real)$this->warn('timezone_unavailable');
            }
            $this->add('user_settings',['user_id'=>$id,'timezone'=>$profile['timezone'],'preferences'=>self::jsonObject($profile['preferences']),'revision'=>1]);
        }
        $snapshot->read('plants',$this->plant(...));
        $snapshot->read('care-events',$this->archiveEvent(...));
        foreach($this->plants as $sourcePlant=>$plant){
            try {$this->finishPlant((string)$sourcePlant,$plant);}
            catch(HttpError $e){throw new FirebaseMigrationError($e->errorCode,'plants',$plant['line']);}
            catch(FirebaseMigrationError $e){throw new FirebaseMigrationError($e->codeName,'plants',$plant['line']);}
        }
        $this->photos->assertInventoryComplete();
        ksort($this->warnings);
    }

    private function account(array $row,Config $config): void
    {
        FirebaseSnapshot::keys($row,['uid','email','emailVerified','disabled'],$this->snapshot->real?['createdAt','createdDate']:['createdAt']);
        $uid=FirebaseSnapshot::sourceId($row['uid']);
        if(isset($this->owners[$uid]))throw new FirebaseMigrationError('duplicate_source_uid');
        if(!is_string($row['email'])||!is_bool($row['emailVerified'])||!is_bool($row['disabled']))
            throw new FirebaseMigrationError('account_identity_unresolved');
        $email=AuthRepository::email($row['email']);
        if(!$this->snapshot->real&&!str_ends_with($email,'.invalid'))throw new FirebaseMigrationError('synthetic_account_required');
        if(isset($this->emails[$email]))throw new FirebaseMigrationError('duplicate_normalized_email');
        $this->emails[$email]=true;
        $id=$this->owners[$uid]=self::mappedId($uid,'user');
        if($this->snapshot->real&&!isset($row['createdAt']))$this->warn('auth_creation_time_unavailable');
        $createdDate=null;
        if(array_key_exists('createdDate',$row)){
            if(isset($row['createdAt'])||!is_string($row['createdDate']))throw new FirebaseMigrationError('invalid_account_creation_date');
            $createdDate=Validation::day($row['createdDate']);
        }
        $created=$row['createdAt']??$this->snapshot->manifest['authCapturedAt'];
        $this->add('users',[
            'id'=>$id,'email'=>trim($row['email']),'email_normalized'=>$email,'password_hash'=>null,
            'status'=>$row['disabled']?'blocked':'pending_activation','role'=>'member','email_verified_at'=>null,
            'auth_version'=>1,'revision'=>1,'plant_limit_override'=>null,'created_at'=>$this->dateTime($created),
            'source_data'=>self::jsonObject($this->provenance($uid)+['firebaseEmailVerified'=>$row['emailVerified'],
                'firebaseDisabled'=>$row['disabled'],'firebaseCreatedAt'=>$row['createdAt']??null]
                +($createdDate===null?[]:['firebaseCreatedDate'=>$createdDate])),
        ]);
        $this->add('user_quotas',['user_id'=>$id,'plant_limit'=>$config->plantLimit,'upload_hourly'=>$config->uploadHourly,
            'upload_daily'=>$config->uploadDaily,'parallel_uploads'=>$config->parallelUploads]);
    }

    private function profile(array $row): void
    {
        FirebaseSnapshot::keys($row,['uid'],['timezone','preferences']);
        $uid=FirebaseSnapshot::sourceId($row['uid']);
        if(!isset($this->owners[$uid])||isset($this->profiles[$uid]))throw new FirebaseMigrationError('profile_owner_conflict');
        $zone=$row['timezone']??($this->snapshot->real?null:'UTC');$prefs=$row['preferences']??[];
        if(($zone!==null&&(!is_string($zone)||strlen($zone)>64||!in_array($zone,\DateTimeZone::listIdentifiers(),true)))||!is_array($prefs))
            throw new FirebaseMigrationError('invalid_profile');
        SettingsService::validatePreferences($prefs);
        if(!isset($row['timezone']))$this->warn('timezone_unavailable');
        $this->profiles[$uid]=['timezone'=>$zone,'preferences'=>$prefs];
    }

    private function plant(array $doc,int $line): void
    {
        [[$raw],$fields]=$this->snapshot->document($doc,'plants');
        if(isset($this->plants[$raw]))throw new FirebaseMigrationError('duplicate_source_plant');
        $values=$this->decode($fields,self::PLANT_FIELDS);
        $uid=FirebaseSnapshot::sourceId($values['userId']??null);
        $owner=$this->owners[$uid]??null;
        if($owner===null)throw new FirebaseMigrationError('plant_owner_unresolved');
        if(self::flag($values,'_photoDeleting'))throw new FirebaseMigrationError('source_photo_deletion_unresolved');
        $this->plants[$raw]=['id'=>self::mappedId($raw,'plant'),'uid'=>$uid,'owner'=>$owner,'values'=>$values,'line'=>$line];
    }

    private function archiveEvent(array $doc): void
    {
        [[$plant,,$rawId],$fields]=$this->snapshot->document($doc,'care-events');
        $parent=$this->plants[$plant]??null;
        $row=$this->decode($fields,['userId','plantId','type','at','deleted','condition','wateringAt','until']);
        if(!$parent||($row['plantId']??null)!==$plant||($row['userId']??null)!==$parent['uid'])throw new FirebaseMigrationError('care_owner_conflict');
        FirebaseSnapshot::keys($row,['userId','plantId','type','at','deleted'],['condition','wateringAt','until']);
        $event=$this->event($row);
        $identity=self::eventId($event['type'],$event['at']);
        if(isset($this->archive[$plant][$identity])||isset($this->archiveIds[$plant][$rawId]))throw new FirebaseMigrationError('duplicate_archive_event');
        $this->archiveIds[$plant][$rawId]=true;
        $event['id']=$identity;
        $event['rawId']=$rawId;
        if($rawId!==$identity)$this->warn('noncanonical_archive_id');
        $this->archive[$plant][$identity]=$event;
    }

    private function finishPlant(string $raw,array $parent): void
    {
        $p=$parent['values'];$id=$parent['id'];$user=$parent['owner'];$uid=$parent['uid'];
        $zoneName=$this->profiles[$uid]['timezone']??($this->snapshot->real?null:'UTC');
        $zone=$zoneName===null?null:new \DateTimeZone($zoneName);
        $wish=self::flag($p,'isWishlisted');
        $price=$this->money($p['price']??null,$wish);
        $sale=$this->money($p['salePrice']??null,false);
        if($sale!==null&&empty($p['soldAt']))throw new FirebaseMigrationError('sale_date_missing');
        if($sale===null&&!empty($p['soldAt']))$this->warn('sale_price_unavailable');
        $name=self::text($p['name']??null,1020);
        if(mb_strlen($name)>255)throw new FirebaseMigrationError('invalid_plant_name');
        $desc=$p['description']??null;
        if($desc!==null&&(!is_string($desc)||strlen($desc)>65535))throw new FirebaseMigrationError('invalid_plant_description');
        $links=$p['links']??[];
        if(!is_array($links)||!array_is_list($links))throw new FirebaseMigrationError('invalid_plant_links');
        $links=$this->links($links,$wish);
        $watering=$p['wateringSettings']??null;
        if($watering!==null){
            if(!is_array($watering))throw new FirebaseMigrationError('invalid_watering_settings');
            try {$watering=\Ficus\Rules::wateringSettings($watering);}
            catch(\Ficus\ApiError){throw new FirebaseMigrationError('invalid_watering_settings');}
        }
        [$original,$thumb]=$this->photos->register($uid,$raw,$user,$id,self::optionalString($p['photoKey']??null),self::optionalString($p['photoThumbKey']??null));
        $external=self::optionalString($p['photo']??null);
        if($external!==null&&(strlen($external)>65535||!\Ficus\Rules::url($external)||filter_var($external,FILTER_VALIDATE_URL)===false
            ||parse_url($external,PHP_URL_USER)!==null||parse_url($external,PHP_URL_PASS)!==null)){
            if($original===null||!str_starts_with($external,'data:image/'))throw new FirebaseMigrationError('unresolved_legacy_photo');
            $this->warn('embedded_photo_retained_in_snapshot');
            $external=null;
        }
        if($original!==null&&$external!==null){$this->warn('shadowed_external_photo_preserved');$shadowed=$external;$external=null;}
        if($original!==null&&(!isset($p['photoThumbKey'])||$p['photoThumbKey']===$p['photoKey']))$this->warn('legacy_thumbnail_alias');

        [$events,$projection,$historyVersion,$override]=$this->care($raw,$p);
        $historyRevision=$p['careHistoryRevision']??0;
        if(!is_int($historyRevision)||$historyRevision<0||$historyRevision>9007199254740991)throw new FirebaseMigrationError('invalid_history_revision');
        $sourceDates=[];
        foreach(['acquiredAt','soldAt','createdAt','deletedAt'] as $dateField)if(array_key_exists($dateField,$p))$sourceDates[$dateField]=$p[$dateField];
        $source=$this->provenance($raw)+['sourceDates'=>(object)$sourceDates,'firebaseCareVersion'=>$p['careHistoryVersion']??null,
            'firebaseCareRevision'=>$p['careHistoryRevision']??null,'archiveCoverage'=>$this->snapshot->manifest['coverage']['history']];
        if(isset($shadowed))$source['shadowedExternalPhoto']=$shadowed;
        if(is_string($p['price']??null))$source['firebasePrice']=$p['price'];
        if(is_string($p['salePrice']??null))$source['firebaseSalePrice']=$p['salePrice'];
        $this->add('plants',[
            'id'=>$id,'user_id'=>$user,'name'=>$name,'description'=>$desc,'links'=>Validation::json($links),'price'=>$price,
            'price_raw'=>$wish&&isset($p['price'])?PlantFields::encode(is_string($p['price'])?$p['price']:$price):null,
            'sale_price'=>$sale,'acquired_at'=>$this->date($p['acquiredAt']??null,$zone),'sold_at'=>$this->date($p['soldAt']??null,$zone),
            'deleted_at'=>$this->dateTime($p['deletedAt']??null),'created_at'=>$this->dateTime($p['createdAt']??null),
            'is_wishlisted'=>(int)$wish,'hidden'=>(int)self::flag($p,'hidden'),'pinned'=>(int)self::flag($p,'pinned'),'replanted'=>(int)self::flag($p,'replanted'),
            'watering_settings'=>$watering===null?null:self::jsonObject($watering),'watering_check_override'=>$override===null?null:self::jsonObject($override),
            'care_state'=>self::jsonObject($projection),'care_history_version'=>$historyVersion,'care_history_revision'=>$historyRevision,
            'photo_key'=>$original,'photo_thumb_key'=>$thumb,'external_photo_url'=>$external,'source_data'=>self::jsonObject($source),
            'revision'=>1,'publication_state'=>'published','draft_expires_at'=>null,'draft_cleanup_safe_at'=>null,'draft_finalized_at'=>null,
            'photo_generation'=>$original===null?0:1,
        ]);
        $this->notes($p['notes']??[],$user,$id);
        foreach($events as $event){
            $at=$event['at'];$day=strlen($at)===10;
            $this->add('care_events',[
                'user_id'=>$user,'plant_id'=>$id,'id'=>$event['id'],'type'=>$event['type'],'source_at'=>$at,
                'at_kind'=>$day?'date':'instant','occurred_at'=>$day?null:Validation::instant($at),
                'event_day'=>$day?$at:$this->localDay(new \DateTimeImmutable($at),$zone),
                'payload'=>self::jsonObject($event['payload']),'deleted'=>(int)$event['deleted'],'revision'=>1,
                'source_data'=>self::jsonObject($this->provenance($event['rawId']??$event['id'])+['origin'=>isset($event['rawId'])?'archive':'legacy']),
            ]);
        }
    }

    private function notes(mixed $notes,string $owner,string $plant): void
    {
        if(!is_array($notes)||!array_is_list($notes))throw new FirebaseMigrationError('invalid_notes');
        foreach($notes as $ordinal=>$note){
            if(is_string($note)){$note=['text'=>$note];$this->warn('legacy_text_note');}
            if(!is_array($note))throw new FirebaseMigrationError('invalid_note');
            if(array_diff(array_keys($note),['id','text','createdAt']))$this->warn('unmapped_note_fields');
            $raw=$note['id']??null;
            if(is_int($raw))$raw=(string)$raw;
            if($raw!==null)$raw=FirebaseSnapshot::sourceId($raw);
            else $this->warn('legacy_note_id_missing');
            $id=$raw===null?'migration_note_'.$ordinal:self::mappedId($raw,'note');
            $this->add('notes',[
                'user_id'=>$owner,'plant_id'=>$plant,'id'=>$id,'body'=>self::text($note['text']??null,65535),
                'created_at'=>$this->dateTime($note['createdAt']??null),'ordinal'=>$ordinal,'revision'=>1,
                'source_data'=>self::jsonObject($this->provenance($raw)+['firebaseCreatedAt'=>$note['createdAt']??null]),
            ]);
        }
    }

    private function care(string $raw,array $p): array
    {
        $events=$this->archive[$raw]??[];$sourceVersion=$p['careHistoryVersion']??null;$gap=false;
        if(!in_array($sourceVersion,[null,0,1],true))throw new FirebaseMigrationError('unsupported_source_history_version');
        $legacy=[];
        foreach(self::LOGS as $field=>$type){
            $entries=$p[$field]??[];
            if(!is_array($entries)||!array_is_list($entries))throw new FirebaseMigrationError('invalid_care_log');
            foreach($entries as $entry){
                try {
                    if($type==='soilCheck'){
                        if(!is_array($entry))throw new FirebaseMigrationError('invalid_soil_check');
                        FirebaseSnapshot::keys($entry,['checkedAt','wateringAt','condition']);
                    }
                    $value=$type==='soilCheck'?['at'=>$entry['checkedAt']??null]+$entry:['at'=>$entry];
                    $event=$this->event(['type'=>$type,'deleted'=>false]+$value);
                } catch(FirebaseMigrationError|HttpError) {$this->warn('invalid_legacy_care_in_snapshot');$gap=true;continue;}
                $key=self::eventId($type,$event['at']);
                if(isset($legacy[$key])){
                    if($legacy[$key]['payload']!==$event['payload'])throw new FirebaseMigrationError('conflicting_legacy_care');
                    $this->warn('duplicate_legacy_care');
                }
                $legacy[$key]=$event+['id'=>$key];
            }
        }
        foreach($legacy as $key=>$event){
            if(isset($events[$key])){
                if($events[$key]['deleted']||$events[$key]['payload']!==$event['payload'])$this->warn('archive_precedes_legacy');
                continue;
            }
            if($sourceVersion===1){$gap=true;$this->warn('initialized_archive_gap');}
            $events[$key]=$event;
        }
        uasort($events,static fn(array $a,array $b)=>strcmp($a['at'],$b['at'])?:strcmp($a['id'],$b['id']));
        $projection=array_fill_keys(array_keys(self::LOGS),[]);
        foreach($events as $event){
            $field=array_search($event['type'],self::LOGS,true);
            if($field===false||$event['deleted'])continue;
            $projection[$field][]=$field==='soilCheckLog'?['checkedAt'=>$event['at']]+$event['payload']:$event['at'];
        }
        foreach($projection as $field=>$log)$projection[$field]=array_slice($log,$field==='soilCheckLog'?-32:-8);
        $override=$p['wateringCheckOverride']??null;
        if($override!==null){
            if(!is_array($override))throw new FirebaseMigrationError('invalid_watering_override');
            FirebaseSnapshot::keys($override,['reason','createdAt','until','wateringAt']);
            if(!in_array($override['reason'],['soilCheck','postponed'],true))throw new FirebaseMigrationError('invalid_watering_override');
            self::eventDate($override['createdAt'],false);
            self::eventDate($override['until'],true,true);
            if($override['wateringAt']!==null)self::eventDate($override['wateringAt']);
            $kind=$override['reason']==='postponed'?'checkPostponed':'soilCheck';
            $trigger=$events[self::eventId($kind,$override['createdAt'])]??null;
            $base=$override['wateringAt']===null?null:($events[self::eventId('watering',$override['wateringAt'])]??null);
            if(($trigger['deleted']??false)||($base['deleted']??false)){$override=null;$this->warn('tombstoned_override_removed');}
            elseif(!$trigger){$gap=true;$this->warn('override_without_archive_event');}
        }
        $complete=$sourceVersion===1&&$this->snapshot->manifest['coverage']['history']==='complete'&&!$gap;
        $version=$complete?1:($sourceVersion===null&&!$events&&!$gap&&!$override?null:0);
        if(!$complete)$this->warn($version===null?'history_unknown':'history_incomplete');
        return [$events,$projection,$version,$override];
    }

    private function event(array $row): array
    {
        $type=$row['type']??null;
        if(!in_array($type,['watering','fertilizing','soilCheck','checkPostponed'],true)||!is_bool($row['deleted']??null))throw new FirebaseMigrationError('invalid_care_event');
        $feedback=in_array($type,['soilCheck','checkPostponed'],true);
        $at=self::eventDate($row['at']??null,!$feedback);
        $payload=[];
        if($feedback){
            if(!array_key_exists('wateringAt',$row))throw new FirebaseMigrationError('care_cycle_missing');
            $payload['wateringAt']=$row['wateringAt']===null?null:self::eventDate($row['wateringAt']);
            if($type==='soilCheck'){
                if(!in_array($row['condition']??null,['ready','slightlyMoist','wet'],true)||isset($row['until']))
                    throw new FirebaseMigrationError('invalid_soil_check');
                $payload=['condition'=>$row['condition']]+$payload;
            }else{
                if(isset($row['condition']))throw new FirebaseMigrationError('invalid_postponement');
                $payload=['until'=>self::eventDate($row['until']??null,true,true)]+$payload;
            }
        }elseif(array_intersect(['condition','wateringAt','until'],array_keys($row))){
            throw new FirebaseMigrationError('unexpected_care_payload');
        }
        return ['type'=>$type,'at'=>$at,'payload'=>$payload,'deleted'=>$row['deleted']];
    }

    private static function eventDate(mixed $at,bool $dayAllowed=true,bool $dayOnly=false): string
    {
        if(!is_string($at))throw new FirebaseMigrationError('invalid_event_date');
        if(strlen($at)===10&&$dayAllowed)return Validation::day($at);
        if($dayOnly||!preg_match('/\.\d{3}Z$/D',$at))throw new FirebaseMigrationError('invalid_event_date');
        Validation::instant($at);return $at;
    }

    private static function eventId(string $type,string $at): string {return $type.'_'.preg_replace('/[^0-9]/','',$at);}

    private function decode(array $fields,array $allowed): array
    {
        $result=[];
        foreach($fields as $key=>$value){
            if(!in_array($key,$allowed,true)){$this->warn('unmapped_firestore_fields');continue;}
            if(!is_array($value))throw new FirebaseMigrationError('invalid_firestore_value');
            $result[$key]=FirebaseSnapshot::value($value,in_array($key,['price','salePrice'],true));
        }
        return $result;
    }

    private function date(mixed $value,?\DateTimeZone $zone): ?string
    {
        if($value===null||$value==='')return null;
        if(is_string($value)&&strlen($value)===10)return Validation::day($value);
        $this->warn('calendar_date_from_timestamp');
        $time=FirebaseSnapshot::time($value);
        return $this->localDay(new \DateTimeImmutable(substr($time,0,26).'Z'),$zone);
    }

    private function localDay(\DateTimeImmutable $time,?\DateTimeZone $zone): string
    {
        if($zone===null)throw new FirebaseMigrationError('owner_timezone_required_for_calendar_day');
        return $time->setTimezone($zone)->format('Y-m-d');
    }

    private function dateTime(mixed $value): ?string
    {
        if($value===null||$value==='')return null;
        if(is_string($value)&&strlen($value)===10){
            $this->warn('date_only_in_timestamp_column');return Validation::instant($value.'T00:00:00Z');
        }
        $time=FirebaseSnapshot::time($value);
        if(substr($time,26,3)!=='000')$this->warn('timestamp_precision_retained_in_snapshot');
        return Validation::instant(substr($time,0,26).'Z');
    }

    private function money(mixed $value,bool $freeText): ?string
    {
        if($value===null||$value==='')return null;
        if(is_float($value)||is_int($value))$value=$value==0?'0':json_encode($value,JSON_THROW_ON_ERROR);
        if(!is_string($value)||strlen($value)>200)throw new FirebaseMigrationError('invalid_legacy_money');
        if($freeText){
            $amount=PlantFields::parsedPrice($value);
            if($amount===null)$this->warn('wishlist_price_text');
            return $amount;
        }
        try {return Validation::money($value);}
        catch(HttpError $e){
            $amount=PlantFields::parsedPrice($value);
            if($amount===null)throw $e;
            $this->warn('legacy_numeric_format');
            return $amount;
        }
    }

    private function links(array $links,bool $wish): array
    {
        $target=[];
        foreach($links as $link){
            try{
                $url=json_decode(PlantFields::patch(['links'=>[$link]],$wish)['links'],true,8,JSON_THROW_ON_ERROR)[0];
                if(filter_var($url,FILTER_VALIDATE_URL)===false)throw new HttpError(422,'invalid_links');
                if($url!==$link)$this->warn('legacy_link_normalized');
                $target[]=$url;
            }catch(HttpError){$this->warn('legacy_link_retained_in_snapshot');}
        }
        return $target;
    }

    private static function text(mixed $value,int $bytes): string
    {
        if(!is_string($value))throw new FirebaseMigrationError('invalid_text');
        return Validation::text($value,$bytes);
    }

    private static function flag(array $row,string $name): bool
    {
        if(!array_key_exists($name,$row))return false;
        if(!is_bool($row[$name]))throw new FirebaseMigrationError('invalid_legacy_boolean');
        return $row[$name];
    }

    private static function optionalString(mixed $value): ?string
    {
        if($value===null||$value==='')return null;
        if(!is_string($value))throw new FirebaseMigrationError('invalid_photo_reference');
        return $value;
    }

    private static function mappedId(string $id,string $kind): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$id)?$id:
            'fb_'.$kind.'_'.hash('sha256',Validation::json([$kind,$id]));
    }

    private function provenance(?string $sourceId): array
    {
        return ['firebaseSnapshot'=>$this->snapshot->digest,'firebaseSourceId'=>$sourceId];
    }

    public static function rowKey(string $table,array $row): string
    {
        return Validation::json(array_map(static fn(string $column)=>(string)$row[$column],self::KEYS[$table]));
    }

    private function add(string $table,array $row): void
    {
        $key=self::rowKey($table,$row);
        if(isset($this->rows[$table][$key]))throw new FirebaseMigrationError('target_identity_collision',$table);
        if(++$this->targetRows>self::MAX_TARGET_ROWS)throw new FirebaseMigrationError('target_row_budget_exceeded',$table);
        $this->rows[$table][$key]=$row;
    }

    private function warn(string $code): void {$this->warnings[$code]=($this->warnings[$code]??0)+1;}
    private static function jsonObject(array $value): string {return PlantFields::encode((object)$value);}
}
