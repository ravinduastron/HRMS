<?php

namespace App\Payroll;

/** Parsing of the numbers a user types on the pay run screens. Each returns the cleaned value, null for "empty", or false for "invalid". */
final class PayRunInput
{
    /** Days to pay: 0 to $max, up to 2 decimals, returned with exactly 2 decimals. */
    public static function days(string $raw, int $max): string|false|null
    {
        return self::bounded($raw, 3, 2, (float) $max, true);
    }

    /** Hours to pay: 0 to $max, up to 2 decimals, returned with exactly 2 decimals. */
    public static function hours(string $raw, int $max = 744): string|false|null
    {
        return self::bounded($raw, 4, 2, (float) $max, true);
    }

    /** A manual variable (LWP_DAYS, OT_HOURS...): 0 or more, up to 4 decimals, no padding. */
    public static function variable(string $raw): string|false|null
    {
        return self::bounded($raw, 6, 4, 999999.0, false);
    }

    private static function bounded(string $raw, int $intDigits, int $dp, float $max, bool $pad): string|false|null
    {
        $s = str_replace([',', ' '], '', trim($raw));
        if ($s === '') {
            return null;
        }
        if (! preg_match('/^\d{1,'.$intDigits.'}(\.\d{1,'.$dp.'})?$/', $s) || (float) $s > $max) {
            return false;
        }
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $int = ltrim($int, '0') === '' ? '0' : ltrim($int, '0');
        if ($pad) {
            return $int.'.'.str_pad($frac, $dp, '0');
        }

        return $frac === '' ? $int : $int.'.'.$frac;
    }
}
