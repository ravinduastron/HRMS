<?php

namespace App\Payroll;

/** Net pay compared with the same employee's previous run. Plain strings in, plain values out: no database, no framework. */
final class PayRunVariance
{
    /**
     * Flagged only when the change is BOTH above the percentage threshold AND at least the minimum amount (so small pay does not flag on rupees).
     * A previous net of zero has no percentage: it is flagged when the change reaches the minimum amount.
     *
     * @return array{delta: string, pct: ?string, flagged: bool} pct has 1 decimal and a minus sign when pay went down
     */
    public static function compare(string $previous, string $current, string $thresholdPercent, string $minAmount, int $dp = 2): array
    {
        $prev = Decimal::make($previous);
        $cur = Decimal::make($current);
        $delta = Decimal::sub($cur, $prev);
        $pct = Decimal::cmp($prev, '0') > 0 ? Decimal::round(Decimal::mul(Decimal::div($delta, $prev), '100'), 1) : null;

        $big = Decimal::cmp(Decimal::abs($delta), Decimal::make($minAmount)) >= 0;
        $over = $pct === null
            ? Decimal::cmp($delta, '0') !== 0
            : Decimal::cmp(Decimal::abs($pct), Decimal::make($thresholdPercent)) > 0;

        return ['delta' => Decimal::round($delta, $dp), 'pct' => $pct, 'flagged' => $big && $over];
    }

    /** The warning text. It never contains amounts (warnings are stored unencrypted). */
    public static function message(?string $pct, string $runLabel, string $periodLabel): string
    {
        if ($pct === null) {
            return "Net pay was zero in {$runLabel} ({$periodLabel}) and is not now.";
        }
        $down = str_starts_with($pct, '-');

        return 'Net pay is '.ltrim($pct, '-')."% ".($down ? 'lower' : 'higher')." than in {$runLabel} ({$periodLabel}).";
    }
}
