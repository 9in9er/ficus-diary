<?php
declare(strict_types=1);

function startAuthCli(array $arguments,array $environment,string $stdin=''):array
{
    $cmd=[PHP_BINARY];
    if(PHP_OS_FAMILY==='Windows')array_push($cmd,'-d','extension=pdo_mysql');
    array_push($cmd,__DIR__.'/../bin/auth.php',...$arguments);
    $child=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$environment);
    if(!is_resource($child))throw new RuntimeException('Could not launch auth CLI');
    if($stdin!=='')fwrite($pipes[0],$stdin);
    fclose($pipes[0]);
    return [$child,$pipes];
}

function finishAuthCli(array $process):array
{
    [$child,$pipes]=$process;
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    return ['exit'=>proc_close($child),'out'=>$out,'err'=>$err];
}

function cliAuth(array $arguments,array $environment,string $stdin=''):array
{
    return finishAuthCli(startAuthCli($arguments,$environment,$stdin));
}
