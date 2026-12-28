<?php
declare(strict_types=1);
namespace Ficus\Next;

use Ficus\LocalFiles;

/** CLI cutover binding around the existing sealed-snapshot import engine. */
final class FinalMigration
{
    public static function matchesMarker(string $path,string $binding): bool
    {
        $stat=@lstat($path);
        return $stat&&($stat['mode']&0170000)===0100000&&$stat['nlink']===1
            &&(PHP_OS_FAMILY==='Windows'||($stat['mode']&0077)===0)&&$stat['size']===64
            &&file_get_contents($path)===$binding;
    }

    private static function writeMarker(string $path,string $binding): void
    {
        if(self::matchesMarker($path,$binding))return;
        $file=fopen($path,'xb');
        if(!$file)throw new FirebaseMigrationError('final_progress_unavailable');
        try{chmod($path,0600);if(fwrite($file,$binding)!==strlen($binding)||!fflush($file)||!fsync($file))
            throw new FirebaseMigrationError('final_progress_unavailable');}finally{fclose($file);}
    }
    public static function assertTarget(\PDO $pdo, Config $config, array $receipt, string $role): void
    {
        $user=$receipt[$role==='ro'?'readUser':'appUser'];
        if($config->database!==$receipt['database']||$config->username!==$user
            ||$pdo->query('SELECT DATABASE()')->fetchColumn()!==$receipt['database']
            ||explode('@',(string)$pdo->query('SELECT CURRENT_USER()')->fetchColumn(),2)[0]!==$user)
            throw new FirebaseMigrationError('final_target_mismatch');
        SchemaGrants::verify($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN),
            $config->database,$user,$role,(bool)$pdo->query('SELECT @@global.partial_revokes')->fetchColumn());
        if(array_diff($pdo->query('SHOW DATABASES')->fetchAll(\PDO::FETCH_COLUMN),
            [$config->database,'information_schema','performance_schema']))throw new FirebaseMigrationError('final_target_mismatch');
    }

    public static function run(string $mode, \PDO $pdo, Config $config, FirebaseSnapshot $snapshot, LocalFiles $target,
        array $receipt, string $progress): array
    {
        if(!in_array($mode,['dry-run','apply','verify'],true)||$receipt['frozen']!==true
            ||$snapshot->digest!==$receipt['manifestSha256']||$snapshot->manifest['readTime']!==$receipt['readTime']
            ||$snapshot->manifest['coverage']!==['history'=>'complete','profiles'=>'complete']
            ||$snapshot->manifest['counts']['accounts']!==1)throw new FirebaseMigrationError('final_receipt_mismatch');
        self::assertTarget($pdo,$config,$receipt,'app');
        (new Migrations($pdo,dirname(__DIR__,2).'/migrations'))->assertCompatible();
        $plan=new FirebaseMigrationPlan($snapshot,$config);
        $owner=reset($plan->rows['users']);
        if(!$owner||$owner['id']!==$receipt['ownerId']||$owner['status']!=='pending_activation'
            ||$plan->warnings!=$receipt['warnings'])throw new FirebaseMigrationError('final_owner_or_plan_mismatch');
        $binding=hash('sha256',Validation::json($receipt));
        $lock='ficus_final_'.substr(hash('sha256',$config->database),0,42);
        $db=new AuthRepository($pdo);
        if((int)$db->execute('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)throw new FirebaseMigrationError('final_import_busy');
        try{
            $import=new FirebaseSqlImport($db,$plan);
            $dry=$import->run('dry-run');
            if($dry['conflict'])throw new FirebaseMigrationError('final_target_conflict');
            $started=file_exists($progress)||is_link($progress);
            if($started){
                if(!self::matchesMarker($progress,$binding))
                    throw new FirebaseMigrationError('final_progress_mismatch');
            }elseif(array_sum(array_column($dry['tables'],'actual'))!==0||count(scandir($target->root))!==2){
                throw new FirebaseMigrationError('final_empty_target_required');
            }
            $photos=$plan->photos->check($target,$mode==='verify');
            if($mode==='dry-run')return ['sql'=>$dry,'photos'=>$photos];
            if($mode==='verify'&&!$started)throw new FirebaseMigrationError('final_progress_required');
            if($mode==='apply'){
                if(!$started)self::writeMarker($progress,$binding);
                $plan->photos->check($target,true,true);
                $import->run('apply');
            }
            $verified=$import->run('verify');
            if(!$verified['complete'])throw new FirebaseMigrationError('final_import_incomplete');
            $photos=$plan->photos->check($target,true);
            self::writeMarker($progress.'.verified',$binding);
            return ['sql'=>$verified,'photos'=>$photos];
        }finally{$db->execute('SELECT RELEASE_LOCK(?)',[$lock])->closeCursor();}
    }

    /** Separate SELECT-only export, with no passwords, tokens or session records. */
    public static function export(\PDO $pdo, Config $config, array $receipt): array
    {
        self::assertTarget($pdo,$config,$receipt,'ro');
        (new Migrations($pdo,dirname(__DIR__,2).'/migrations'))->assertCompatible();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        return Connection::transaction($pdo,static function()use($pdo,$receipt){
            $data=[];
            foreach(['users'=>'SELECT id,email_normalized FROM users ORDER BY id',
                'user_settings'=>'SELECT user_id,timezone,preferences FROM user_settings ORDER BY user_id',
                'plants'=>'SELECT * FROM plants ORDER BY id','notes'=>'SELECT * FROM notes ORDER BY plant_id,ordinal,id',
                'care_events'=>'SELECT * FROM care_events ORDER BY plant_id,id'] as $name=>$sql){
                $data[$name]=$pdo->query($sql)->fetchAll();
            }
            if(count($data['users'])!==1||$data['users'][0]['id']!==$receipt['ownerId'])
                throw new FirebaseMigrationError('final_owner_or_plan_mismatch');
            return $data;
        });
    }
}
