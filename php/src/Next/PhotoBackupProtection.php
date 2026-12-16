<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Operational permission is independent of pinning availability. Default: preserve files. */
final readonly class PhotoBackupProtection
{
    private function __construct(private bool $enabled) {}
    public static function unavailable(): self { return new self(false); }
    public static function environment():self
    {return new self(getenv('FICUS_PHOTO_DELETION_AUTHORIZATION')==='approved-after-production-gates');}
    public static function isolated(\Ficus\LocalFiles $files): self
    {
        $temp=realpath(sys_get_temp_dir());
        if (getenv('FICUS_SQL_TESTS')!=='isolated' || !$temp
            || dirname($files->root)!==$temp || !preg_match('/^ficus-photo-cleanup-[a-f0-9]{16}$/D',basename($files->root))) {
            throw new \RuntimeException('Isolated cleanup root required');
        }
        return new self(true);
    }
    /** Current locking read: an older RR snapshot must not hide newly committed pins. */
    public function protected(AuthRepository $db,?string $key=null,?string $owner=null,?string $plant=null):bool
    {
        if(!$this->enabled)return true;
        $exportScope=$key!==null?'storage_key=?':'user_id=? AND plant_id=?';
        $args=$key!==null?[$key]:[$owner,$plant];
        if($db->execute("SELECT 1 FROM account_export_pins WHERE $exportScope AND expires_at>UTC_TIMESTAMP(6) LIMIT 1 FOR SHARE",$args)->fetchColumn()!==false)return true;
        $where=$key!==null?'i.storage_key=?':'i.user_id=? AND i.plant_id=?';
        return $db->execute("SELECT i.backup_id FROM photo_backup_items i JOIN photo_backups b ON b.id=i.backup_id WHERE $where AND b.state IN ('ready','verified') LIMIT 1 FOR SHARE",$args)->fetchColumn()!==false;
    }
    /** Capture never takes owner/parent/file locks while holding this fence. */
    public static function fence(AuthRepository $db,callable $work,?callable $blocked=null):mixed
    {
        $name='ficus_photo_fence_'.substr(hash('sha256',(string)$db->pdo->query('SELECT DATABASE()')->fetchColumn()),0,40);
        if((int)$db->execute('SELECT GET_LOCK(?,1)',[$name])->fetchColumn()!==1){if($blocked)return $blocked();throw new \RuntimeException('backup_fence_busy');}
        try{return $work();}finally{$db->execute('SELECT RELEASE_LOCK(?)',[$name]);}
    }
}
