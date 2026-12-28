<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||PHP_OS_FAMILY!=='Linux')throw new RuntimeException('Linux symlink preflight requires Linux CLI');
$root=sys_get_temp_dir().'/ficus-symlink-preflight-'.bin2hex(random_bytes(8));mkdir($root,0700);mkdir($root.'/directory',0700);file_put_contents($root.'/file','synthetic');
try{
    if(!symlink($root.'/file',$root.'/file-link')||!is_link($root.'/file-link')||realpath($root.'/file-link')!==$root.'/file')throw new RuntimeException('File symlink support required');
    if(!symlink($root.'/directory',$root.'/directory-link')||!is_link($root.'/directory-link')||realpath($root.'/directory-link')!==$root.'/directory')throw new RuntimeException('Directory symlink support required');
    echo "Linux file/directory symlinks available; full SQL suite must execute both escape branches.\n";
}finally{foreach(['file-link','directory-link'] as $name)if(is_link($root.'/'.$name))unlink($root.'/'.$name);unlink($root.'/file');rmdir($root.'/directory');rmdir($root);}
