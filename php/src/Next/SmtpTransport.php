<?php
declare(strict_types=1);
namespace Ficus\Next;
use PHPMailer\PHPMailer\PHPMailer;

final class SmtpTransport implements MailTransport
{
    public function __construct(private array $settings)
    {
        foreach(['host','username','password','from','encryption','port'] as $name)if(!isset($settings[$name]))throw new \InvalidArgumentException('Incomplete SMTP configuration');
        if(!in_array($settings['encryption'],['tls','smtps'],true)||!filter_var($settings['from'],FILTER_VALIDATE_EMAIL)
            ||!preg_match('/^[a-zA-Z0-9.:-]+$/D',(string)$settings['host'])||$settings['username']===''||$settings['password']===''
            ||!ctype_digit((string)$settings['port'])||(int)$settings['port']<1||(int)$settings['port']>65535)throw new \InvalidArgumentException('Invalid SMTP configuration');
    }
    public function send(array $message): void
    {
        $mail=new PHPMailer(true);
        try {
            $this->configure($mail);
            $mail->CharSet='UTF-8';$mail->setFrom($this->settings['from'],'Ficus Diary');$mail->addAddress($message['to']);
            $mail->Subject=$message['subject'];$mail->Body=$message['text'];$mail->isHTML(false);
            if(!$mail->send())throw new \RuntimeException('SMTP submission failed');
        } catch(\Throwable) {
            $code=(int)($mail->getSMTPInstance()->getError()['smtp_code']??0);
            throw new DeliveryError($code>=500&&$code<600);
        } finally { $mail->smtpClose(); }
    }

    private function configure(PHPMailer $mail): void
    {
        $mail->isSMTP();$mail->Host=$this->settings['host'];$mail->Port=(int)$this->settings['port'];
        $mail->SMTPAuth=true;$mail->Username=$this->settings['username'];$mail->Password=$this->settings['password'];
        $mail->SMTPSecure=$this->settings['encryption']==='smtps'?PHPMailer::ENCRYPTION_SMTPS:PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPDebug=0;$mail->Timeout=10;$mail->getSMTPInstance()->Timelimit=15;
        $mail->SMTPOptions=['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
    }
}
