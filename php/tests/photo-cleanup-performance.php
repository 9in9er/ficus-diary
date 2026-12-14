<?php
declare(strict_types=1);
// Small, bounded synthetic sets. No storage traversal and no photo decode for deletion.
$benchOwner='cleanup_benchmark';(new \Ficus\Next\UserRepository($pdo))->create($benchOwner,'cleanup-benchmark@example.invalid');
$repo->create($benchOwner,'benchmark','Synthetic bounded batch');
foreach ([10,100,1000] as $size) {
    $pdo->beginTransaction();
    for ($i=0;$i<$size;$i++) {
        $k=\Ficus\LocalFiles::prefix($benchOwner,'benchmark').'photos/'.\Ficus\LocalFiles::uuid().'.webp';
        $cf->accept($k,$cbytes,strlen($cbytes));\Ficus\Next\PhotoCleanupPolicy::enqueue($db,$benchOwner,'benchmark',$k,'superseded');
    }
    $pdo->commit();
    // Future jobs must not starve a few due jobs.
    $db->execute("UPDATE photo_file_jobs SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY,eligible_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY WHERE user_id=? AND state='pending' ORDER BY id LIMIT 10",[$benchOwner]);
    $start=hrtime(true);$r=$cleanup->run($benchOwner,true,10);$ms=(hrtime(true)-$start)/1e6;
    check($r['found']===10&&$r['deleted']===10&&$r['bytes_freed']===10*strlen($cbytes),'cleanup batch bounded at ten with '.$size.' synthetic jobs');
    echo 'CLEANUP_BENCH '.json_encode(['jobs'=>$size,'batch'=>10,'ms'=>round($ms,3),'bytesFreed'=>$r['bytes_freed'],'peakBytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";
    $db->execute("UPDATE photo_file_jobs SET state='diagnostic',last_error='synthetic_future_fixture' WHERE user_id=? AND state='pending'",[$benchOwner]);
}
$plan=$db->execute("EXPLAIN SELECT id FROM photo_file_jobs WHERE state='pending' AND eligible_at<=UTC_TIMESTAMP(6) AND next_attempt_at<=UTC_TIMESTAMP(6) ORDER BY eligible_at,id LIMIT 10")->fetch();
check($plan['key']!==null&&$plan['type']!=='ALL','cleanup due selection uses SQL index without full table scan');
