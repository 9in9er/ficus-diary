<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{Config,Connection,AuthRepository,PhotoCleanup,PhotoCleanupPolicy,PhotoBackupProtection};
ini_set('display_errors','0');ini_set('log_errors','0');
/** Test-only synchronization after the worker's first consistent reference read. */
class PhotoBackupReadViewStatement extends PDOStatement
{
    protected function __construct(private PDO $connection,private string $marker) {}
    public function execute(?array $params=null):bool
    {
        $result=parent::execute($params);
        if(str_starts_with($this->queryString,'SELECT user_id,id FROM plants WHERE photo_key=')){$q=$this->connection->prepare('SELECT GET_LOCK(?,0)');$q->execute([$this->marker]);}
        return $result;
    }
}
try {
    $job=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    $host=getenv('FICUS_TEST_HOST')?:'127.0.0.1';
    if (getenv('FICUS_SQL_TESTS')!=='isolated'||!in_array($host,['127.0.0.1','localhost'],true)||!preg_match('/^ficus_test_[a-f0-9]+$/D',$job['database'])) throw new RuntimeException();
    $config=new Config($host,(int)(getenv('FICUS_TEST_PORT')?:3306),$job['database'],getenv('FICUS_TEST_USER')?:'root',getenv('FICUS_TEST_PASSWORD'));
    $db=new AuthRepository(Connection::open($config));$files=new \Ficus\LocalFiles($job['root']);
    if(isset($job['readview_marker']))$db->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PhotoBackupReadViewStatement::class,[$db->pdo,$job['readview_marker']]]);
    if(isset($job['marker']))$db->execute('INSERT INTO cleanup_test_connections(id,connection_id) VALUES (?,CONNECTION_ID())',[(int)$job['marker']]);
    $backup=PhotoBackupProtection::isolated($files);
    echo json_encode((new PhotoCleanup($db,$files,new PhotoCleanupPolicy(),$backup))->run($job['owner']??null,true,$job['batch']??1,$job['seconds']??10),JSON_THROW_ON_ERROR);
} catch (Throwable) { echo '{"error":"test_cleanup_failed"}'; exit(1); }
