<?php
declare(strict_types=1);
use Ficus\Next\{AuthRepository,DomainConfig,NoteRepository,NoteService,Tokens};
function parallelDomain(array $jobs,string $owner):array{
    global $database,$security,$second;
    $second->beginTransaction();$q=$second->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');$q->execute([$owner]);
    $children=[];
    try{
        foreach($jobs as $job){
            $job+=['database'=>$database,'key'=>base64_encode($security->key)];$cmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');$cmd[]=__DIR__.'/plant-domain-worker.php';
            $child=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($child))throw new RuntimeException('No concurrency worker');
            fwrite($pipes[0],json_encode($job,JSON_THROW_ON_ERROR));fclose($pipes[0]);$children[]=[$child,$pipes];
        }
        usleep(300000);
    }finally{$second->commit();}
    $out=[];foreach($children as[$child,$pipes]){$result=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($child);if($exit!==0||$err!=='')throw new RuntimeException('Concurrency worker error');$out[]=json_decode($result,true,512,JSON_THROW_ON_ERROR);}return $out;
}
$before=$plantDomain->usage('domain_owner')['used'];$db->execute("UPDATE users SET plant_limit_override=? WHERE id='domain_owner'",[$before+1]);
$jobs=[];for($i=0;$i<2;$i++)$jobs[]=['action'=>'create','sid'=>$domainSession['token'],'route'=>'POST /api/v1/plants','requestKey'=>'concurrent_quota_key_'.$i,'input'=>['name'=>'Quota contender '.$i]];
$out=parallelDomain($jobs,'domain_owner');$statuses=array_column($out,'status');sort($statuses);
check($statuses===[201,429]&&$plantDomain->usage('domain_owner')['used']===$before+1,'parallel create at quota admits exactly one after owner row lock');
$db->execute("UPDATE users SET plant_limit_override=NULL WHERE id='domain_owner'");
$job=['action'=>'create','sid'=>$domainSession['token'],'route'=>'POST /api/v1/plants','requestKey'=>'concurrent_same_create_key','input'=>['name'=>'Idempotent contender']];
$out=parallelDomain([$job,$job],'domain_owner');check(array_column($out,'status')===[201,201]&&$out[0]['data']['id']===$out[1]['data']['id'],'parallel same-key create returns one stable plant ID');
$parallelId=$out[0]['data']['id'];$jobs=[];for($i=0;$i<2;$i++)$jobs[]=['action'=>'note','id'=>$parallelId,'sid'=>$domainSession['token'],'route'=>'POST /api/v1/plants/'.$parallelId.'/notes','requestKey'=>'parallel_note_key_'.$i,'input'=>['text'=>'Независимая заметка '.$i]];
$out=parallelDomain($jobs,'domain_owner');$notes=(new NoteRepository($pdo))->list('domain_owner',$parallelId);
check(array_column($out,'status')===[201,201]&&count($notes)===2&&$notes[0]['ordinal']!==$notes[1]['ordinal'],'parallel appends preserve both notes and distinct order');
$revision=(int)$repo->get('domain_owner',$parallelId)['revision'];$jobs=[];for($i=0;$i<2;$i++)$jobs[]=['action'=>'sale','id'=>$parallelId,'sid'=>$domainSession['token'],'route'=>'POST /api/v1/plants/'.$parallelId.'/sale','requestKey'=>'parallel_sale_key_'.$i,'revision'=>$revision,'input'=>['soldAt'=>'2026-12-13','salePrice'=>'1.01']];
$out=parallelDomain($jobs,'domain_owner');$statuses=array_column($out,'status');sort($statuses);check($statuses===[200,409],'parallel sale uses optimistic revision plus row lock');
// Small configurable policy exercises byte/count caps without spammy HTTP loops.
$target=$plantDomain->mutate($domainSession['token'],'POST /api/v1/plants','notes_limit_target_001','create',null,['name'=>'Note limits'],null)['data']['id'];
$small=new NoteService($db,$plantDomain,$mutations,new DomainConfig(notesBytes:8,noteBytes:4,noteCount:2));
for($i=0;$i<2;$i++)$small->mutate($domainSession['token'],'POST /notes/'.$target,'notes_small_key_'.$i,'add',$target,null,['text'=>'1234'],null);
rejects(fn()=>$small->mutate($domainSession['token'],'POST /notes/'.$target,'notes_small_count_03','add',$target,null,['text'=>'1'],null),'configurable maximum note count enforced',429);
$budget=new NoteService($db,$plantDomain,$mutations,new DomainConfig(notesBytes:8,noteBytes:4,noteCount:100));
rejects(fn()=>$budget->mutate($domainSession['token'],'POST /notes/'.$target,'notes_small_bytes_03','add',$target,null,['text'=>'1'],null),'configurable total note byte budget enforced',429);
rejects(fn()=>$budget->mutate($domainSession['token'],'POST /notes/'.$target,'notes_small_single_04','add',$target,null,['text'=>'12345'],null),'per-note byte limit enforced',422);
$legacy=$plantDomain->mutate($domainSession['token'],'POST /api/v1/plants','legacy_note_target_01','create',null,['name'=>'Legacy note preservation'],null)['data']['id'];
for($i=0;$i<101;$i++)$db->execute("INSERT INTO notes(user_id,plant_id,id,body,ordinal,source_data) VALUES (?,?,?,?,?,'{}')",['domain_owner',$legacy,'legacy_'.$i,$i===100?str_repeat('я',2200):'legacy text',$i]);
$full=$noteDomain->list('domain_owner',$legacy,100,100);check($full['total']===101&&$full['items'][0]['text']===str_repeat('я',2200),'over-limit legacy notes read intact without truncation');
rejects(fn()=>$noteDomain->mutate($domainSession['token'],'POST /notes/'.$legacy,'legacy_note_append_01','add',$legacy,null,['text'=>'new'],null),'new writes respect quota without removing imported over-limit notes',429);
$attempts=0;$result=$mutations->run($domainSession['token'],'POST /retry-test','bounded_retry_key_001',[],null,function()use(&$attempts,$db):array{if(++$attempts<3)$db->execute("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213, MESSAGE_TEXT='synthetic retry'");return ['data'=>['retried'=>true]];});
check($attempts===3&&$result['data']['retried'],'bounded deadlock retry handles real SQL engine errors');
$attempts=0;rejects(fn()=>$mutations->run($domainSession['token'],'POST /retry-test','bounded_retry_limit_01',[],null,function()use(&$attempts,$db):array{$attempts++;$db->execute("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213, MESSAGE_TEXT='synthetic retry'");return ['data'=>[]];}),'deadlock retries stop after configured bound');
