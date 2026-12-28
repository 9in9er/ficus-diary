<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Ficus\Next\SmtpTransport;
use PHPMailer\PHPMailer\{PHPMailer,SMTP};

// Let real PHPMailer choose its connection address and TLS sequence without a network connection.
final class SmtpConnectionFixture extends SMTP
{
    public array $calls=[];
    private bool $open=false;

    public function connect($host,$port=null,$timeout=30,$options=[])
    {
        $this->calls[]=['connect',$host,$port,$timeout,$options];
        return $this->open=true;
    }
    public function connected(){return $this->open;}
    public function hello($host=''){$this->calls[]=['hello'];return true;}
    public function startTLS(){$this->calls[]=['startTLS'];return true;}
    public function authenticate($username,$password,$authtype=null,$OAuth=null){$this->calls[]=['authenticate'];return true;}
    public function quit($close_on_error=true){$this->close();return true;}
    public function close(){$this->open=false;}
}

function checkSmtp(bool $ok,string $label): void
{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}

foreach(['smtps'=>[465,'ssl://smtp.example.invalid',['connect','hello','authenticate']],
    'tls'=>[587,'smtp.example.invalid',['connect','hello','startTLS','hello','authenticate']]] as $mode=>[$port,$host,$sequence]){
    $transport=new SmtpTransport(['host'=>'smtp.example.invalid','port'=>(string)$port,'encryption'=>$mode,
        'username'=>'sender@example.invalid','from'=>'sender@example.invalid','password'=>bin2hex(random_bytes(16))]);
    $mail=new PHPMailer(true);$smtp=new SmtpConnectionFixture();$mail->setSMTPInstance($smtp);
    (new ReflectionMethod($transport,'configure'))->invoke($transport,$mail);
    checkSmtp($smtp->Timelimit===15&&$mail->Timeout===10&&!property_exists($mail,'Timelimit'),$mode.' timeouts on correct objects');
    checkSmtp($mail->smtpConnect(),$mode.' PHPMailer connection sequence');
    checkSmtp($smtp->calls[0]===['connect',$host,$port,10,['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]],
        $mode.' socket address and strict TLS context');
    checkSmtp(array_column($smtp->calls,0)===$sequence,$mode.' TLS before authentication');
    $mail->smtpClose();
}
