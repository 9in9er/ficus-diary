<?php
declare(strict_types=1);
namespace Ficus\Next;

/** One nonlocking RR snapshot and an overall execution deadline, bounded per SELECT. */
final class StatisticsRead
{
    private float $deadline=0;
    public function __construct(private AuthRepository $db,public readonly int $milliseconds=5000,public readonly int $points=2000,private ?\Closure $observe=null)
    {if($milliseconds<1||$milliseconds>60000||$points<1||$points>5000)throw new \InvalidArgumentException('Invalid statistics budget');}
    public static function environment(AuthRepository $db):self
    {
        $read=static function($key,$default){$v=getenv($key);if($v===false)return $default;if(!ctype_digit($v))throw new \RuntimeException('Invalid statistics budget');return (int)$v;};
        return new self($db,$read('FICUS_STATISTICS_BUDGET_MS',5000),$read('FICUS_STATISTICS_POINTS',2000));
    }
    public function snapshot(callable $work):array
    {
        if($this->db->pdo->inTransaction())throw new \LogicException('Statistics snapshot cannot nest');
        $this->deadline=microtime(true)+$this->milliseconds/1000;
        $this->db->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try{$result=$work();$this->remaining();$this->db->pdo->commit();return $result;}
        catch(\Throwable $e){if($this->db->pdo->inTransaction())$this->db->pdo->rollBack();if($e instanceof \PDOException&&(int)($e->errorInfo[1]??0)===3024)throw new HttpError(503,'statistics_budget_exceeded');throw $e;}
    }
    private function remaining():int
    {$left=(int)floor(($this->deadline-microtime(true))*1000);if($left<1)throw new HttpError(503,'statistics_budget_exceeded');return $left;}
    public function select(string $prefix,string $select,array $args=[]):array
    {
        $sql=$prefix.' SELECT /*+ MAX_EXECUTION_TIME('.$this->remaining().') */ '.$select;
        if($this->observe)($this->observe)($sql,$args);
        $rows=$this->db->execute($sql,$args)->fetchAll();$this->remaining();return $rows;
    }
    public function bounded(string $prefix,string $select,array $args=[]):array
    {
        $rows=$this->select($prefix,$select.' LIMIT '.($this->points+1),$args);if(count($rows)>$this->points)throw new HttpError(503,'statistics_response_budget');return $rows;
    }
}
