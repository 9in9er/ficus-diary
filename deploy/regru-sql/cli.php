<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');ini_set('zend.exception_ignore_args','1');umask(0077);
try{
    $action=$argv[1]??'';
    $script=match($action){'migrate'=>'migrate-sql.php','final'=>'firebase-final.php','auth'=>'auth.php',default=>throw new RuntimeException('Invalid command')};
    $config=require __DIR__.'/config.php';
    if(!is_array($config))throw new RuntimeException('Invalid config');
    $role=$action==='migrate'?'mig':($action==='final'&&($argv[2]??'')==='export'?'ro':null);
    if($role!==null){
        $roles=require __DIR__.'/roles.php';$credentials=$roles[$role]??null;
        if(!is_array($credentials)||array_keys($credentials)!==['FICUS_DB_USER','FICUS_DB_PASSWORD'])throw new RuntimeException('Invalid roles');
        $config=array_replace($config,$credentials);
    }
    if($action==='auth'&&($argv[2]??'')==='mail-work'){
        $roles=require __DIR__.'/roles.php';$smtp=$roles['smtp']??null;
        if(!is_array($smtp)||array_diff(array_keys($smtp),['FICUS_SMTP_HOST','FICUS_SMTP_PORT','FICUS_SMTP_ENCRYPTION',
            'FICUS_SMTP_FROM','FICUS_SMTP_USERNAME','FICUS_SMTP_PASSWORD']))throw new RuntimeException('Invalid SMTP config');
        $config=array_replace($config,$smtp,['FICUS_SMTP_SEND_ENABLED'=>'1']);
    }
    foreach($config as $key=>$value){
        if(!is_string($key)||!preg_match('/^FICUS_[A-Z0-9_]+$/D',$key)||!is_string($value)||!putenv($key.'='.$value))
            throw new RuntimeException('Invalid config');
    }
    $public=realpath(dirname(__DIR__).'/public');
    if(!$public||!is_dir($public)||!putenv('FICUS_PUBLIC_ROOT='.$public))throw new RuntimeException('Invalid public root');
    $argv=array_merge([$script],array_slice($argv,2));
    if($action==='migrate'){
        require_once __DIR__.'/php/vendor/autoload.php';
        $db=\Ficus\Next\Config::environment();
        if(count($argv)!==3||!in_array($argv[1],['--apply','--check'],true)||$argv[2]!==$db->database||$db->unixSocket===null)
            throw new RuntimeException('Expected explicit database');
        $pdo=\Ficus\Next\Connection::open($db);
        if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$db->database
            ||explode('@',(string)$pdo->query('SELECT CURRENT_USER()')->fetchColumn(),2)[0]!==$db->username
            ||array_diff($pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN),[$db->database,'information_schema','performance_schema']))
            throw new RuntimeException('Unexpected target');
        \Ficus\Next\SchemaGrants::verify($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN),
            $db->database,$db->username,'mig',(bool)$pdo->query('SELECT @@global.partial_revokes')->fetchColumn());
        if($argv[1]==='--apply'&&(int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0)
            throw new RuntimeException('Expected empty database');
        array_pop($argv);$pdo=null;
    }
    require __DIR__.'/php/bin/'.$script;
}catch(Throwable){fwrite(STDERR,"Private CLI configuration or command failed.\n");exit(1);}
