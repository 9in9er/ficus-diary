<?php
declare(strict_types=1);
// Workstation only. The operator owns the SSH command and the private local directory.
if(PHP_SAPI!=='cli')exit(1);
ini_set('display_errors','0');
ini_set('log_errors','0');
umask(0077);

require __DIR__.'/deletion-vault.php';
try {
    $action=$argv[1]??'';
    if($action==='init'&&$argc===3){
        operatorArchive('init',$argv[2]);
        exit(0);
    }
    if(!in_array($action,['enroll','save','restore'],true)||$argc!==5
        ||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D',$argv[3])
        ||!preg_match('~^/[a-zA-Z0-9_./-]+/account-deletion\.php$~D',$argv[4]))throw new RuntimeException();
    $php=getenv('FICUS_DELETION_REMOTE_PHP');
    if($php===false)$php='/opt/php/8.4/bin/php';
    if(!preg_match('~^/(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*php(?:[0-9]+(?:\.[0-9]+)?)?$~D',$php))throw new RuntimeException();
    $remote=$action==='save'?'confirm':'restore';
    $ssh=proc_open(['ssh','-T','-o','BatchMode=yes','-o','StrictHostKeyChecking=yes',$argv[3],
        $php.' '.$argv[4].' '.$remote],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
    if(!is_resource($ssh))throw new RuntimeException();
    $packet=json_decode(fgets($pipes[1],4194304)?:'',true,4,JSON_THROW_ON_ERROR);
    $response=operatorArchive($action,$argv[2],$packet);
    fwrite($pipes[0],json_encode($response,JSON_THROW_ON_ERROR)."\n");
    fclose($pipes[0]);
    $result=json_decode(fgets($pipes[1])?:'',true,4,JSON_THROW_ON_ERROR);
    fclose($pipes[1]);
    if(proc_close($ssh)!==0||($result['verified']??null)!==true)throw new RuntimeException();
    echo "Verified\n";
} catch(Throwable){
    fwrite(STDERR,"Operator verification failed. Keep the queue and recovery closed.\n");
    exit(1);
}
