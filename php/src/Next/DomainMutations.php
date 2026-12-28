<?php
declare(strict_types=1);
namespace Ficus\Next;

/** Durable minimal receipts. No passwords, text bodies or signed file URLs. */
final class DomainMutations
{
    public function __construct(private AuthRepository $db,private SessionRepository $sessions) {}
    public function run(string $sid,string $route,string $key,array $input,?int $revision,callable $work):array
    {
        if(!preg_match('/^[A-Za-z0-9._:-]{16,128}$/D',$key))throw new HttpError(422,'idempotency_key_required');
        $hash=hash('sha256',Validation::json(['body'=>self::canonical($input),'revision'=>$revision]),true);
        for($attempt=0;;$attempt++){
            $owner=$this->sessions->resolve($sid)['user_id'];
            try{return Connection::transaction($this->db->pdo,function()use($sid,$owner,$route,$key,$hash,$work):array{
                // First transaction read is locking. A pre-lock consistent read
                // would freeze an old REPEATABLE READ quota/notes snapshot.
                $user=$this->db->user($owner,true);
                $this->sessions->resolve($sid,false,true);
                if(!$user||$user['status']!=='active')throw new HttpError(401,'unauthorized');
                $routeHash=hash('sha256',$route,true);
                $previous=$this->db->execute('SELECT * FROM domain_operations WHERE user_id=? AND route_hash=? AND request_key=? FOR UPDATE',[$owner,$routeHash,$key])->fetch();
                if($previous){if(!hash_equals($previous['request_hash'],$hash))throw new HttpError(409,'idempotency_conflict');return ['status'=>(int)$previous['response_code'],'data'=>json_decode($previous['response_data'],true,512,JSON_THROW_ON_ERROR)];}
                $result=$work($owner,$user);
                $this->db->execute('INSERT INTO domain_operations(user_id,route_hash,request_key,request_hash,response_code,response_data) VALUES (?,?,?,?,?,?)',[$owner,$routeHash,$key,$hash,$result['status']??200,Validation::json($result['data'])]);
                return $result;
            });}catch(\PDOException $e){if(!in_array((int)($e->errorInfo[1]??0),[1213,1205],true)||$attempt>=2)throw $e;usleep(random_int(10000,30000));}
        }
    }
    private static function canonical(array $value):array
    {
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$item)if(is_array($item))$item=self::canonical($item);
        return $value;
    }
}
