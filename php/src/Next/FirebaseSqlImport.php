<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Insert-only resume. Every previously inserted row must still equal the sealed plan. */
final readonly class FirebaseSqlImport
{
    private const JSON_COLUMNS=['source_data','preferences','links','price_raw','watering_settings','watering_check_override','care_state','payload'];
    private const EMPTY_TABLES=['sessions','auth_tokens','invitations','mail_outbox','care_retired_events','domain_operations',
        'file_cleanup_intents','photo_uploads','photo_file_jobs','photo_backups','photo_backup_items','account_export_pins','admin_actions','account_deletions'];

    public function __construct(private AuthRepository $db,private FirebaseMigrationPlan $plan) {}

    public static function config(string $database): Config
    {
        $host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';
        $password=getenv('FICUS_TEST_PASSWORD');
        if(getenv('FICUS_SQL_TESTS')!=='isolated'||!in_array($host,['127.0.0.1','localhost'],true)
            ||!preg_match('/^ficus_migration_[a-f0-9]{12}$/D',$database)||!is_string($password)||$password==='')
            throw new FirebaseMigrationError('isolated_target_required');
        return new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$database,getenv('FICUS_TEST_USER')?:'root',$password);
    }

    public function run(string $mode,int $batch=100,int $maxBatches=0): array
    {
        if(!in_array($mode,['dry-run','apply','verify'],true)||$batch<1||$batch>500||$maxBatches<0||$maxBatches>10000)
            throw new FirebaseMigrationError('invalid_import_bounds');
        $lock='ficus_migrate_'.substr(hash('sha256',$this->db->execute('SELECT DATABASE()')->fetchColumn()),0,42);
        if((int)$this->db->execute('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)throw new FirebaseMigrationError('target_import_busy');
        try {
            [$summary,$present]=$this->scan();
            $batches=0;$inserted=0;
            if($mode==='apply'&&!$summary['conflict']){
                foreach($this->plan->rows as $table=>$rows){
                    $remaining=array_diff_key($rows,$present[$table]);
                    foreach(array_chunk($remaining,$batch) as $page){
                        if($maxBatches!==0&&$batches>=$maxBatches)break 2;
                        $columns=array_keys(reset($page));
                        $marks=implode(',',array_fill(0,count($columns),'?'));
                        $query="INSERT INTO $table (".implode(',',$columns).") VALUES ($marks)";
                        try {
                            Connection::transaction($this->db->pdo,function()use($page,$query){
                                $statement=$this->db->pdo->prepare($query);
                                foreach($page as $row)$statement->execute(array_values($row));
                            });
                        }catch(\PDOException $e){
                            if($e->getCode()==='23000')throw new FirebaseMigrationError('target_write_conflict',$table);
                            throw $e;
                        }
                        $batches++;
                        $inserted+=count($page);
                    }
                }
                [$summary]=$this->scan();
            }
            return ['mode'=>$mode,'batches'=>$batches,'inserted'=>$inserted]+$summary;
        } finally {$this->db->execute('SELECT RELEASE_LOCK(?)',[$lock])->closeCursor();}
    }

    private function scan(): array
    {
        $this->db->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        return Connection::transaction($this->db->pdo,function(){
            $stats=[];$present=[];$conflict=false;$complete=true;
            foreach($this->plan->rows as $table=>$expected){
                $present[$table]=[];$actual=0;$unknown=0;$changed=0;
                $columns=implode(',',array_keys($expected?reset($expected):array_fill_keys(FirebaseMigrationPlan::KEYS[$table],null)));
                $this->db->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
                $query=null;
                try {
                    $query=$this->db->execute("SELECT $columns FROM $table");
                    while($row=$query->fetch()){
                        $actual++;
                        $key=FirebaseMigrationPlan::rowKey($table,$row);
                        if(!isset($expected[$key])){$unknown++;continue;}
                        $present[$table][$key]=true;
                        if(!self::equal($expected[$key],$row))$changed++;
                    }
                } finally {
                    $query?->closeCursor();
                    $this->db->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
                }
                $missing=count($expected)-count($present[$table]);
                $stats[$table]=['expected'=>count($expected),'actual'=>$actual,'missing'=>$missing,'extra'=>$unknown,'different'=>$changed];
                $conflict=$conflict||$unknown>0||$changed>0;
                $complete=$complete&&$missing===0;
            }
            $unexpected=[];
            foreach(self::EMPTY_TABLES as $table){
                if($this->db->execute("SELECT 1 FROM $table LIMIT 1")->fetchColumn()!==false)$unexpected[]=$table;
            }
            $policy=$this->db->execute('SELECT registration_open,beta_limit FROM auth_policy WHERE id=1')->fetch();
            if(!$policy||(int)$policy['registration_open']!==0||(int)$policy['beta_limit']!==15)$unexpected[]='auth_policy';
            $conflict=$conflict||$unexpected!==[];
            return [['complete'=>$complete&&!$conflict,'conflict'=>$conflict,'tables'=>$stats,'unexpectedRuntimeTables'=>$unexpected],$present];
        });
    }

    private static function equal(array $expected,array $actual): bool
    {
        foreach($expected as $column=>$value){
            $stored=$actual[$column];
            if($stored===null||$value===null){if($stored!==$value)return false;continue;}
            if(in_array($column,self::JSON_COLUMNS,true)){
                if(self::canonical(json_decode($stored,false,40,JSON_THROW_ON_ERROR))!==self::canonical(json_decode($value,false,40,JSON_THROW_ON_ERROR)))return false;
            }elseif((string)$value!==(string)$stored)return false;
        }
        return true;
    }

    private static function canonical(mixed $value): mixed
    {
        if(is_object($value)){
            $properties=(array)$value;ksort($properties,SORT_STRING);
            return ['object',array_map(self::canonical(...),$properties)];
        }
        return is_array($value)?['array',array_map(self::canonical(...),$value)]:$value;
    }
}
