<?php
declare(strict_types=1);
use Ficus\Next\{AuthRepository,BulkCare,CareDashboard,CareHistory,CareRetention,CareRetentionPolicy,CareService,CareStatistics,CollectionService,DomainConfig,DomainMutations,EventRepository,FinancialStatistics,NoteRepository,NoteService,PhotoDrafts,PlantDomainService,PlantRepository,ProjectionMaintenance,StatisticsRead,UserRepository};

(new UserRepository($pdo))->create('draft_owner','draft-owner@example.invalid');$db->execute("UPDATE users SET status='active' WHERE id='draft_owner'");$db->defaults('draft_owner',$config);
$draftSession=$authSessions->issue('draft_owner');$ds=$draftSession['token'];$dm=new DomainMutations($db,$authSessions);$policy=new DomainConfig();
$domain=new PlantDomainService($db,$repo,$dm,$config,$policy);$drafts=new PhotoDrafts($db,$authSessions,$dm,$domain,$photoTickets);
$listing=new CollectionService($db,$repo,$domain);$notesService=new NoteService($db,$domain,$dm,$policy);$careService=new CareService($db,$repo,$dm);
$historyService=new CareHistory($db,$security);$statsService=new CareStatistics($db,new StatisticsRead($db));$financeService=new FinancialStatistics($db,new StatisticsRead($db));
$draftRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-draft-'.bin2hex(random_bytes(8));mkdir($draftRoot,0700);$draftFiles=new \Ficus\LocalFiles($draftRoot);
$dk=fn()=>bin2hex(random_bytes(16));
$plain=function(array $form)use($domain,$ds,$dk):array{return $domain->mutate($ds,'POST /api/v1/plants',$dk(),'create',null,$form,null)['data'];};
$noPhoto=$plain(['name'=>'No photo','price'=>null]);$wishNoPhoto=$plain(['name'=>'Wish no photo','isWishlisted'=>true,'price'=>null]);
check($domain->get('draft_owner',$noPhoto['id'])['photoKey']===null&&!$domain->get('draft_owner',$noPhoto['id'])['isWishlisted'],'ordinary creation without photo remains immediate');
check($domain->get('draft_owner',$wishNoPhoto['id'])['isWishlisted']&&$domain->get('draft_owner',$wishNoPhoto['id'])['price']===null,'wishlist without photo and null price remain supported');
$baseUsage=$domain->usage('draft_owner');$baseFinance=$financeService->get('draft_owner',[]);
$form=['name'=>' Фикус 🌿 ','acquiredAt'=>'2024-02-29','price'=>'0','description'=>"Описание\nдве строки",'links'=>['EXAMPLE.invalid/one','https://example.invalid/two'],'wateringSettings'=>['mode'=>'fixed','fixedIntervalDays'=>7],'isWishlisted'=>false];
$createKey=$dk();$created=$drafts->create($ds,$createKey,$form);$draftId=$created['data']['plant']['id'];
$wishForm=['name'=>' Желание ','isWishlisted'=>true,'price'=>'0','acquiredAt'=>null,'description'=>' Сорт ','links'=>['example.invalid/wish'],'wateringSettings'=>['mode'=>'off']];
$wishDraft=$drafts->create($ds,$dk(),$wishForm)['data']['plant']['id'];
$raw=fn(string $id)=>$repo->photoParent('draft_owner',$id);
check($created['status']===201&&$created['data']['state']==='draft'&&$raw($draftId)['revision']===1&&$raw($draftId)['photo_generation']===0,'draft has permanent ID and server-controlled initial revisions');
check((int)$db->execute('SELECT TIMESTAMPDIFF(SECOND,created_at,draft_expires_at) FROM plants WHERE id=?',[$draftId])->fetchColumn()===86400,'draft lifetime is twenty-four hours independent of ticket TTL');
check($raw($draftId)['name']===$form['name']&&$raw($draftId)['price']==='0.00'&&$raw($draftId)['description']===$form['description']&&$raw($draftId)['acquired_at']==='2024-02-29','draft preserves Unicode name description date and zero price');
check(json_decode($raw($draftId)['links'],true)===['https://example.invalid/one','https://example.invalid/two']&&json_decode($raw($draftId)['watering_settings'],true)['fixedIntervalDays']===7,'draft reuses link normalization and care settings validation');
check($raw($draftId)['care_history_version']===1&&(int)$db->execute('SELECT COUNT(*) FROM care_events WHERE plant_id=?',[$draftId])->fetchColumn()===0,'draft initializes empty care history without invented care events');
check($drafts->create($ds,$createKey,$form)['data']['plant']['id']===$draftId&&(int)$db->execute("SELECT COUNT(*) FROM plants WHERE user_id='draft_owner'")->fetchColumn()===4,'create replay preserves ID without duplicate row or quota charge');
rejects(fn()=>$drafts->create($ds,$createKey,['name'=>'Changed']),'draft create immutable request',409);
rejects(fn()=>$drafts->create($ds,$dk(),['name'=>'Third active']),'active draft limit uses parallel upload quota',429);
foreach(['active','wishlist','trash','sold','all'] as $state){
    $result=$listing->list('draft_owner',['state'=>$state,'hidden'=>'all']);
    check(!array_intersect([$draftId,$wishDraft],array_column($result['items'],'id')),'collection isolates drafts in '.$state);
    check(!array_intersect([$draftId,$wishDraft],array_column($repo->cards('draft_owner',100,0,'',$state),'id')),'legacy card query isolates drafts in '.$state);
}
check($listing->list('draft_owner',['search'=>'Фикус','state'=>'all'])['total']===0&&$listing->list('draft_owner',['sort'=>'check','hidden'=>'all'])['total']===1,'search and forecast sorting exclude drafts');
check($domain->usage('draft_owner')===$baseUsage&&$financeService->get('draft_owner',[])===$baseFinance,'user counters and financial statistics exclude drafts');
check((new CareDashboard($db))->get('draft_owner',['mode'=>'all'])['counts']['total']===1,'care dashboard counts exclude drafts');
rejects(fn()=>$domain->get('draft_owner',$draftId),'normal detail read cannot see own draft',404);
rejects(fn()=>$statsService->get('draft_owner',['plantId'=>$draftId]),'plant statistics cannot see own draft',404);
rejects(fn()=>$historyService->page('draft_owner',['plantId'=>$draftId]),'plant care history cannot see draft',404);
$stats=$statsService->get('draft_owner',[]);check($stats['historyIncomplete']===0,'draft does not affect collection history coverage');
foreach(['patch','sale','cancel-sale','trash','restore','acquire','delete'] as $action)rejects(fn()=>$domain->mutate($ds,'draft-forbidden:'.$action,$dk(),$action,$draftId,['name'=>'Cannot publish'],1),'ordinary '.$action.' rejects unpublished parent',404);
rejects(fn()=>$repo->rename('draft_owner',$draftId,1,'Cannot rename'),'repository rename rejects draft',404);
rejects(fn()=>$notesService->list('draft_owner',$draftId,10,0),'ordinary note read rejects draft',404);
rejects(fn()=>$notesService->mutate($ds,'draft-note',$dk(),'add',$draftId,null,['text'=>'No'],null),'ordinary note write rejects draft',404);
rejects(fn()=>$careService->mutate($ds,'draft-care',$dk(),$draftId,['kind'=>'water','at'=>'2026-01-01T12:00:00.000Z'],1),'ordinary care write rejects draft',404);
rejects(fn()=>(new EventRepository($pdo))->create('draft_owner',$draftId,'no_event','watering','2026-01-01'),'direct event write cannot bypass publication',404);
rejects(fn()=>(new NoteRepository($pdo))->create('draft_owner',$draftId,'no_note','No',0),'direct note write cannot bypass publication',404);
$bulk=(new BulkCare($db,$repo,$dm,$careService))->run($ds,['operationId'=>$dk(),'ids'=>[$draftId],'kind'=>'water','at'=>'2026-01-01T12:00:00.000Z'])['data'];
check($bulk['succeeded']===[]&&$bulk['skipped'][0]['reason']==='unavailable','bulk operations cannot mutate or publish drafts');
foreach(['userId'=>'other','photoKey'=>'fake','revision'=>99,'publication_state'=>'published','notes'=>[['text'=>'Not in create contract']],'hidden'=>true] as $field=>$value){
    rejects(fn()=>$domain->mutate($ds,'invalid-normal',$dk(),'create',null,['name'=>'Invalid',$field=>$value],null),'ordinary creation rejects unsupported '.$field,422);
    rejects(fn()=>$drafts->create($ds,$dk(),['name'=>'Invalid',$field=>$value]),'draft uses same validation for unsupported '.$field,422);
}
// Foreign accounts cannot read, change, upload or publish a draft.
rejects(fn()=>$drafts->get($otherSession['token'],$draftId),'foreign draft read isolated',404);
rejects(fn()=>$drafts->cancel($otherSession['token'],$dk(),$draftId),'foreign draft cancel isolated',404);
rejects(fn()=>$drafts->ticket($otherSession['token'],$dk(),$draftId,['size'=>strlen($source)],1),'foreign draft ticket isolated',404);
$uploadDraft=function(string $id,bool $prepare=true)use($drafts,$ds,$dk,$source,$draftFiles,$photoTickets):array{
    $t=$drafts->ticket($ds,$dk(),$id,['size'=>strlen($source)],1)['data'];$token=substr($t['url'],strpos($t['url'],'token=')+6);
    $photoTickets->upload($ds,$token,$source,$draftFiles);if($prepare)$photoTickets->prepare($ds,$id,$t['uploadId'],$draftFiles);return $t+['token'=>$token];
};
$ticket=$drafts->ticket($ds,$dk(),$draftId,['size'=>strlen($source)],1)['data'];$token=substr($ticket['url'],strpos($ticket['url'],'token=')+6);
rejects(fn()=>$photoTickets->upload($ds,$token,str_repeat('x',strlen($source)),$draftFiles),'corrupt draft PUT rejected',400);
check($drafts->get($ds,$draftId)['plant']['description']===$form['description']&&$repo->get('draft_owner',$draftId)===null,'recoverable upload error retains form without visible plant');
$db->execute('UPDATE photo_uploads SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$ticket['uploadId']]);
rejects(fn()=>$photoTickets->upload($ds,$token,$source,$draftFiles),'expired draft upload ticket rejected',410);
check($drafts->get($ds,$draftId)['state']==='draft','ticket expiry leaves filled draft alive');
$ready=$uploadDraft($draftId);
rejects(fn()=>$drafts->publish($otherSession['token'],$dk(),$draftId,$ready['uploadId'],1,$draftFiles),'foreign draft publish isolated',404);
$manifest=json_decode($db->execute('SELECT prepared_metadata FROM photo_uploads WHERE id=?',[$ready['uploadId']])->fetchColumn(),true);
check($draftFiles->metadata('draft_owner',$draftId,['photoKey'=>$manifest['photoKey']['key'],'photoThumbKey'=>$manifest['photoThumbKey']['key']])==$manifest,'draft uses existing original thumbnail integrity manifest');
$db->execute("CREATE TRIGGER draft_publish_fault BEFORE INSERT ON domain_operations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");$publishKey=$dk();
try{rejects(fn()=>$drafts->publish($ds,$publishKey,$draftId,$ready['uploadId'],1,$draftFiles),'draft publication late SQL rollback injected');}finally{$db->execute('DROP TRIGGER draft_publish_fault');}
check($raw($draftId)['publication_state']==='draft'&&$raw($draftId)['photo_key']===null&&$raw($draftId)['revision']===1,'failed publication rolls back state refs and revisions together');
$published=$drafts->publish($ds,$publishKey,$draftId,$ready['uploadId'],1,$draftFiles)['data'];
check($published['plant']['id']===$draftId&&$published['plant']['revision']===2&&!$published['plant']['isWishlisted']&&$raw($draftId)['photo_generation']===1,'draft publish returns final plant DTO with local photo');
check($published['plant']['name']===$form['name']&&$published['plant']['price']==='0.00'&&$published['plant']['wateringSettings']['fixedIntervalDays']===7&&$published['plant']['wateringLog']===[]&&$published['plant']['fertilizingLog']===[],'publication preserves form and empty operative care state');
check($drafts->publish($ds,$publishKey,$draftId,$ready['uploadId'],1,$draftFiles)['data']==$published&&$drafts->create($ds,$createKey,$form)['data']['state']==='published','lost response publication and create replay preserve one published plant');
rejects(fn()=>$drafts->cancel($ds,$dk(),$draftId),'draft cancel cannot delete a published plant',409);
$wishReady=$uploadDraft($wishDraft);$wish=$drafts->publish($ds,$dk(),$wishDraft,$wishReady['uploadId'],1,$draftFiles)['data']['plant'];
check($wish['isWishlisted']&&$wish['name']==='Желание'&&$wish['description']==='Сорт'&&$wish['price']==='0'&&$wish['wateringSettings']['mode']==='off','wishlist photo publication reuses all wishlist normalization');
check($domain->usage('draft_owner')['used']===4&&$listing->list('draft_owner',['state'=>'wishlist'])['total']===2,'published drafts enter exactly their intended collection and counters');

require __DIR__.'/photo-draft-lifecycle.php';
