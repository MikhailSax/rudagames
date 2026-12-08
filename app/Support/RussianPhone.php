<?php

namespace App\Support;

final class RussianPhone
{
    public static function digits(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        if (strlen($digits) === 10) {
            $digits = '7'.$digits;
        } elseif (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7'.substr($digits, 1);
        }

        return preg_match('/^7[3-9]\d{9}$/', $digits) ? $digits : null;
    }

    public static function international(?string $phone): ?string
    {
        $digits = self::digits($phone);

        return $digits === null ? null : '+'.$digits;
    }

    public static function formatted(?string $phone): ?string
    {
        $digits = self::digits($phone);
        if ($digits === null) {
            return null;
        }

        return sprintf('+7 %s %s-%s-%s', substr($digits, 1, 3), substr($digits, 4, 3), substr($digits, 7, 2), substr($digits, 9, 2));
    }
}
