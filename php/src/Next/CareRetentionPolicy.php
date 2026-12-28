<?php
declare(strict_types=1);
namespace Ficus\Next;

final readonly class CareRetentionPolicy
{
    public function __construct(public int $soilDays=365,public int $postponeDays=90)
    {if(min($soilDays,$postponeDays)<1)throw new \InvalidArgumentException('Invalid care retention');}
    public static function environment():self
    {
        $read=static function(string $name,int $default):int{$v=getenv($name);if($v===false)return $default;if(!ctype_digit($v)||(int)$v<1||(int)$v>36500)throw new \RuntimeException('Invalid care retention');return (int)$v;};
        return new self($read('FICUS_SOIL_HISTORY_DAYS',365),$read('FICUS_POSTPONE_HISTORY_DAYS',90));
    }
    public function coverage(\DateTimeImmutable $now):array
    {return ['soilCheck'=>['days'=>$this->soilDays,'from'=>$now->modify('-'.$this->soilDays.' days')->format('Y-m-d')],'checkPostponed'=>['days'=>$this->postponeDays,'from'=>$now->modify('-'.$this->postponeDays.' days')->format('Y-m-d')],'operativeExceptions'=>true];}
}
