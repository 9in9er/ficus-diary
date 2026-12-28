<?php
declare(strict_types=1);
namespace Ficus\Next;

final class MailQueue
{
    public function __construct(private AuthRepository $db,private Config $config,private AuthConfig $security) {}
    /** Enqueue inside the same transaction as the grant/account change. */
    public function enqueue(string $to,string $template,?string $token=null,?string $owner=null,?string $invitation=null,?int $invitationSeconds=null): void
    {
        $titles=[
            'invitation'=>'Приглашение в Ficus Diary', 'verify_email'=>'Подтвердите электронную почту',
            'reset_password'=>'Восстановление пароля Ficus Diary', 'email_change'=>'Подтвердите новый email',
            'activation_email'=>'Активация аккаунта Ficus Diary', 'activation'=>'Разрешение на активацию подготовлено',
            'password_changed'=>'Пароль Ficus Diary изменён', 'email_changed'=>'Email Ficus Diary изменён',
            'email_change_requested'=>'Запрошена смена email Ficus Diary',
        ];
        if(!isset($titles[$template]))throw new \InvalidArgumentException('Unknown mail template');
        $text=$titles[$template].".\n\n";
        if($token!==null){
            $link=$this->config->origin.'/auth/action#purpose='.rawurlencode($template).'&token='.rawurlencode($token);
            $text.="Продолжите по ссылке:\n".$link."\n\nСсылка одноразовая и действует ограниченное время.\n";
        } else $text.="Если вы не выполняли это действие, обратитесь к владельцу проекта через доверенный канал.\n";
        $text.="\nЕсли вы не запрашивали это письмо, не передавайте ссылки другим людям.\nFicus Diary";
        $payload=Validation::json(['to'=>AuthRepository::email($to),'subject'=>$titles[$template],'text'=>$text]);
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher=$nonce.sodium_crypto_secretbox($payload,$nonce,$this->security->key);
        $tokenHash=$token!==null&&$template!=='invitation'?Tokens::digest($token):null;
        $this->db->execute('INSERT INTO mail_outbox(user_id,invitation_hash,token_hash,encrypted_payload,expires_at) VALUES (?,?,?,?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)))',
            [$owner,$invitation===null?null:Tokens::digest($invitation),$tokenHash,$cipher,$token===null?86400:match($template){'invitation'=>$invitationSeconds??$this->security->verifySeconds,'reset_password'=>$this->security->resetSeconds,'activation_email'=>$this->security->activationSeconds,default=>$this->security->verifySeconds}]);
    }
    public function work(MailTransport $transport,int $limit=20): array
    {
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Invalid mail batch');
        $counts=['sent'=>0,'retried'=>0,'failed'=>0];
        for($i=0;$i<$limit;$i++){
            $job=Connection::transaction($this->db->pdo,function(): ?array {
                $this->db->execute("UPDATE mail_outbox SET state='failed',encrypted_payload=NULL WHERE encrypted_payload IS NOT NULL AND (expires_at<=UTC_TIMESTAMP(6) OR attempts>=?) AND (state<>'leased' OR lease_until<UTC_TIMESTAMP(6))",[$this->security->mailAttempts]);
                $row=$this->db->execute("SELECT * FROM mail_outbox WHERE encrypted_payload IS NOT NULL AND expires_at>UTC_TIMESTAMP(6) AND attempts<? AND ((state='pending' AND available_at<=UTC_TIMESTAMP(6)) OR (state='leased' AND lease_until<UTC_TIMESTAMP(6))) ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED",[$this->security->mailAttempts])->fetch();
                if(!$row)return null;
                $owner=$row['user_id']===null?null:$this->db->user($row['user_id']);
                if($row['token_hash']!==null){
                    $valid=$this->db->execute('SELECT 1 FROM auth_tokens WHERE token_hash=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP(6)',[$row['token_hash']])->fetchColumn();
                } elseif($row['invitation_hash']!==null){
                    $valid=$this->db->execute("SELECT 1 FROM invitations i WHERE token_hash=? AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6)
                        AND NOT EXISTS (SELECT 1 FROM users u WHERE u.email_normalized=i.email_normalized AND u.status='deleting')",[$row['invitation_hash']])->fetchColumn();
                } else $valid=true;
                if(!$valid||($owner['status']??null)==='deleting'){$this->db->execute("UPDATE mail_outbox SET state='failed',encrypted_payload=NULL WHERE id=?",[$row['id']]);return ['cancelled'=>true];}
                $row['lease_id']=random_bytes(16);$row['attempts']++;
                $this->db->execute("UPDATE mail_outbox SET state='leased',attempts=attempts+1,lease_id=?,lease_until=TIMESTAMPADD(SECOND,300,UTC_TIMESTAMP(6)) WHERE id=?",[$row['lease_id'],$row['id']]);return $row;
            });
            if($job===null)break;if(isset($job['cancelled'])){$counts['failed']++;continue;}
            try {
                $cipher=$job['encrypted_payload'];$plain=sodium_crypto_secretbox_open(substr($cipher,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($cipher,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$this->security->key);
                if($plain===false)throw new DeliveryError(true);
                $transport->send(json_decode($plain,true,512,JSON_THROW_ON_ERROR));
                $this->db->execute("UPDATE mail_outbox SET state='sent',encrypted_payload=NULL,lease_id=NULL,lease_until=NULL WHERE id=? AND lease_id=?",[$job['id'],$job['lease_id']]);$counts['sent']++;
            } catch(\Throwable $e) {
                $failed=($e instanceof DeliveryError&&$e->permanent)||$job['attempts']>=$this->security->mailAttempts;
                $this->db->execute('UPDATE mail_outbox SET state=?,encrypted_payload=IF(?,NULL,encrypted_payload),available_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),lease_id=NULL,lease_until=NULL WHERE id=? AND lease_id=?',
                    [$failed?'failed':'pending',(int)$failed,min(3600,30*(2**$job['attempts'])),$job['id'],$job['lease_id']]);$counts[$failed?'failed':'retried']++;
            }
        }
        return $counts;
    }
}
