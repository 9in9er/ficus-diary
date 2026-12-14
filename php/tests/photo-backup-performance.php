<?php
declare(strict_types=1);
$made=5;
foreach([100,500,1000] as $plants){
    for(;$made<$plants;$made++){$plant='backup_bench_'.$made;$repo->create($bu,$plant,'Synthetic benchmark');$keys=[];foreach(['photo_key','photo_thumb_key'] as $col){$key=\Ficus\LocalFiles::prefix($bu,$plant).'photos/'.\Ficus\LocalFiles::uuid().'.webp';$bf->accept($key,$bbytes,strlen($bbytes));$keys[]=$key;}$db->execute('UPDATE plants SET photo_key=?,photo_thumb_key=?,photo_generation=1 WHERE id=?',[$keys[0],$keys[1],$plant]);}
    $id=\Ficus\LocalFiles::uuid();$start=hrtime(true);$r=$backup->capture($id,true,5000,60);$ms=(hrtime(true)-$start)/1e6;
    check($r['items']===$plants*2,'backup manifest bounded complete fixture '.$plants.' published local plants');
    $copyStart=hrtime(true);$copy=$backup->copy($id,true,10,30);$copyMs=(hrtime(true)-$copyStart)/1e6;
    check($copy['checked']===10&&!$copy['complete'],'backup copy remains bounded to ten files for '.$plants.' plants');
    $auditStart=hrtime(true);$page=$audit->run('files',$bu,20);$auditMs=(hrtime(true)-$auditStart)/1e6;check($page['visited']<=20&&$page['cursor']!==null,'backup inventory bounded page amid '.$plants.' plants');
    echo 'BACKUP_BENCH '.json_encode(['plants'=>$plants,'items'=>$r['items'],'captureMs'=>round($ms,3),'fenceMs'=>$r['fenceMs'],'copyFiles'=>10,'copyMs'=>round($copyMs,3),'bytesCopied'=>$copy['bytes_copied'],'auditEntries'=>$page['visited'],'auditMs'=>round($auditMs,3),'peakBytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";$backup->cancel($id,true);
}
