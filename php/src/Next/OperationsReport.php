<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

final readonly class OperationsReport
{
    public function __construct(private AuthRepository $db, private ?LocalFiles $files, private PhotoLifecycleCursor $cursors) {}

    public function read(): array
    {
        $queues=$this->db->execute("SELECT
            (SELECT COUNT(*) FROM photo_uploads WHERE state IN ('issued','uploaded','prepared') AND expires_at<=UTC_TIMESTAMP(6)) expired_uploads,
            (SELECT COUNT(*) FROM photo_file_jobs WHERE state='pending' AND eligible_at<=UTC_TIMESTAMP(6) AND next_attempt_at<=UTC_TIMESTAMP(6)) due_jobs,
            (SELECT COUNT(*) FROM photo_file_jobs WHERE state='leased' AND lease_until<=UTC_TIMESTAMP(6)) expired_leases,
            (SELECT COUNT(*) FROM account_deletions WHERE phase<>'done') account_requests,
            (SELECT COUNT(*) FROM account_deletions WHERE last_error IS NOT NULL) account_errors,
            (SELECT COUNT(*) FROM photo_backups WHERE last_error IS NOT NULL) backup_errors,
            (SELECT COUNT(*) FROM photo_backup_items i JOIN photo_backups b ON b.id=i.backup_id
                WHERE b.state IN ('ready','verified')) backup_items,
            (SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.tables
                WHERE table_schema=DATABASE()) db_estimated_bytes")->fetch();

        $mail=$this->db->execute("SELECT COUNT(IF(state='pending',1,NULL)) pending,
            COUNT(IF(state='leased',1,NULL)) leased,
            COUNT(IF(state='leased' AND lease_until<=UTC_TIMESTAMP(6),1,NULL)) expired_leases,
            COUNT(IF(state='failed',1,NULL)) failed,
            MAX(IF(state='failed',created_at,NULL)) latest_failed_created_utc
            FROM mail_outbox WHERE state IN ('pending','leased','failed')")->fetch();
        $jobs=$this->db->execute("SELECT COUNT(IF(state='pending',1,NULL)) pending,
            COUNT(IF(state='leased',1,NULL)) leased,
            COUNT(IF(state='diagnostic',1,NULL)) diagnostic,
            MAX(IF(state='diagnostic',created_at,NULL)) latest_diagnostic_created_utc,
            COUNT(IF(state='pending' AND attempts>0,1,NULL)) retries
            FROM photo_file_jobs WHERE state<>'done'")->fetch();

        $queues+=['mail'=>$mail,'cleanup'=>$jobs,'hosting_quota_bytes'=>null];
        if ($this->files===null) {
            return $queues+['storage_available'=>false,'partition_free_bytes'=>null,
                'inventory'=>['complete'=>false,'file_bytes'=>null]];
        }
        $audit=new PhotoStorageAudit($this->db,$this->files,$this->cursors);
        $deadline=microtime(true)+12;
        $cursor=null;
        $inventory=[];
        do {
            $page=$audit->run('files',null,100,2,$cursor);
            foreach ($page as $key=>$value) {
                if (is_int($value)) $inventory[$key]=($inventory[$key]??0)+$value;
            }
            $cursor=$page['cursor'];
        } while ($cursor!==null && microtime(true)<$deadline);
        $inventory['complete']=$page['complete'];
        $free=@disk_free_space($this->files->root);
        return $queues+[
            'storage_available'=>true,'inventory'=>$inventory,
            'storage_readable'=>is_readable($this->files->root),
            'storage_writable'=>is_writable($this->files->root),
            'partition_free_bytes'=>$free===false?null:(int)$free,
        ];
    }
}
