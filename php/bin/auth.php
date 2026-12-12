<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Ficus\Next\{AuthAdmin,AuthConfig,AuthRepository,Config,Connection,MailQueue,Migrations,SmtpTransport};
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');
try {
    $command=$argv[1]??'';$options=[];
    foreach(array_slice($argv,2)as $arg){if(!preg_match('/^--([a-z-]+)(?:=(.*))?$/D',$arg,$match))throw new RuntimeException('Invalid option');$options[$match[1]]=$match[2]??true;}
    $required=static function(string $name)use($options):string{if(!isset($options[$name])||!is_string($options[$name])||$options[$name]==='')throw new RuntimeException('Missing option');return $options[$name];};
    $allowed=match($command){'first-admin'=>['email','identity-confirmed'],'invite'=>['email'],'revoke-invite'=>['handle'],
        'registration'=>['state','limit'],'plant-quota'=>['uid','limit'],'block','unblock','revoke-sessions'=>['uid'],'activation'=>['uid','email','identity-confirmed','output'],
        'cleanup','mail-work'=>[],default=>throw new RuntimeException('Unknown command')};
    if(array_diff(array_keys($options),$allowed))throw new RuntimeException('Unknown option');
    $config=Config::environment();$security=AuthConfig::environment();$pdo=Connection::open($config);
    (new Migrations($pdo,dirname(__DIR__).'/migrations'))->assertCompatible();
    $db=new AuthRepository($pdo);$queue=new MailQueue($db,$config,$security);$admin=new AuthAdmin($db,$queue,$config,$security);
    switch($command){
        case 'first-admin':
            if(($options['identity-confirmed']??false)!==true||stream_isatty(STDIN))throw new RuntimeException('Use independently verified identity and a private stdin pipe');
            $password=stream_get_contents(STDIN,1026);if($password===false||strlen($password)>1025)throw new RuntimeException('Invalid password input');
            $admin->firstAdmin($required('email'),preg_replace('/\r?\n\z/','',$password));sodium_memzero($password);break;
        case 'invite': $handle=$admin->invite($required('email'));fwrite(STDOUT,'Invitation handle: '.$handle."\n");break;
        case 'revoke-invite': $admin->revokeInvite($required('handle'));break;
        case 'registration':
            $state=$required('state');if(!in_array($state,['open','closed'],true))throw new RuntimeException('Invalid state');
            if(isset($options['limit'])&&(!is_string($options['limit'])||!ctype_digit($options['limit'])))throw new RuntimeException('Invalid limit');
            $admin->registration($state==='open',isset($options['limit'])?(int)$options['limit']:null);break;
        case 'block':case 'unblock':$admin->block($required('uid'),$command==='block');break;
        case 'plant-quota':$limit=$required('limit');if($limit!=='default'&&!ctype_digit($limit))throw new RuntimeException('Invalid quota');$admin->plantLimit($required('uid'),$limit==='default'?null:(int)$limit);break;
        case 'revoke-sessions':$admin->revokeSessions($required('uid'));break;
        case 'activation':
            $directory=realpath(getenv('FICUS_CLI_PRIVATE_DIR')?:'');$public=realpath(getenv('FICUS_PUBLIC_ROOT')?:'');
            $name=$required('output');if(!$directory||!$public||!preg_match('/^[a-zA-Z0-9_-]+\.txt$/D',$name)||str_starts_with(strtolower(str_replace('\\','/',$directory).'/'),strtolower(str_replace('\\','/',$public).'/')))throw new RuntimeException('A private output directory outside public root is required');
            if(PHP_OS_FAMILY!=='Windows'&&(fileperms($directory)&0077)!==0)throw new RuntimeException('Private directory must be mode 0700');
            $file=fopen($directory.DIRECTORY_SEPARATOR.$name,'x');if(!$file)throw new RuntimeException('Output exists');chmod($directory.DIRECTORY_SEPARATOR.$name,0600);
            try{$grant=$admin->activation($required('uid'),$required('email'),($options['identity-confirmed']??false)===true);if(fwrite($file,$grant."\n")!==strlen($grant)+1)throw new RuntimeException('Private output failed');sodium_memzero($grant);}finally{fclose($file);}break;
        case 'cleanup':$admin->cleanup();break;
        case 'mail-work':
            // Explicit opt-in. Never enabled in local tests or CI.
            if(getenv('FICUS_SMTP_SEND_ENABLED')!=='1')throw new RuntimeException('SMTP sending disabled');
            $settings=[];foreach(['host','username','password','from','encryption','port']as $name)$settings[$name]=getenv('FICUS_SMTP_'.strtoupper($name))?:'';
            $queue->work(new SmtpTransport($settings));break;
    }
    fwrite(STDOUT,"Auth operation completed.\n");
} catch(Throwable) {fwrite(STDERR,"Auth operation failed. Check command, private configuration and policy; sensitive details suppressed.\n");exit(1);}
