<?php
declare(strict_types=1);
namespace Ficus\Next;
final class NoteRepository
{
    public function __construct(private \PDO $pdo) {}
    public function create(string $owner,string $plant,string $id,string $text,int $ordinal,array $source=[],?string $createdAt=null,int $maxBytes=4096): void
    {
        if(!(new PlantRepository($this->pdo))->get($owner,$plant))throw new HttpError(404,'not_found');
        Validation::text($id,128);Validation::text($text,$maxBytes);if ($ordinal<0) throw new HttpError(422,'invalid_ordinal');
        $q=$this->pdo->prepare('INSERT INTO notes(user_id,plant_id,id,body,ordinal,source_data,created_at) VALUES (?,?,?,?,?,?,?)');$q->execute([$owner,$plant,$id,$text,$ordinal,Validation::json($source),$createdAt===null?null:Validation::instant($createdAt)]);
    }
    public function list(string $owner,string $plant): array
    {
        $q=$this->pdo->prepare("SELECT id,body,created_at,ordinal,revision FROM notes n WHERE user_id=? AND plant_id=? AND EXISTS (SELECT 1 FROM plants p WHERE p.user_id=n.user_id AND p.id=n.plant_id AND p.publication_state='published') ORDER BY ordinal,id");$q->execute([$owner,$plant]);return $q->fetchAll();
    }
}
