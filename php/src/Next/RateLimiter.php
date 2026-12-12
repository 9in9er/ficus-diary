<?php
declare(strict_types=1);
namespace Ficus\Next;
final class RateLimiter
{
    public function __construct(private \PDO $pdo) {}
    /** Caller passes a pre-hashed/HMAC pseudonymous bucket, never raw email/IP. */
    public function consume(string $bucket,int $limit,int $windowSeconds): void
    {
        if (strlen($bucket)!==32 || $limit<1 || $windowSeconds<1) throw new \InvalidArgumentException('Invalid rate policy');
        $retry=Connection::transaction($this->pdo,function() use($bucket,$limit,$windowSeconds): ?int {
            $now=(int)$this->pdo->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();
            $window=intdiv($now,$windowSeconds)*$windowSeconds;
            $q=$this->pdo->prepare('INSERT INTO rate_buckets(bucket_hash,window_start,hits,expires_at) VALUES (?,?,1,FROM_UNIXTIME(?)) ON DUPLICATE KEY UPDATE hits=hits+1');$q->execute([$bucket,$window,$window+$windowSeconds]);
            $q=$this->pdo->prepare('SELECT hits FROM rate_buckets WHERE bucket_hash=? AND window_start=? FOR UPDATE');$q->execute([$bucket,$window]);
            return (int)$q->fetchColumn()>$limit?$window+$windowSeconds-$now:null;
        });
        if($retry!==null)throw new HttpError(429,'rate_limited',max(1,$retry));
    }
}
