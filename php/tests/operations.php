<?php
declare(strict_types=1);

// Called only from the isolated backup fixture with two live pins on the old pair.
if (PHP_SAPI!=='cli' || getenv('FICUS_SQL_TESTS')!=='isolated' || !isset($bf,$db,$old,$replacement)) {
    throw new RuntimeException('Isolated photo fixture required');
}
$private=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-ops-'.bin2hex(random_bytes(8));
mkdir($private,0700);
mkdir("$private/php/bin",0700,true);
mkdir("$private/php/vendor",0700);
mkdir("$private/php/migrations",0700);
mkdir("$private/.deploy",0700);
touch("$private/.deploy/lock");
copy(__DIR__.'/../bin/operations.php',"$private/php/bin/operations.php");
foreach (glob(__DIR__.'/../migrations/*.sql') as $sql) copy($sql,"$private/php/migrations/".basename($sql));
file_put_contents("$private/php/vendor/autoload.php",'<?php require '.var_export(realpath(__DIR__.'/../vendor/autoload.php'),true).';');
file_put_contents("$private/config.php",'<?php return array_filter(getenv(),fn($k)=>str_starts_with($k,"FICUS_"),ARRAY_FILTER_USE_KEY);');
$opsEnv=[
    'FICUS_DB_HOST'=>$config->host,'FICUS_DB_PORT'=>(string)$config->port,'FICUS_DB_NAME'=>$database,
    'FICUS_DB_USER'=>$config->username,'FICUS_DB_PASSWORD'=>$config->password,
    'FICUS_API_ORIGIN'=>'https://localhost','FICUS_AUTH_KEY_BASE64'=>base64_encode($security->key),
    'FICUS_PHOTO_STORAGE_ROOT'=>$br,
];
$ops=function(string $mode,array $extras=[],int $expected=0)use($private,$opsEnv,$bu):array {
    $cmd=[PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),
        "$private/php/bin/operations.php",$mode];
    $base=array_filter(getenv(),fn($key)=>!str_starts_with($key,'FICUS_'),ARRAY_FILTER_USE_KEY);
    $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$extras+$opsEnv+$base);
    fclose($pipes[0]);
    $raw=stream_get_contents($pipes[1]);
    $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code=proc_close($proc);
    if ($code!==$expected || $err!=='') throw new RuntimeException("Unexpected operations result: $mode $code");
    foreach ([$private,$bu,$opsEnv['FICUS_DB_PASSWORD'],$opsEnv['FICUS_AUTH_KEY_BASE64'],'cursor','https://'] as $privateValue) {
        if (str_contains($raw,$privateValue)) throw new RuntimeException('Unsafe output');
    }
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
};
try {
    $unknown=\Ficus\LocalFiles::prefix($bu,'backup_active').'photos/'.\Ficus\LocalFiles::uuid().'.webp';
    $bf->accept($unknown,$bbytes,strlen($bbytes));
    $ticket=$tickets->issue($bs,$bk(),'backup_active',['size'=>strlen($bbytes)],(int)$replacement['revision'])['data'];
    $tickets->upload($bs,$ticket['uploadId'],$bbytes,$bf);
    $db->execute("UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?",[$ticket['uploadId']]);
    $upload=$db->execute('SELECT upload_key FROM photo_uploads WHERE id=?',[$ticket['uploadId']])->fetchColumn();
    $snap=fn()=>[$pdo->query('SELECT * FROM photo_file_jobs ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM photo_uploads ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM plants ORDER BY id')->fetchAll()];
    $initial=$snap();
    $report=$ops('status');
    $offline=$ops('status',['FICUS_PHOTO_STORAGE_ROOT'=>"$private/missing"],4);
    check(!$offline['storage_available'] && !$offline['inventory']['complete'] && $offline['mail']===$report['mail'],
        'storage failure still reports queue health');
    check($report['inventory']['complete'] && $report['inventory']['unknown']===1
        && $report['inventory']['backup_protected']===10 && $report['inventory']['file_bytes']>0
        && $report['db_estimated_bytes']>0 && $report['hosting_quota_bytes']===null,'operations status reports storage and pins');
    $preview=$ops('dry-run',[],4);
    check($preview['expired_uploads']===1 && $preview['inventory']['staging']>=1 && is_file($bf->path($upload))
        && $preview['stages']['tickets']['expired_stale']===1,'operations previews expired staging without unlink');
    check($initial===$snap() && !$preview['photo_authorized'] && $preview['stages']['execute']['deleted']===0
        && !file_exists("$private/.operations.log") && !file_exists("$private/.operations.cursor"),'operations dry run preserves state');
    $ops('run',[],1);
    check($initial===$snap() && $ops('status')['last_failure']!==null,'operations refuses unapproved cleanup and records failure');
    $apply=['FICUS_PHOTO_DELETION_AUTHORIZATION'=>'approved-after-production-gates'];
    $ops('run',$apply+['FICUS_SQL_READ_ONLY'=>'1'],1);
    $lock=fopen("$private/.deploy/lock",'r+b');
    check(flock($lock,LOCK_EX),'deployment lock acquired');
    try { check($ops('run',$apply,3)['busy'],'operations excludes overlap'); }
    finally { fclose($lock); }
    $bage();
    $db->execute("UPDATE photo_file_jobs SET state='leased',lease_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND
        WHERE storage_key=?",[$old['photo_key']]);
    $pdo->exec("INSERT INTO rate_buckets (bucket_hash,window_start,hits,expires_at)
        VALUES (RANDOM_BYTES(32),1,1,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR)");
    file_put_contents("$private/.operations.log",str_repeat("2026-01-01T00:00:00Z ok\n",12000),FILE_APPEND);
    check($ops('status')['expired_leases']===1,'operations detects an interrupted lease');
    $result=$ops('run',$apply,4);
    check(is_file($bf->path($upload)) && $db->execute("SELECT state FROM photo_uploads WHERE id=?",[$ticket['uploadId']])->fetchColumn()==='failed',
        'operations retires expired ticket but respects staging grace');
    check($result['auth']['rate_buckets']===1 && is_file("$private/.operations.log.1")
        && $ops('status')['expired_leases']===0,'operations reclaims lease, cleans expired auth and rotates log');
    check($result['stages']['execute']['protected_backup']===2 && is_file("$private/.operations.cursor"),
        'operations persists a continuation and honors backup pins');
    $ops('run',$apply,4);
    foreach ([$old,$replacement,$repo->photoParent($bu,'backup_trash')] as $pair) {
        check(is_file($bf->path($pair['photo_key'])) && is_file($bf->path($pair['photo_thumb_key'])),'operations preserves pinned, current and trashed pairs');
    }
    check(is_file($bf->path($unknown)) && !$db->execute('SELECT 1 FROM photo_file_jobs WHERE storage_key=?',[$unknown])->fetchColumn(),
        'operations leaves unknown file unregistered');
    check(!preg_match('/[^0-9T:Z a-z\n-]/',file_get_contents("$private/.operations.log")),'operations log uses fixed events only');
} finally {
    if (is_file($bf->path($unknown))) unlink($bf->path($unknown));
    foreach (glob("$private/.operations.*") as $item) unlink($item);
    foreach (glob("$private/php/migrations/*.sql") as $item) unlink($item);
    unlink("$private/config.php");
    unlink("$private/.deploy/lock");
    rmdir("$private/.deploy");
    unlink("$private/php/bin/operations.php");
    unlink("$private/php/vendor/autoload.php");
    foreach (['/php/bin','/php/vendor','/php/migrations','/php',''] as $dir) rmdir($private.$dir);
}
