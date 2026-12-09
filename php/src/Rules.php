<?php
declare(strict_types=1);
namespace Ficus;

final class Rules
{
    public static function truthy(mixed $value): bool
    {
        // Match JavaScript truthiness used by the existing API, including "0" and [].
        return $value !== null && $value !== false && $value !== '' && $value !== 0 && $value !== 0.0;
    }

    private static function length(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }

    public static function trim(string $value): string
    {
        return preg_replace('/\A[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+\z/u', '', $value);
    }

    public static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $id) === 1;
    }

    public static function owned(?array $plant, string $uid, bool $writable = false): array
    {
        if ($plant === null) throw new ApiError(404, 'Растение не найдено.');
        if (($plant['userId'] ?? null) !== $uid) throw new ApiError(403, 'Нет доступа к растению.');
        if (self::truthy($plant['_photoDeleting'] ?? null) || ($writable && self::truthy($plant['deletedAt'] ?? null))) {
            throw new ApiError(409, 'Растение в корзине или удаляется.');
        }
        return $plant;
    }

    public static function url(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/[\x00-\x20\x7f]/', $value)) return false;
        $parts = parse_url($value);
        return $parts !== false && in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
            && !empty($parts['host']);
    }

    private static function money(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1e12;
    }

    public static function wateringSettings(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)
            || !in_array($value['mode'] ?? null, ['smart', 'fixed', 'off'], true)
            || array_diff(array_keys($value), ['mode', 'fixedIntervalDays'])) {
            throw new ApiError(400, 'Некорректный режим полива.');
        }
        $hasInterval = array_key_exists('fixedIntervalDays', $value);
        $days = $value['fixedIntervalDays'] ?? null;
        // JSON 7.0 and Firestore integer 7 represent the same valid day count.
        if (($hasInterval && (!(is_int($days) || is_float($days)) || !is_finite((float) $days)
                || floor($days) !== (float) $days || $days < 1 || $days > 365))
            || ($value['mode'] === 'fixed' && !$hasInterval)) {
            throw new ApiError(400, 'Укажите целый интервал от 1 до 365 дней.');
        }
        return ['mode' => $value['mode']] + ($hasInterval ? ['fixedIntervalDays' => (int) $days] : []);
    }

    public static function fields(mixed $input, bool $wishlist): array
    {
        if (!is_array($input) || !is_string($input['name'] ?? null) || self::trim($input['name']) === ''
            || self::length($input['name']) > 200) throw new ApiError(400, 'Введите название растения (до 200 символов).');
        $fields = ['name' => self::trim($input['name'])];
        if ($wishlist) {
            if (!is_string($input['description'] ?? null) || self::length($input['description']) > 10000
                || !is_string($input['price'] ?? null) || self::length($input['price']) > 200
                || !is_array($input['links'] ?? null) || !array_is_list($input['links']) || count($input['links']) > 30) {
                throw new ApiError(400, 'Некорректные данные вишлиста.');
            }
            foreach ($input['links'] as $link) {
                if (!self::url($link) || self::length($link) > 2000) throw new ApiError(400, 'Некорректная ссылка.');
            }
            return $fields + array_intersect_key($input, array_flip(['description', 'price', 'links']));
        }
        if (!is_string($input['acquiredAt'] ?? null) || ($input['acquiredAt'] !== ''
            && !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $input['acquiredAt']))) throw new ApiError(400, 'Некорректная дата.');
        $fields['acquiredAt'] = $input['acquiredAt'];
        if (array_key_exists('wateringSettings', $input)) $fields['wateringSettings'] = self::wateringSettings($input['wateringSettings']);
        if (array_key_exists('price', $input)) {
            if ($input['price'] !== null && !self::money($input['price'])) throw new ApiError(400, 'Некорректная цена.');
            $fields['price'] = $input['price'];
        }
        if (array_key_exists('soldAt', $input) || array_key_exists('salePrice', $input)) {
            $date = $input['soldAt'] ?? null;
            if (!is_string($date) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $m)
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || !self::money($input['salePrice'] ?? null)) {
                throw new ApiError(400, 'Некорректные данные продажи.');
            }
            $fields += ['soldAt' => $date, 'salePrice' => $input['salePrice']];
        }
        // Explicit allowlist: never accept owner, photo keys, locks or other protected fields.
        return $fields;
    }
}
