<?php
declare(strict_types=1);
/** Fixed-window limiter: a 65-request loop may straddle a minute as 32+33 hits. */
function httpWriteRateFixture(\Ficus\Next\AuthRepository $db,\Ficus\Next\AuthConfig $security,string $owner,callable $request):array
{
    $bucket=$security->bucket('domain-write:'.$owner);
    $db->execute('DELETE FROM rate_buckets WHERE bucket_hash=?',[$bucket]);
    $window=intdiv((int)$db->execute('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn(),60)*60;
    // Cover a possible rollover during this single HTTP request, without sleeps or runtime changes.
    foreach([$window,$window+60] as $at)$db->execute('INSERT INTO rate_buckets(bucket_hash,window_start,hits,expires_at) VALUES (?,?,60,FROM_UNIXTIME(?))',[$bucket,$at,$at+60]);
    try{return $request();}finally{$db->execute('DELETE FROM rate_buckets WHERE bucket_hash=?',[$bucket]);}
}
