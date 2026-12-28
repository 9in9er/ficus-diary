<?php
declare(strict_types=1);
use Ficus\Next\{AccountDeletion,DeletionJournal};

// Only included by the disposable SQL suite. Keep both stores outside the photo tree.
$journalDir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-ledger-'.bin2hex(random_bytes(8));
$witnessDir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-witness-'.bin2hex(random_bytes(8));
mkdir($journalDir,0700);
mkdir($witnessDir,0700);
$settings=[
    'FICUS_DELETION_JOURNAL_DIR'=>realpath($journalDir),
    'FICUS_DELETION_WITNESS_DIR'=>realpath($witnessDir),
    'FICUS_DELETION_KEY_BASE64'=>base64_encode(random_bytes(32)),
    'FICUS_AUTH_KEY_BASE64'=>base64_encode($security->key),
    'FICUS_ACCOUNT_DELETION'=>'production',
];
$saved=[];
foreach($settings as $name=>$value){
    $saved[$name]=getenv($name);
    putenv("$name=$value");
}
try {
    check(!AccountDeletion::enabled($config),'production switch cannot grant production permissions to loopback tests');
    $journal=new DeletionJournal();
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'missing journal blocks restore');
    $journal->initialize();
    AccountDeletion::assertReady($db,$journal);
    $log=$journalDir.DIRECTORY_SEPARATOR.'requests.ledger';
    $heads=$witnessDir.DIRECTORY_SEPARATOR.'heads.ledger';
    $empty=file_get_contents($log);
    $done='fixture_restore_done';
    $pending='fixture_restore_pending';
    $crash='fixture_restore_interrupted';
    $sessions=[];
    foreach([$done,$pending,$crash] as $id)$sessions[$id]=$makeDeletionOwner($id);
    $repo->create($done,'restore_plant','Synthetic plant');
    $key=$makeDeletionFile($done,'restore_plant');
    $db->execute("UPDATE plants SET photo_key=? WHERE user_id=?",[$key,$done]);
    $db->execute('CREATE TEMPORARY TABLE snapshot_users AS SELECT * FROM users WHERE id IN (?,?,?)',[$done,$pending,$crash]);
    $db->execute('CREATE TEMPORARY TABLE snapshot_sessions AS SELECT * FROM sessions WHERE user_id IN (?,?,?)',[$done,$pending,$crash]);
    $admin=$db->execute("SELECT id FROM users WHERE role='admin' AND status='active' LIMIT 1")->fetchColumn();
    $accept=static function(string $id,bool $commit)use($pdo,$db){
        $pdo->beginTransaction();
        try {
            $db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
            $db->user($id,true);
            AccountDeletion::request($db,$id);
            if($commit)$pdo->commit();
        } finally { if($pdo->inTransaction())$pdo->rollBack(); }
    };
    check(is_string($admin),'synthetic active administrator exists');
    rejects(fn()=>$accept($admin,true),'last administrator denied before journal acceptance',409);
    check(!$journal->entries(),'rejected request leaves no external mark');
    $accept($done,true);
    $accept($pending,true);
    $accept($crash,false);
    check(count($journal->entries())===3&&$db->user($crash)['status']==='active','durable acceptance survives a rolled back transaction');
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'traffic blocked until interrupted acceptance is reconciled');
    check(AccountDeletion::replay($db,$journal,10)===1&&AccountDeletion::replay($db,$journal,10)===0,'replay closes the commit gap exactly once');
    $finish=static function()use($deletionWorker,$done,$ageDeletionJobs){
        for($i=0;$i<50;$i++){
            $page=$deletionWorker()->run($done,5);
            if($page['phase']==='cleanup')$ageDeletionJobs($done);
            if($page['phase']==='done')return;
        }
        throw new RuntimeException('Restored worker failed to drain');
    };
    $finish();
    check(!$db->user($done)&&!is_file($deletionFiles->path($key)),'synthetic SQL and file deletion completes');

    // Restore pre-request identities, credentials, sessions and matching photo.
    $db->execute('DELETE FROM account_deletions WHERE owner_digest IN (?,?,?)',array_map(AccountDeletion::digest(...),[$done,$pending,$crash]));
    $db->execute('INSERT INTO users SELECT * FROM snapshot_users WHERE id=?',[$done]);
    $db->execute('UPDATE users u JOIN snapshot_users s ON u.id=s.id SET u.status=s.status,u.password_hash=s.password_hash,u.auth_version=s.auth_version');
    $db->execute('INSERT INTO sessions SELECT * FROM snapshot_sessions');
    $repo->create($done,'restore_plant','Synthetic plant');
    file_put_contents($deletionFiles->path($key,true),$source);
    $db->execute('UPDATE plants SET photo_key=? WHERE user_id=?',[$key,$done]);
    $current=file_get_contents($log);
    file_put_contents($log,$empty);
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'independent witness rejects clean truncation to an old valid prefix');
    file_put_contents($log,substr_replace($current,'!',68,1));
    rejects(fn()=>AccountDeletion::replay($db,$journal,10),'corrupted ledger blocks replay');
    file_put_contents($log,$current);
    $savedHeads=file_get_contents($heads);
    unlink($heads);
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'missing freshness witness blocks restore');
    // Simulate recovery of the independent witness from its current protected copy.
    file_put_contents($heads,$savedHeads);
    chmod($heads,0600);
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'snapshot before pending and completed requests remains offline');
    check(AccountDeletion::replay($db,$journal,1)===1,'bounded replay survives interruption');
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'partial restore remains offline');
    check(AccountDeletion::replay($db,$journal,10)===2,'both pending and completed requests rebuilt from independent journal');
    AccountDeletion::assertReady($db,$journal);
    foreach($sessions as $id=>$session){
        check($db->user($id)['status']==='deleting'&&$db->user($id)['password_hash']===null,'restored account locked');
        rejects(fn()=>$authSessions->resolve($session['token']),'restored session revoked',401);
        check(!str_contains($current,$id)&&!str_contains($current,'@')&&!str_contains($current,$session['token']),'journal omits raw identity and credentials');
    }
    $pdo->beginTransaction();
    try {
        $db->execute("UPDATE account_deletions SET user_id=NULL,phase='done',completed_at=UTC_TIMESTAMP(6) WHERE user_id=?",[$done]);
        $db->execute("UPDATE users SET status='active' WHERE id=?",[$done]);
        rejects(fn()=>AccountDeletion::assertReady($db,$journal),'restored live identity conflicts with completed mark');
    } finally { $pdo->rollBack(); }
    $finish();
    check(!is_file($deletionFiles->path($key))&&$db->user($foreign)['status']==='active'
        &&$admin&&$db->user($admin)['status']==='active','restored photo removed with second account and admin intact');
    AccountDeletion::assertReady($db,$journal);
} finally {
    foreach($saved as $name=>$value)putenv($value===false?$name:"$name=$value");
    foreach([$journalDir,$witnessDir] as $dir){
        foreach(glob($dir.DIRECTORY_SEPARATOR.'*.ledger') as $path)unlink($path);
        rmdir($dir);
    }
}
