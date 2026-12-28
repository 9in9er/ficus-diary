<?php
declare(strict_types=1);
foreach([100,500,1000]as $size){
    $dashboard=new \Ficus\Next\CareDashboard($db,static fn()=>new DateTimeImmutable('2026-12-13T00:30:00Z'));$owner='bench_'.$size;
    $before=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];$page=$dashboard->get($owner,['mode'=>'all','limit'=>'100']);$after=(int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    // Timezone and operative projections always use one read each. A page
    // with watering records resolves event references in one additional batch.
    check($after-$before===3,'dashboard '.$size.' resolves all visible event references in one SELECT');
    $before = (int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    $empty = $dashboard->get($owner, ['mode'=>'all','offset'=>'10000']);
    $after = (int)$db->execute("SHOW SESSION STATUS LIKE 'Com_select'")->fetch()['Value'];
    check($empty['items'] === [] && $after-$before===2,'dashboard '.$size.' skips the reference batch on an empty page');
    check($page['counts']['total']===$size-$size/10&&$page['total']===$page['counts']['total']&&count($page['items'])===min(100,$size-$size/10),'dashboard '.$size.' full collection counts precede paging');
    $last=$db->execute('SELECT name FROM plants WHERE user_id=? ORDER BY id DESC LIMIT 1',[$owner])->fetchColumn();$search=$dashboard->get($owner,['mode'=>'all','search'=>$last]);check($search['total']===1&&$search['counts']===$page['counts'],'dashboard '.$size.' global search preserves global counters');
    $seen=[];for($offset=0;$offset<$page['total'];$offset+=100){$next=$dashboard->get($owner,['mode'=>'all','offset'=>(string)$offset,'limit'=>'100']);foreach($next['items']as $row){if(isset($seen[$row['id']]))throw new RuntimeException('Dashboard duplicate');$seen[$row['id']]=true;}}
    check(count($seen)===$page['total'],'dashboard '.$size.' stable global sort spans all pages');
    check(!str_contains(json_encode($page),'legacyBlob')&&!str_contains(json_encode($page),'notes')&&!str_contains(json_encode($page),'source_data'),'dashboard '.$size.' excludes heavy envelopes and notes');
}
