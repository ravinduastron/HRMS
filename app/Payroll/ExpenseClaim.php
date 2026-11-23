<?php

namespace App\Payroll;

use DateTimeImmutable;

/** Proration of an expense-claim amount by calendar days (joiners and leavers). Plain strings in, plain arrays out: no database, no framework. */
final class ExpenseClaim
{
    /**
     * @param  string  $from  period start (Y-m-d)   @param string $to  period end (Y-m-d)
     * @param  ?string  $joined  date joined   @param ?string $lastWorking  last working date (null = still working)
     * @return array{amount: string, days: int, period_days: int}
     */
    public static function prorate(string $amount, string $from, string $to, ?string $joined, ?string $lastWorking, int $dp = 2, string $mode = 'half_up'): array
    {
        $f = new DateTimeImmutable($from);
        $t = new DateTimeImmutable($to);
        $periodDays = (int) $f->diff($t)->days + 1;

        $s = $joined !== null && $joined > $from ? new DateTimeImmutable($joined) : $f;
        $e = $lastWorking !== null && $lastWorking < $to ? new DateTimeImmutable($lastWorking) : $t;
        $days = $e < $s ? 0 : min($periodDays, (int) $s->diff($e)->days + 1);

        $value = $days === $periodDays
            ? Decimal::make($amount)
            : Decimal::div(Decimal::mul(Decimal::make($amount), (string) $days), (string) $periodDays);

        return ['amount' => Decimal::round($value, $dp, $mode), 'days' => $days, 'period_days' => $periodDays];
    }
}
