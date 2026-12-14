<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Server-only retention. Current references never expire. */
final readonly class PhotoCleanupPolicy
{
    public function __construct(public int $superseded=86400, public int $detached=86400, public int $uncommitted=86400)
    {
        foreach ([$superseded,$detached,$uncommitted] as $seconds) {
            if ($seconds<1 || $seconds>31536000) throw new \InvalidArgumentException('Invalid photo retention');
        }
    }
    public static function environment(): self
    {
        $values=[];
        foreach (['SUPERSEDED','DETACHED','UNCOMMITTED'] as $name) {
            $v=getenv('FICUS_PHOTO_RETENTION_'.$name);
            if ($v!==false && (!ctype_digit($v) || strlen($v)>8)) throw new \InvalidArgumentException('Invalid photo retention');
            $values[]=$v===false?86400:(int)$v;
        }
        return new self(...$values);
    }
    public function seconds(string $reason): int
    {
        return match($reason) {'superseded'=>$this->superseded,'detached'=>$this->detached,'uncommitted'=>$this->uncommitted,default=>throw new \InvalidArgumentException('Invalid cleanup reason')};
    }
    /** Called within the mutation's existing owner/parent transaction. */
    public static function enqueue(AuthRepository $db,string $owner,string $plant,string $key,string $reason,?string $uploadId=null): void
    {
        $seconds=self::environment()->seconds($reason);
        // A pre-existing erroneous job must not shorten grace after a real mutation.
        $db->execute("INSERT INTO photo_file_jobs(user_id,plant_id,storage_key,reason,source_upload_id,eligible_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP(6)+INTERVAL ? SECOND) ON DUPLICATE KEY UPDATE reason=VALUES(reason),source_upload_id=VALUES(source_upload_id),created_at=UTC_TIMESTAMP(6),eligible_at=GREATEST(eligible_at,VALUES(eligible_at)),state='pending',attempts=0,lease_token=NULL,lease_until=NULL,next_attempt_at=UTC_TIMESTAMP(6),last_error=NULL,completed_at=NULL",[$owner,$plant,$key,$reason,$uploadId,$seconds]);
    }
}
