<?php
declare(strict_types=1);
// Dedicated disposable DB keeps the full-application fixtures outside a file manifest.
$backupProcess=proc_open([PHP_BINARY,...(PHP_OS_FAMILY==='Windows'?['-d','extension_dir='.ini_get('extension_dir'),'-d','extension=pdo_mysql']:[]),__DIR__.'/sql-backup.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$backupPipes);
if(!is_resource($backupProcess))throw new RuntimeException('Backup integration unavailable');fclose($backupPipes[0]);$backupOutput=stream_get_contents($backupPipes[1]);$backupError=stream_get_contents($backupPipes[2]);fclose($backupPipes[1]);fclose($backupPipes[2]);$backupExit=proc_close($backupProcess);
if($backupExit!==0||$backupError!==''||!preg_match('/SQL backup: (\d+) assertions passed\./',$backupOutput,$backupMatch))throw new RuntimeException('Backup integration failed; run isolated sql-backup target for diagnostics');
check(true,'isolated backup inventory restore target '.$backupMatch[1].' assertions passed');
