<?php

namespace App\Payroll;

use DateTimeImmutable;

/** Calendar-day arithmetic of a pay period for one employee (joined / left inside the period). Dates are Y-m-d strings. */
final class PayRunDays
{
    public static function periodDays(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
    }

    /** Calendar days the employee is employed within the period. 0 = not employed at all in it. */
    public static function employed(string $from, string $to, ?string $joined, ?string $lastWorking): int
    {
        $start = ($joined !== null && $joined > $from) ? $joined : $from;
        $end = ($lastWorking !== null && $lastWorking < $to) ? $lastWorking : $to;
        if ($end < $start) {
            return 0;
        }

        return min(self::periodDays($from, $to), (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1);
    }

    /** A short hint such as "Joined 12 Nov" or "Last day 20 Nov"; null when the employee is employed for the whole period. */
    public static function note(string $from, string $to, ?string $joined, ?string $lastWorking): ?string
    {
        $parts = [];
        if ($joined !== null && $joined > $from && $joined <= $to) {
            $parts[] = 'Joined '.(new DateTimeImmutable($joined))->format('d M');
        }
        if ($lastWorking !== null && $lastWorking < $to && $lastWorking >= $from) {
            $parts[] = 'Last day '.(new DateTimeImmutable($lastWorking))->format('d M');
        }

        return $parts ? implode(', ', $parts) : null;
    }
}
