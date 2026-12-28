<?php
declare(strict_types=1);
namespace Ficus\Next;

final class Validation
{
    public static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id)) throw new HttpError(422, 'invalid_id');
        return $id;
    }
    public static function money(?string $value): ?string
    {
        if ($value === null) return null;
        if (!preg_match('/^(0|[1-9][0-9]{0,12})(\.[0-9]{1,2})?$/D', $value)) throw new HttpError(422, 'invalid_money');
        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');
        $cents = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        if ($cents > 100000000000000) throw new HttpError(422, 'invalid_money');
        return $whole.'.'.str_pad($fraction, 2, '0');
    }
    public static function day(?string $day): ?string
    {
        if ($day === null) return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if (!$d || $d->format('Y-m-d') !== $day || $day < '1000-01-01') throw new HttpError(422, 'invalid_date');
        return $day;
    }
    public static function instant(string $value): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $value)) throw new HttpError(422, 'invalid_timestamp');
        self::day(substr($value, 0, 10));
        if ((int)substr($value, 11, 2)>23 || (int)substr($value, 14, 2)>59 || (int)substr($value, 17, 2)>59) throw new HttpError(422, 'invalid_timestamp');
        return (new \DateTimeImmutable($value))->format('Y-m-d H:i:s.u');
    }
    public static function text(string $text, int $maxBytes): string
    {
        if (!mb_check_encoding($text, 'UTF-8') || trim($text)==='' || strlen($text)>$maxBytes) throw new HttpError(422, 'invalid_text');
        return $text;
    }
    public static function json(array $data): string { return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION); }
}
