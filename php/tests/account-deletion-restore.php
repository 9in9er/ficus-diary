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
    'FICUS_DELETION_OPERATOR_EPOCH'=>'',
    'FICUS_DELETION_OPERATOR_PUBLIC_BASE64'=>'',
];
$saved=[];
foreach($settings as $name=>$value){
    $saved[$name]=getenv($name);
    putenv("$name=$value");
}
try {
    check(!AccountDeletion::enabled($config),'production switch cannot grant production permissions to loopback tests');
    $betaDir=$journalDir.DIRECTORY_SEPARATOR.'beta';
    mkdir($betaDir,0700);
    putenv('FICUS_DELETION_JOURNAL_DIR='.realpath($betaDir));
    putenv('FICUS_DELETION_WITNESS_DIR');
    putenv('FICUS_ACCOUNT_DELETION=beta-init');
    $beta=new DeletionJournal();
    $beta->initialize();
    $requests=$betaDir.DIRECTORY_SEPARATOR.'requests.ledger';
    $localHeads=$betaDir.DIRECTORY_SEPARATOR.'heads.ledger';
    $genesis=file_get_contents($requests);
    putenv('FICUS_ACCOUNT_DELETION=beta');
    $member='fixture_beta_restore';
    $oldSession=$makeDeletionOwner($member);
    $db->execute('CREATE TEMPORARY TABLE beta_user AS SELECT * FROM users WHERE id=?',[$member]);
    $db->execute('CREATE TEMPORARY TABLE beta_session AS SELECT * FROM sessions WHERE user_id=?',[$member]);
    $pdo->beginTransaction();
    $db->execute('SELECT id FROM auth_policy WHERE id=1 FOR UPDATE');
    $db->user($member,true);
    AccountDeletion::request($db,$member);
    $pdo->commit();
    check(count($beta->entries())===1,'beta accepts without operator or independent volume');
    rejects(fn()=>AccountDeletion::requireApproval($foreign),'beta worker requires a matching request');
    $finish=static function(string $id)use($deletionWorker,$ageDeletionJobs){
        for($i=0;$i<50;$i++){
            $step=$deletionWorker()->run($id,5);
            if($step['phase']==='cleanup')$ageDeletionJobs($id);
            if($step['phase']==='done')return;
        }
        throw new RuntimeException('Restored worker failed to drain');
    };
    $finish($member);
    check(!$db->user($member)&&$deletionWorker()->run($member,5)['phase']==='done','beta worker completes and retries safely');
    $factory=require dirname(__DIR__).'/next-bootstrap.php';
    check($factory($config) instanceof \Ficus\Next\Api,'beta HTTP permits a reconciled database');
    $db->execute('DELETE FROM account_deletions WHERE owner_digest=?',[AccountDeletion::digest($member)]);
    $db->execute('INSERT INTO users SELECT * FROM beta_user');
    $db->execute('INSERT INTO sessions SELECT * FROM beta_session');
    rejects(fn()=>$factory($config),'beta HTTP blocks a stale SQL snapshot');
    $latest=file_get_contents($requests);
    $latestHeads=file_get_contents($localHeads);
    file_put_contents($requests,$genesis);
    rejects(fn()=>AccountDeletion::replay($db,new DeletionJournal(),10),'beta detects a truncated local ledger');
    file_put_contents($localHeads,$genesis);
    // Both files match the old database. Only an external maintenance decision distinguishes this case.
    AccountDeletion::assertReady($db,new DeletionJournal());
    putenv('FICUS_ACCOUNT_DELETION=beta-locked');
    rejects(fn()=>$factory($config),'beta full rollback stays offline even with matching old SQL and ledgers');
    rejects(fn()=>AccountDeletion::replay($db,new DeletionJournal(),10),'beta full rollback cannot authorize replay');
    putenv('FICUS_ACCOUNT_DELETION=beta-recovery');
    file_put_contents($requests,$latest);
    file_put_contents($localHeads,$latestHeads);
    $beta=new DeletionJournal();
    rejects(fn()=>$beta->initialize(),'beta recovery cannot initialize');
    check(AccountDeletion::replay($db,$beta,1)===1&&AccountDeletion::replay($db,$beta,1)===0,'beta selective replay is idempotent');
    AccountDeletion::assertReady($db,$beta);
    rejects(fn()=>$factory($config),'beta recovery keeps HTTP offline after reconciliation');
    rejects(fn()=>$authSessions->resolve($oldSession['token']),'beta restored session revoked',401);
    putenv('FICUS_ACCOUNT_DELETION=beta');
    check($factory($config) instanceof \Ficus\Next\Api,'beta HTTP reopens after replay');
    $finish($member);
    AccountDeletion::assertReady($db,$beta);
    check(!$db->user($member)&&$db->user($foreign)['status']==='active','beta restored account purged without affecting other owners');
    $db->execute('DELETE FROM account_deletions WHERE owner_digest=?',[AccountDeletion::digest($member)]);
    foreach(['FICUS_DELETION_JOURNAL_DIR','FICUS_DELETION_WITNESS_DIR','FICUS_ACCOUNT_DELETION'] as $name)putenv("$name=".$settings[$name]);
    $journal=new DeletionJournal();
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'missing journal blocks restore');
    $journal->initialize();
    AccountDeletion::assertReady($db,$journal);
    $log=$journalDir.DIRECTORY_SEPARATOR.'requests.ledger';
    $heads=$witnessDir.DIRECTORY_SEPARATOR.'heads.ledger';
    $empty=file_get_contents($log);
    $originalHeads=file_get_contents($heads);
    unlink($heads);
    rejects(fn()=>$journal->entries(),'strict mode still requires its external witness');
    file_put_contents($heads,$originalHeads);
    chmod($heads,0600);
    $vault=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-vault-'.bin2hex(random_bytes(8));
    mkdir($vault,0700);
    require_once dirname(__DIR__,2).'/scripts/deletion-vault.php';
    operatorArchive('init',$vault);
    putenv('FICUS_DELETION_OPERATOR_PUBLIC_BASE64='.file_get_contents("$vault/operator.pub"));
    putenv('FICUS_DELETION_OPERATOR_EPOCH='.bin2hex(random_bytes(16)));
    putenv('FICUS_ACCOUNT_DELETION=operator-recovery');
    $journal=new DeletionJournal();
    $sign=static fn(string $action)=>static fn(array $packet)=>operatorArchive($action,$vault,$packet);
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'operator restore needs an independent checkpoint');
    $journal->exchange('restore',$sign('enroll'));
    $approval=$journalDir.DIRECTORY_SEPARATOR.'approval.ledger';
    $initialProof=file_get_contents($approval);
    putenv('FICUS_ACCOUNT_DELETION=operator');
    AccountDeletion::assertReady($db,$journal);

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
    rejects(fn()=>$deletionWorker()->run($done,5),'worker blocks an unsaved deletion request');
    check(is_file($deletionFiles->path($key))&&$db->user($done)['status']==='deleting','pending account locked with photo intact');
    rejects(fn()=>$journal->exchange('confirm',fn()=>['signature'=>base64_encode(random_bytes(64))]),'forged confirmation rejected');
    $journal->exchange('confirm',$sign('save'));
    $accept($pending,true);
    rejects(fn()=>$deletionWorker()->run($pending,5),'prior signature cannot approve a different request');
    $accept($crash,false);
    check(count($journal->entries())===3&&$db->user($crash)['status']==='active','durable acceptance survives a rolled back transaction');
    rejects(fn()=>AccountDeletion::assertReady($db,$journal),'traffic blocked until interrupted acceptance is reconciled');
    check(AccountDeletion::replay($db,$journal,10)===1&&AccountDeletion::replay($db,$journal,10)===0,'replay closes the commit gap exactly once');
    $journal->exchange('confirm',$sign('save'));
    $journal->entries(null,true);
    $finish($done);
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
    file_put_contents($log,$empty);
    file_put_contents($approval,$initialProof);
    putenv('FICUS_ACCOUNT_DELETION=operator-recovery');
    putenv('FICUS_DELETION_OPERATOR_EPOCH='.bin2hex(random_bytes(16)));
    rejects(fn()=>AccountDeletion::replay($db,$journal,10),'old host and SQL snapshot cannot release a new restore');
    $history=file_get_contents("$vault/latest.ledger");
    file_put_contents("$vault/latest.ledger",substr($history,0,-129));
    rejects(fn()=>$journal->exchange('restore',$sign('restore')),'older latest mark cannot hide a saved snapshot');
    file_put_contents("$vault/latest.ledger",$history);
    $latest=substr(file_get_contents("$vault/latest.ledger"),-129,64);
    $latestFile="$vault/$latest.ledger";
    $external=file_get_contents($latestFile);
    unlink($latestFile);
    rejects(fn()=>$journal->exchange('restore',$sign('restore')),'missing external copy blocks restore');
    file_put_contents($latestFile,$empty);
    rejects(fn()=>$journal->exchange('restore',$sign('restore')),'outdated external copy conflicts with independent latest mark');
    file_put_contents($latestFile,$external);
    chmod($latestFile,0600);
    $journal->exchange('restore',$sign('restore'));
    check(file_get_contents($log)===$current,'verified independent snapshot replaces stale host prefix');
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
    putenv('FICUS_ACCOUNT_DELETION=operator');
    $finish($done);
    check(!is_file($deletionFiles->path($key))&&$db->user($foreign)['status']==='active'
        &&$admin&&$db->user($admin)['status']==='active','restored photo removed with second account and admin intact');
    AccountDeletion::assertReady($db,$journal);
} finally {
    foreach($saved as $name=>$value)putenv($value===false?$name:"$name=$value");
    if(isset($vault)){
        foreach(glob($vault.DIRECTORY_SEPARATOR.'*') as $path)unlink($path);
        rmdir($vault);
    }
    foreach([$betaDir,$journalDir,$witnessDir] as $dir){
        foreach(glob($dir.DIRECTORY_SEPARATOR.'*.ledger') as $path)unlink($path);
        rmdir($dir);
    }
}
