<?php
declare(strict_types=1);
namespace Ficus\Next;
final class AuthMiddleware
{
    public function __construct(private SessionRepository $sessions,private string $origin) {}
    public function authorize(string $method,array $headers,array $cookies): array
    {
        $token=$cookies[SessionRepository::COOKIE]??'';
        if (!is_string($token)) throw new HttpError(401,'unauthorized');
        $session=$this->sessions->authenticate($token);
        if (!in_array($method,['GET','HEAD','OPTIONS'],true)) {
            $csrf=$headers['x-csrf-token']??'';
            if (($headers['origin']??'')!==$this->origin || !is_string($csrf) || !Tokens::valid($csrf) || !hash_equals($session['csrf_hash'],Tokens::digest($csrf))) throw new HttpError(403,'csrf_rejected');
        }
        return ['id'=>$session['user_id'],'role'=>$session['role']];
    }
}
