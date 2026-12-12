<?php
declare(strict_types=1);
namespace Ficus\Next;
final class EventRepository
{
    public function __construct(private \PDO $pdo) {}
    public function create(string $owner,string $plant,string $id,string $type,string $at,array $payload=[],bool $deleted=false,array $source=[]): void
    {
        Validation::id($id);
        if (!in_array($type,['watering','fertilizing','soilCheck','checkPostponed'],true)) throw new HttpError(422,'invalid_event');
        $dateOnly=strlen($at)===10;$instant=$dateOnly?null:Validation::instant($at);$day=Validation::day(substr($at,0,10));
        $q=$this->pdo->prepare('INSERT INTO care_events(user_id,plant_id,id,type,source_at,at_kind,occurred_at,event_day,payload,deleted,source_data) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$owner,$plant,$id,$type,$at,$dateOnly?'date':'instant',$instant,$day,Validation::json($payload),(int)$deleted,Validation::json($source)]);
    }
    public function list(string $owner,string $plant,bool $includeDeleted=false): array
    {
        $q=$this->pdo->prepare('SELECT * FROM care_events WHERE user_id=? AND plant_id=?'.($includeDeleted?'':' AND deleted=0').' ORDER BY event_day,id');$q->execute([$owner,$plant]);return $q->fetchAll();
    }
    public function tombstone(string $owner,string $plant,string $id,int $revision): void
    {
        $q=$this->pdo->prepare('UPDATE care_events SET deleted=1,revision=revision+1 WHERE user_id=? AND plant_id=? AND id=? AND revision=?');$q->execute([$owner,$plant,$id,$revision]);
        if ($q->rowCount()!==1) throw new HttpError(409,'event_revision_conflict');
    }
}
