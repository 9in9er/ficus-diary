<?php
declare(strict_types=1);
// Dedicated synthetic targets only. Never traverse or recursively remove a link.
$outside=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-photo-link-target-'.bin2hex(random_bytes(8));mkdir($outside,0700);
$outsideFile=$outside.DIRECTORY_SEPARATOR.basename($filePath);file_put_contents($outsideFile,$bytes);
$linkMade=false;rename($filePath,$held);
try{
    $linkMade=@symlink($outsideFile,$filePath);
    if($linkMade)rejects(fn()=>$readCurrent($rs,$etag),'file symlink escape rejected',404);
    elseif(PHP_OS_FAMILY!=='Windows')throw new RuntimeException('File symlink fixture unavailable');
    else echo "PHOTO_SYMLINK file symlink unavailable on Windows; directory reparse test follows\n";
}finally{if($linkMade)unlink($filePath);rename($held,$filePath);}
$hardlinkMade=false;rename($filePath,$held);
try{
    $hardlinkMade=@link($outsideFile,$filePath);
    if($hardlinkMade)rejects(fn()=>$readCurrent($rs,$etag),'hardlinked photo cannot return 304 or stream',404);
    elseif(PHP_OS_FAMILY!=='Windows')throw new RuntimeException('Hardlink fixture unavailable');
    else echo "PHOTO_HARDLINK unavailable on Windows; Linux CI gate remains mandatory\n";
}finally{if($hardlinkMade)unlink($filePath);rename($held,$filePath);}
$directory=dirname($filePath);$directoryHold=$directory.'.synthetic-hold';rename($directory,$directoryHold);$linked=false;
try{
    if(PHP_OS_FAMILY==='Windows'){
        $command="New-Item -ItemType Junction -Path '".str_replace("'","''",$directory)."' -Target '".str_replace("'","''",$outside)."' -ErrorAction Stop | Out-Null";
        $process=proc_open(['powershell','-NoProfile','-NonInteractive','-Command',$command],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Directory junction fixture unavailable');fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$linked=proc_close($process)===0;
    }else $linked=symlink($outside,$directory);
    if(!$linked)throw new RuntimeException('Directory link fixture unavailable');
    rejects(fn()=>$readCurrent($rs,$etag),'directory symlink or junction escape rejected',404);
}finally{
    if($linked){if(PHP_OS_FAMILY==='Windows')rmdir($directory);else unlink($directory);}
    rename($directoryHold,$directory);
}
