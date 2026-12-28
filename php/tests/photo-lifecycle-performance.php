<?php
declare(strict_types=1);
foreach([10,100,1000] as $size){
    $owner='lifecycle_bench_'.$size;(new \Ficus\Next\UserRepository($pdo))->create($owner,'lifecycle-bench-'.$size.'@example.invalid');$repo->create($owner,'lifecycle_bench_parent_'.$size,'Synthetic active tickets');
    $pdo->beginTransaction();for($i=0;$i<$size;$i++){
        $id=\Ficus\LocalFiles::uuid();$key=\Ficus\LocalFiles::prefix($owner,'lifecycle_bench_parent_'.$size).'uploads/'.$id.'.webp';
        $db->execute("INSERT INTO photo_uploads(id,user_id,plant_id,expected_revision,expected_generation,session_hash,upload_key,byte_size,expires_at) VALUES (?,?,?,1,0,?,?,1,UTC_TIMESTAMP(6)+INTERVAL 1 DAY)",[$id,$owner,'lifecycle_bench_parent_'.$size,\Ficus\Next\Tokens::digest($ls),$key]);
    }$pdo->commit();
    $start=hrtime(true);$r=$lifecycle->run('tickets',$owner,true,10);$ms=(hrtime(true)-$start)/1e6;
    check($r['tickets_checked']===10&&$r['protected_operations']===10&&$r['terminal']===0,'lifecycle bounds active-ticket candidate page for '.$size.' tickets');
    echo 'LIFECYCLE_BENCH '.json_encode(['tickets'=>$size,'batch'=>10,'ms'=>round($ms,3),'peakBytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";
    $pdo->beginTransaction();for($i=0;$i<$size;$i++){
        $plant='lifecycle_bench_draft_'.$size.'_'.$i;$repo->create($owner,$plant,'Synthetic active draft');
        $db->execute("UPDATE plants SET publication_state='draft',draft_expires_at=UTC_TIMESTAMP(6)+INTERVAL 1 DAY WHERE id=?",[$plant]);
    }$pdo->commit();
    $start=hrtime(true);$r=$lifecycle->run('drafts',$owner,true,10);$ms=(hrtime(true)-$start)/1e6;
    check($r['drafts_checked']===10&&$r['protected_operations']===10&&$r['reservations_released']===0,'lifecycle bounds active-draft candidate page for '.$size.' drafts');
    echo 'LIFECYCLE_DRAFT_BENCH '.json_encode(['drafts'=>$size,'batch'=>10,'ms'=>round($ms,3),'peakBytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";
}
$plan=$db->execute("EXPLAIN SELECT id,user_id,plant_id FROM photo_uploads WHERE id>'' AND user_id='lifecycle_bench_1000' ORDER BY id LIMIT 10")->fetch();
check($plan['key']!==null&&$plan['type']!=='ALL','lifecycle bounded candidate selection uses SQL index');
$plan=$db->execute("EXPLAIN SELECT id,user_id FROM plants WHERE id>'' AND user_id='lifecycle_bench_1000' AND publication_state IN ('draft','cancelled') AND draft_finalized_at IS NULL ORDER BY id LIMIT 10")->fetch();
check($plan['key']!==null&&$plan['type']!=='ALL','lifecycle draft candidate selection uses SQL index');
