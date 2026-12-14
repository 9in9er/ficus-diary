<?php
declare(strict_types=1);
namespace Ficus\Next;
use Ficus\LocalFiles;

/** A bounded CLI pass, not a scheduler. This mutex only excludes other maintenance passes. */
final readonly class PhotoMaintenance
{
    public function __construct(private AuthRepository $db,private LocalFiles $files,private PhotoBackupProtection $guard,private PhotoLifecycleCursor $cursors) {}
    public function run(?string $owner=null,bool $apply=false,int $batch=100,int $seconds=30,?string $cursor=null):array
    {
        if($batch<1||$batch>500||$seconds<1||$seconds>300)throw new \InvalidArgumentException('Invalid maintenance bounds');if($owner!==null)Validation::id($owner);
        $scope=hash('sha256',$this->files->root.'|maintenance|'.($owner??'*'));$positions=$this->cursors->decode($scope,$cursor);$deadline=microtime(true)+$seconds;
        $name='ficus_photo_maintenance_'.substr(hash('sha256',(string)$this->db->pdo->query('SELECT DATABASE()')->fetchColumn()),0,36);
        if((int)$this->db->execute('SELECT GET_LOCK(?,0)',[$name])->fetchColumn()!==1)return ['busy'=>true,'dry_run'=>!$apply,'stages'=>[],'cursor'=>$cursor];
        try{
            $stages=[];$lifecycle=new PhotoLifecycle($this->db,$this->files,PhotoCleanupPolicy::environment(),$this->guard,$this->cursors);
            foreach(['tickets','drafts','files','execute','finalize'] as $stage){$left=(int)floor($deadline-microtime(true));if($left<1)break;
                $stages[$stage]=$stage==='execute'?(new PhotoCleanup($this->db,$this->files,PhotoCleanupPolicy::environment(),$this->guard))->run($owner,$apply,$batch,$left):$lifecycle->run($stage,$owner,$apply,$batch,$left,$positions[$stage]??null,$batch);
                if($stage!=='execute')$positions[$stage]=$stages[$stage]['cursor'];
            }
            return ['busy'=>false,'dry_run'=>!$apply,'stages'=>$stages,'cursor'=>$this->cursors->encode($scope,$positions)];
        }finally{$this->db->execute('SELECT RELEASE_LOCK(?)',[$name]);}
    }
    public static function schedule():array
    {
        $out=[];foreach(['lifecycle'=>3600,'inventory'=>604800] as $name=>$default){$v=getenv('FICUS_PHOTO_'.strtoupper($name).'_INTERVAL_SECONDS');if($v!==false&&(!ctype_digit($v)||(int)$v<60||(int)$v>31536000))throw new \InvalidArgumentException('Invalid maintenance interval');$out[$name.'_seconds']=$v===false?$default:(int)$v;}
        return $out+['installed'=>false,'database_backup_scheduler'=>false];
    }
}
