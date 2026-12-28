<?php
declare(strict_types=1);
$statSession=$authSessions->issue('stat_owner_0');$statSid=$statSession['token'];
$collection=httpAuth($port,'GET','/api/v1/care/statistics?period=365',[],$statSid);check($collection['status']===200&&$collection['body']['data']['counts']['watering']>0,'HTTP collection annual SQL statistics');
$plantStatsPath='/api/v1/plants/stat_owner_0_sold/statistics?from=2026-12-01&to=2027-01-01';
$plantResult=httpAuth($port,'GET',$plantStatsPath,[],$statSid);check($plantResult['status']===200&&isset($plantResult['body']['data']['median'],$plantResult['body']['data']['intervalChart']),'HTTP sold plant statistics includes full interval chart');
check(httpAuth($port,'GET',$plantStatsPath,[],$sid)['status']===404,'HTTP statistics foreign plant concealed');
check(httpAuth($port,'GET','/api/v1/plants/absent_stat/statistics',[],$sid)['status']===404,'HTTP statistics missing plant same 404');
check(httpAuth($port,'GET','/api/v1/care/statistics',[],\Ficus\Next\Tokens::generate())['status']===401,'HTTP invalid statistics session');
$db->execute("UPDATE users SET status='blocked' WHERE id='stat_owner_0'");check(httpAuth($port,'GET','/api/v1/care/statistics',[],$statSid)['status']===401,'HTTP blocked statistics session');$db->execute("UPDATE users SET status='active' WHERE id='stat_owner_0'");
foreach(['period=all','from=2025-01-01&to=2027-01-01','type=soilCheck','type=checkPostponed','state=other','period=366','period=unbounded','from=bad','userId=foreign','sort=source_data']as $query)check(httpAuth($port,'GET','/api/v1/care/statistics?'.$query,[],$statSid)['status']===422,'HTTP statistics parameter whitelist '.$query);
$fin=httpAuth($port,'GET','/api/v1/plants/sales-summary?from=2026-12-01&to=2027-01-01',[],$statSid);check($fin['status']===200&&$fin['body']['data']['revenue']==='0.20'&&$fin['body']['data']['difference']==='-0.90'&&$fin['body']['data']['incompleteData'],'HTTP period finance exact decimals and incomplete metadata');
$page=httpAuth($port,'GET','/api/v1/care/history?limit=2&state=all',[],$statSid);$cursor=$page['body']['data']['cursor'];
check(httpAuth($port,'GET','/api/v1/care/history?limit=2&state=all&cursor='.rawurlencode($cursor),[],$sid)['status']===422,'HTTP history cursor owner signature scope');
check(httpAuth($port,'GET','/api/v1/care/history?state=sold&type=watering',[],$statSid)['status']===200,'HTTP history combined state and type filters');
$serialized=json_encode($collection['body']);check(!str_contains($serialized,$statSid)&&!str_contains($serialized,'source_data')&&!str_contains($serialized,'password_hash'),'HTTP statistics response excludes sensitive fields');
$socket=stream_socket_server('tcp://127.0.0.1:0',$errCode,$errString);$budgetPort=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);$budgetLog=tempnam(sys_get_temp_dir(),'stats-budget-');$budgetCmd=[PHP_BINARY];if(PHP_OS_FAMILY==='Windows')array_push($budgetCmd,'-d','extension=pdo_mysql');array_push($budgetCmd,'-S','127.0.0.1:'.$budgetPort,__DIR__.'/../dev/next-router.php');
$budgetChild=proc_open($budgetCmd,[0=>['pipe','r'],1=>['file',$budgetLog,'a'],2=>['file',$budgetLog,'a']],$budgetPipes,null,array_replace($environment,['FICUS_STATISTICS_BUDGET_MS'=>'1']));fclose($budgetPipes[0]);
try{
    $ready=false;for($i=0;$i<50;$i++){$probe=@stream_socket_client('tcp://127.0.0.1:'.$budgetPort,$e,$s,.1);if($probe){fclose($probe);$ready=true;break;}usleep(100000);}check($ready,'HTTP restricted statistics server starts');
    $benchSession=$authSessions->issue('stats_bench');$limited=httpAuth($budgetPort,'GET','/api/v1/care/statistics?period=365',[],$benchSession['token']);check($limited['status']===503&&$limited['body']['error']['code']==='statistics_budget_exceeded'&&str_contains($limited['body']['error']['message'],'smaller period'),'HTTP expensive query returns actionable budget error without partial totals');
}finally{proc_terminate($budgetChild);proc_close($budgetChild);unlink($budgetLog);}
