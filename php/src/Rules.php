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

    public static function trim(string $value): string
    {
        return preg_replace('/\A[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+\z/u', '', $value);
    }

    public static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $id) === 1;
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
        if (($hasInterval && (!(is_int($days) || is_float($days)) || !is_finite((float) $days)
                || floor($days) !== (float) $days || $days < 1 || $days > 365))
            || ($value['mode'] === 'fixed' && !$hasInterval)) {
            throw new ApiError(400, 'Укажите целый интервал от 1 до 365 дней.');
        }
        return ['mode' => $value['mode']] + ($hasInterval ? ['fixedIntervalDays' => (int) $days] : []);
    }

    private static function calendarDate(mixed $v): bool
    {
        if (!is_string($v) || !preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/D', $v)) return false;
        return checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
    }

    private static function eventDate(mixed $v): bool
    {
        return is_string($v) && preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\.[0-9]{3}Z\z/D', $v)
            && self::calendarDate(substr($v, 0, 10));
    }

    private static function cycle(mixed $v): bool { return $v === null || self::calendarDate($v) || self::eventDate($v); }

    public static function feedbackFields(array $input): array
    {
        $fields = [];
        if (array_key_exists('soilCheckLog', $input)) {
            $log = $input['soilCheckLog'];
            if (!is_array($log) || !array_is_list($log) || count($log) > 32) throw new ApiError(400, 'Некорректная история проверок.');
            foreach ($log as $v) {
                if (!is_array($v) || count($v) !== 3 || !array_key_exists('wateringAt', $v)
                    || !self::eventDate($v['checkedAt'] ?? null) || !self::cycle($v['wateringAt'])
                    || !in_array($v['condition'] ?? null, ['ready', 'slightlyMoist', 'wet'], true)) throw new ApiError(400, 'Некорректная проверка грунта.');
            }
            $fields['soilCheckLog'] = $log;
        }
        if (array_key_exists('wateringCheckOverride', $input)) {
            $v = $input['wateringCheckOverride'];
            if ($v !== null && (!is_array($v) || count($v) !== 4 || !array_key_exists('wateringAt', $v)
                || !self::calendarDate($v['until'] ?? null) || !self::cycle($v['wateringAt'])
                || !self::eventDate($v['createdAt'] ?? null) || !in_array($v['reason'] ?? null, ['soilCheck', 'postponed'], true))) throw new ApiError(400, 'Некорректный перенос проверки.');
            $fields['wateringCheckOverride'] = $v;
        }
        return $fields;
    }

    public static function feedbackPatch(array $plant, array $fields): array
    {
        if ((array_key_exists('soilCheckLog', $fields) || isset($fields['wateringCheckOverride']))
            && (self::truthy($plant['soldAt'] ?? null) || self::truthy($plant['isWishlisted'] ?? null)
                || self::truthy($plant['deletedAt'] ?? null) || ($plant['wateringSettings']['mode'] ?? 'smart') === 'off')) throw new ApiError(400, 'Проверка недоступна.');
        if (isset($fields['wateringSettings'])) {
            $a = $plant['wateringSettings'] ?? ['mode' => 'smart']; $b = $fields['wateringSettings'];
            if (($a['mode'] ?? 'smart') !== $b['mode'] || ($a['fixedIntervalDays'] ?? null) !== ($b['fixedIntervalDays'] ?? null)) $fields['wateringCheckOverride'] = null;
        }
        return $fields;
    }
}
