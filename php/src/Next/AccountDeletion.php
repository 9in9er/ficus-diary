<?php
declare(strict_types=1);
namespace Ficus\Next;

final class AccountDeletion
{
    private const LIVE_MODES=['production','operator','beta'];

    public static function enabled(Config $config): bool
    {
        if(in_array(getenv('FICUS_ACCOUNT_DELETION'),self::LIVE_MODES,true)){
            return getenv('FICUS_SQL_READ_ONLY')==='0' && getenv('FICUS_SQL_TESTS')===false
                && $config->unixSocket!==null && !str_starts_with($config->database,'ficus_test_');
        }
        return getenv('FICUS_ACCOUNT_DELETION')==='isolated'
            && getenv('FICUS_SQL_TESTS')==='isolated'
            && in_array($config->host,['127.0.0.1','localhost'],true)
            && preg_match('/^ficus_(?:test|frontend)_[a-f0-9]+$/D',$config->database)===1;
    }

    public static function requireApproval(string $owner): void
    {
        $mode=getenv('FICUS_ACCOUNT_DELETION');
        if(in_array($mode,['beta-init','beta-recovery','beta-locked','operator-recovery'],true))throw new \RuntimeException('Offline restore');
        if(!in_array($mode,['operator','beta'],true))return;
        $approved=(new DeletionJournal())->entries(null,true);
        if(!isset($approved[bin2hex(self::digest($owner))]))throw new \RuntimeException('Deletion approval required');
    }

    private const PREFIX='ficus-account-deletion-v1:';

    public static function digest(string $owner): string
    {
        return hash('sha256',self::PREFIX.$owner,true);
    }

    /** Caller holds the policy, owner and current session locks. */
    public static function request(AuthRepository $db,string $owner): void
    {
        self::protectAdmin($db,$owner);
        if(in_array(getenv('FICUS_ACCOUNT_DELETION'),self::LIVE_MODES,true)){
            // Once durable this is an accepted request, even if COMMIT loses its connection.
            (new DeletionJournal())->entries(bin2hex(self::digest($owner)));
        }
        self::enqueue($db,$owner);
    }

    private static function protectAdmin(AuthRepository $db,string $owner): void
    {
        if($db->execute("SELECT role FROM users WHERE id=?",[$owner])->fetchColumn()==='admin'
            &&(int)$db->execute("SELECT COUNT(*) FROM users WHERE role='admin' AND status='active'")->fetchColumn()<=1){
            throw new HttpError(409,'last_admin');
        }
    }

    private static function enqueue(AuthRepository $db,string $owner): void
    {
        $db->execute('INSERT INTO account_deletions(owner_digest,user_id) VALUES (?,?)',[self::digest($owner),$owner]);
        $db->execute("UPDATE users SET status='deleting',password_hash=NULL WHERE id=?",[$owner]);
        $db->invalidate($owner);
        $db->execute('DELETE FROM invitations WHERE email_normalized=(SELECT email_normalized FROM users WHERE id=?)',[$owner]);
    }

    /** Both directions matter: a stale ledger must never authorize a restore. */
    private static function missing(AuthRepository $db,DeletionJournal $journal): array
    {
        $remaining=$journal->entries();
        $rows=$db->execute("SELECT d.owner_digest,d.user_id,d.phase,u.status,u.password_hash IS NULL AS cleared
            FROM account_deletions d LEFT JOIN users u ON u.id=d.user_id");
        foreach($rows as $row){
            $digest=bin2hex($row['owner_digest']);
            $owner=$row['user_id'];
            if(!isset($remaining[$digest])||($row['phase']==='done')!==($owner===null)
                ||($owner!==null&&($row['status']!=='deleting'||!$row['cleared']||self::digest($owner)!==$row['owner_digest']))){
                throw new \RuntimeException('Deletion reconciliation conflict');
            }
            unset($remaining[$digest]);
        }
        return $remaining;
    }

    public static function assertReady(AuthRepository $db,DeletionJournal $journal): void
    {
        if(self::missing($db,$journal))throw new \RuntimeException('Deletion replay required');
        if($db->execute("SELECT 1 FROM account_deletions WHERE phase='done' LIMIT 1")->fetchColumn()
            &&$db->execute("SELECT 1 FROM users u JOIN account_deletions d
                ON d.owner_digest=UNHEX(SHA2(CONCAT(CAST(? AS BINARY),u.id),256)) WHERE d.phase='done' LIMIT 1",[self::PREFIX])->fetchColumn()){
            throw new \RuntimeException('Restore conflict');
        }
    }

    /** Rebuild lost requests only. Existing 016 cursors and leases survive retries. */
    public static function replay(AuthRepository $db,DeletionJournal $journal,int $limit): int
    {
        return Connection::transaction($db->pdo,static function()use($db,$journal,$limit){
            $db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
            $missing=self::missing($db,$journal);
            if(!$missing)return 0;
            $owners=[];
            foreach($db->execute('SELECT id FROM users') as $row){
                $digest=bin2hex(self::digest($row['id']));
                if(isset($missing[$digest]))$owners[$digest]=$row['id'];
            }
            $page=array_slice($missing,0,$limit,true);
            foreach($page as $digest=>$_){
                $owner=$owners[$digest]??null;
                if($owner===null){
                    // The snapshot may predate registration itself.
                    $db->execute("INSERT INTO account_deletions(owner_digest,phase,completed_at) VALUES (?,'done',UTC_TIMESTAMP(6))",[hex2bin($digest)]);
                    continue;
                }
                $db->user($owner,true);
                self::protectAdmin($db,$owner);
                self::enqueue($db,$owner);
            }
            return count($page);
        });
    }

    /** A pre-queue hard delete kept the exact local keys in its intent. */
    public static function heldReference(AuthRepository $db,string $owner,string $plant,string $key): bool
    {
        return $db->execute("SELECT 1 FROM file_cleanup_intents WHERE owner_id=? AND plant_id=?
            AND (BINARY JSON_UNQUOTE(JSON_EXTRACT(reference_snapshot,'$.photoKey'))=?
              OR BINARY JSON_UNQUOTE(JSON_EXTRACT(reference_snapshot,'$.photoThumbKey'))=?) LIMIT 1",[$owner,$plant,$key,$key])->fetchColumn()!==false;
    }
}
