<?php
declare(strict_types=1);
namespace Ficus\Next;

final class AccountDeletion
{
    public static function enabled(Config $config): bool
    {
        return getenv('FICUS_ACCOUNT_DELETION')==='isolated'
            && getenv('FICUS_SQL_TESTS')==='isolated'
            && in_array($config->host,['127.0.0.1','localhost'],true)
            && preg_match('/^ficus_(?:test|frontend)_[a-f0-9]+$/D',$config->database)===1;
    }

    public static function digest(string $owner): string
    {
        return hash('sha256','ficus-account-deletion-v1:'.$owner,true);
    }

    /** Caller holds the policy, owner and current session locks. */
    public static function request(AuthRepository $db,string $owner): void
    {
        if($db->execute("SELECT role FROM users WHERE id=?",[$owner])->fetchColumn()==='admin'
            &&(int)$db->execute("SELECT COUNT(*) FROM users WHERE role='admin' AND status='active'")->fetchColumn()<=1){
            throw new HttpError(409,'last_admin');
        }
        $db->execute('INSERT INTO account_deletions(owner_digest,user_id) VALUES (?,?)',[self::digest($owner),$owner]);
        $db->execute("UPDATE users SET status='deleting',password_hash=NULL WHERE id=?",[$owner]);
        $db->invalidate($owner);
    }

    /** A pre-queue hard delete kept the exact local keys in its intent. */
    public static function heldReference(AuthRepository $db,string $owner,string $plant,string $key): bool
    {
        return $db->execute("SELECT 1 FROM file_cleanup_intents WHERE owner_id=? AND plant_id=?
            AND (BINARY JSON_UNQUOTE(JSON_EXTRACT(reference_snapshot,'$.photoKey'))=?
              OR BINARY JSON_UNQUOTE(JSON_EXTRACT(reference_snapshot,'$.photoThumbKey'))=?) LIMIT 1",[$owner,$plant,$key,$key])->fetchColumn()!==false;
    }
}
