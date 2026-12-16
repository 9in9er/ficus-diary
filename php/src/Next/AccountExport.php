<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

final readonly class AccountExport
{
    public function __construct(private AuthRepository $db,private SessionRepository $sessions,private \Closure $storage) {}

    public function prepare(string $sid,string $owner,bool $photos):array
    {
        $deadline=microtime(true)+120;
        $lock='ficus_export_'.substr(hash('sha256',(string)$this->db->execute('SELECT DATABASE()')->fetchColumn()),0,40);
        if((int)$this->db->execute('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)throw new HttpError(429,'export_busy',15);
        $release=fn()=>$this->db->execute('SELECT RELEASE_LOCK(?)',[$lock])->closeCursor();
        $id=random_bytes(16);
        $json=$archive=null;
        $transfer=false;
        try {
            $json=new ExportFile(64*1024*1024,$deadline);
            $capture=fn()=>$this->snapshot($json,$owner,$photos?$id:null);
            $references=$photos?PhotoBackupProtection::fence($this->db,$capture,static fn()=>throw new HttpError(429,'export_busy',15)):$capture();
            $output=$json;
            if($photos){
                try {
                    $files=$references?($this->storage)():null;
                    $archive=new ExportFile($this->archiveLimit(),$deadline);
                    $zip=new ExportZip($archive);
                    $this->photoManifest($json,$references,$owner,$files,$zip);
                    $length=$json->size();
                    rewind($json->stream);
                    if(!$zip->add('data.json',$json->stream,$length))throw new HttpError(503,'export_storage_unavailable');
                    $zip->finish();
                    $output=$archive;
                } finally {
                    $this->db->execute('DELETE FROM account_export_pins WHERE export_id=?',[$id]);
                }
                $json->close();
            } else {
                $this->photoManifest($json,$references,$owner,null,null);
            }
            $guard=function()use($sid,$owner,$output):void{
                $output->checkpoint();
                if($this->sessions->resolve($sid)['user_id']!==$owner)throw new HttpError(401,'unauthorized');
            };
            $guard();
            $length=$output->size();
            if(!rewind($output->stream))throw new HttpError(503,'export_storage_unavailable');
            $extension=$photos?'zip':'json';
            $transfer=true;
            return ['stream'=>$output->stream,'length'=>$length,'guard'=>$guard,'release'=>$release,'headers'=>[
                'Content-Type'=>$photos?'application/zip':'application/json; charset=utf-8',
                'Content-Disposition'=>'attachment; filename="ficus-data.'.$extension.'"',
                'X-Accel-Buffering'=>'no',
            ]];
        } finally {
            if(!$transfer){
                $json?->close();
                $archive?->close();
                $release();
            }
        }
    }

    private function archiveLimit():int
    {
        $configured=getenv('FICUS_EXPORT_MAX_BYTES');
        if($configured===false)return 512*1024*1024;
        if(!ctype_digit($configured)||(int)$configured<1024*1024||(int)$configured>2000000000)throw new HttpError(503,'export_storage_unavailable');
        return (int)$configured;
    }

    private function snapshot(ExportFile $json,string $owner,?string $export):array
    {
        if($export!==null)$this->db->execute('DELETE FROM account_export_pins WHERE expires_at<=UTC_TIMESTAMP(6) LIMIT 5000');
        $this->db->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        return Connection::transaction($this->db->pdo,function()use($json,$owner,$export):array{
            if(($this->db->user($owner)['status']??null)!=='active')throw new HttpError(401,'unauthorized');
            $captureDeadline=microtime(true)+25;
            $settings=(new SettingsRepository($this->db->pdo))->get($owner);
            $now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
            $zone=new \DateTimeZone($settings['timezone']??'UTC');
            $retired=(int)$this->db->execute("SELECT COUNT(*) FROM care_retired_events e JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id
                WHERE e.user_id=? AND p.publication_state='published'",[$owner])->fetchColumn();
            $header=['formatVersion'=>1,'exportedAt'=>$now->format('Y-m-d\TH:i:s.u\Z'),
                'settings'=>['timezone'=>$zone->getName(),'preferences'=>(object)($settings['preferences']??[])],
                'historyCoverage'=>['deletedEventsIncluded'=>false,'retiredEventCount'=>$retired,
                    'retention'=>CareRetentionPolicy::environment()->coverage($now->setTimezone($zone)),
                    'limitations'=>['only_retained_events','older_imports_may_be_incomplete','unpublished_drafts_excluded','legacy_care_logs_may_overlap_events']]];
            $json->write(substr(Validation::json($header),0,-1).',"plants":[');
            $references=[];
            $count=0;
            $plants=PlantRepository::COLUMNS." FROM plants WHERE user_id=? AND publication_state='published' ORDER BY id LIMIT 5001";
            foreach($this->rows($plants,$owner,$captureDeadline) as $p){
                if(++$count>5000)throw new HttpError(413,'export_too_large');
                if($p['photo_key']!==null||$p['photo_thumb_key']!==null)$references[$p['id']]=[$p['photo_key'],$p['photo_thumb_key'],$p['external_photo_url']];
                $this->item($json,$count===1,$this->plant($p));
            }
            $join=" JOIN plants p ON p.user_id=e.user_id AND p.id=e.plant_id WHERE e.user_id=? AND p.publication_state='published'";
            $json->write('],"notes":[');
            $first=true;
            foreach($this->rows('e.id,e.plant_id,e.body,e.created_at,e.ordinal FROM notes e'.$join.' ORDER BY e.plant_id,e.ordinal,e.id',$owner,$captureDeadline) as $n){
                $this->item($json,$first,['id'=>$n['id'],'plantId'=>$n['plant_id'],'text'=>$n['body'],'createdAt'=>AuthRepository::iso($n['created_at']),'ordinal'=>(int)$n['ordinal']]);
                $first=false;
            }
            $json->write('],"careEvents":[');
            $first=true;
            $events='e.id,e.plant_id,e.type,e.source_at,e.at_kind,e.occurred_at,e.event_day,e.source_valid,'.CareRead::payload().' AS payload FROM care_events e';
            foreach($this->rows($events.$join.' AND e.deleted=0 ORDER BY e.plant_id,e.id',$owner,$captureDeadline) as $e){
                $this->item($json,$first,['id'=>$e['id'],'plantId'=>$e['plant_id'],'type'=>$e['type'],'at'=>$e['source_at'],'atKind'=>$e['at_kind'],
                    'occurredAt'=>AuthRepository::iso($e['occurred_at']),'day'=>$e['event_day'],'validSource'=>(bool)$e['source_valid'],
                    'payload'=>json_decode($e['payload'],false,512,JSON_THROW_ON_ERROR)]);
                $first=false;
            }
            $json->write('],"photos":[');
            if($export!==null)$this->pin($owner,$export,$references);
            return $references;
        });
    }

    private function rows(string $sql,string $owner,float $deadline):\Generator
    {
        // PDO normally buffers every matching row, including long notes.
        $this->db->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        $query=null;
        try {
            $query=$this->db->execute('SELECT /*+ MAX_EXECUTION_TIME(8000) */ '.$sql,[$owner]);
            while($row=$query->fetch()){
                if(microtime(true)>=$deadline)throw new HttpError(503,'export_timeout');
                yield $row;
            }
        } catch(\PDOException $error){
            if((int)($error->errorInfo[1]??0)===3024)throw new HttpError(503,'export_timeout');
            throw $error;
        } finally {
            $query?->closeCursor();
            $this->db->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
        }
    }

    private function plant(array $p):array
    {
        $decode=static fn(?string $value)=>$value===null?null:json_decode($value,false,512,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        $care=$decode($p['care_state']);
        $legacy=[];
        if($p['care_history_version']===null){
            $legacy=array_intersect_key((array)$care,array_fill_keys(['wateringLog','fertilizingLog','soilCheckLog'],true));
        }
        return ['id'=>$p['id'],'name'=>$p['name'],'description'=>$p['description'],'links'=>$decode($p['links']),
            'price'=>$p['price'],'priceRaw'=>$decode($p['price_raw']),'salePrice'=>$p['sale_price'],
            'acquiredAt'=>$p['acquired_at'],'soldAt'=>$p['sold_at'],'deletedAt'=>AuthRepository::iso($p['deleted_at']),'createdAt'=>AuthRepository::iso($p['created_at']),
            'isWishlisted'=>(bool)$p['is_wishlisted'],'hidden'=>(bool)$p['hidden'],'pinned'=>(bool)$p['pinned'],'replanted'=>(bool)$p['replanted'],
            'wateringSettings'=>$decode($p['watering_settings']),'wateringCheckOverride'=>$decode($p['watering_check_override']),
            'legacyCareLogs'=>(object)$legacy,'careHistoryVersion'=>$p['care_history_version'],'externalPhotoUrl'=>$p['external_photo_url']];
    }

    private function pin(string $owner,string $export,array $references):void
    {
        foreach(array_chunk($references,100,true) as $batch){
            $marks=$values=[];
            foreach($batch as $plant=>[$key,$thumb,$external]){
                if(!$this->exportable($owner,(string)$plant,$key,$thumb,$external))continue;
                $marks[]='(?,?,?,?,UTC_TIMESTAMP(6)+INTERVAL 5 MINUTE)';
                array_push($values,$export,$key,$owner,(string)$plant);
            }
            if($marks)$this->db->execute('INSERT INTO account_export_pins(export_id,storage_key,user_id,plant_id,expires_at) VALUES '.implode(',',$marks),$values);
        }
    }

    private function exportable(string $owner,string $plant,?string $key,?string $thumb,?string $external):bool
    {
        return $external===null&&$key!==null&&$key!==$thumb&&preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D',$plant)&&LocalFiles::owns($owner,$plant,$key);
    }

    private function photoManifest(ExportFile $json,array $references,string $owner,?LocalFiles $files,?ExportZip $zip):void
    {
        $first=true;
        foreach($references as $plant=>[$key,$thumb,$external]){
            $plant=(string)$plant;
            $item=['plantId'=>$plant,'status'=>$zip===null?'not_requested':'unavailable'];
            if($zip!==null&&$this->exportable($owner,$plant,$key,$thumb,$external)){
                $opened=null;
                try{$opened=$files->openRead($key);}catch(\RuntimeException|\Ficus\ApiError){}
                if($opened!==null){
                    try{
                        $name='photos/'.hash('sha256',$plant).'.webp';
                        if($zip->add($name,$opened['stream'],$opened['length']))$item=['plantId'=>$plant,'status'=>'included','file'=>$name,'bytes'=>$opened['length']];
                    }finally{fclose($opened['stream']);}
                }
            }
            $this->item($json,$first,$item);
            $first=false;
        }
        $json->write("]}\n");
    }

    private function item(ExportFile $json,bool $first,array $item):void
    {
        $json->write(($first?'':',').Validation::json($item));
    }
}
