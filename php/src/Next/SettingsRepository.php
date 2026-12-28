<?php
declare(strict_types=1);
namespace Ficus\Next;
final class SettingsRepository
{
    public function __construct(private \PDO $pdo) {}
    public function create(string $owner, string $timezone, array $preferences): void
    {
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true) && $timezone !== 'UTC') throw new HttpError(422,'invalid_timezone');
        $q=$this->pdo->prepare('INSERT INTO user_settings(user_id,timezone,preferences) VALUES (?,?,?)');
        $q->execute([$owner,$timezone,Validation::json($preferences)]);
    }
    public function get(string $owner): ?array
    {
        $q=$this->pdo->prepare('SELECT timezone,preferences,revision FROM user_settings WHERE user_id=?');$q->execute([$owner]);
        $r=$q->fetch(); if (!$r) return null; $r['preferences']=json_decode($r['preferences'],true,512,JSON_THROW_ON_ERROR); return $r;
    }
}
