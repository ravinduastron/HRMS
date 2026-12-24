<?php

namespace App\Payroll;

use App\Models\PayComponent;

/**
 * One employee's pay, component by component, against the previous run. Calculation results in, plain arrays out: no database.
 * Previous null means there is no previous run: only the current amounts are filled in.
 *
 * A section: ['title' => string, 'rows' => [row], 'total' => ?row]. A row: ['code', 'name', 'previous', 'now', 'delta', 'pct'].
 * delta = now - previous. pct has 1 decimal; it is null when there is no previous amount to compare with.
 */
final class PayRunVarianceBreakdown
{
    /** @return array{sections: array, net: array} */
    public static function build(?array $previous, array $current): array
    {
        $prev = $previous === null ? null : self::amounts($previous);
        $cur = self::amounts($current);

        $sections = [];
        foreach ([
            'earnings' => ['Earnings', 'Gross pay'],
            'deductions' => ['Deductions', 'Total deductions'],
            'employer' => ['Employer cost (not part of net pay)', 'Total employer cost'],
            'not_paid' => ['Not Paid items (not in gross or net)', null],
        ] as $key => [$title, $totalLabel]) {
            $keys = array_keys($cur[$key] + ($prev[$key] ?? []));
            if (! $keys) {
                continue;
            }
            // components keep the payslip order; the statutory amounts come after them
            $items = [];
            foreach ($keys as $k) {
                $items[$k] = $cur[$key][$k] ?? $prev[$key][$k];
            }
            uasort($items, fn ($a, $b) => $a['sort'] <=> $b['sort']);

            $rows = [];
            $sumPrev = $sumNow = '0';
            foreach ($items as $k => $item) {
                $was = $prev === null ? null : ($prev[$key][$k]['amount'] ?? '0');
                $now = $cur[$key][$k]['amount'] ?? '0';
                $sumPrev = Decimal::add($sumPrev, $was ?? '0');
                $sumNow = Decimal::add($sumNow, $now);
                $rows[] = self::row($item['code'], $item['name'], $was, $now);
            }
            $sections[] = ['title' => $title, 'rows' => $rows, 'total' => $totalLabel === null ? null : self::row('', $totalLabel, $prev === null ? null : $sumPrev, $sumNow)];
        }

        return ['sections' => $sections, 'net' => self::row('', 'Net pay', $previous === null ? null : (string) $previous['net'], (string) $current['net'])];
    }

    private static function row(string $code, string $name, ?string $previous, string $now): array
    {
        $delta = $previous === null ? null : Decimal::sub($now, $previous);
        $pct = $previous !== null && Decimal::cmp($previous, '0') > 0 ? Decimal::round(Decimal::mul(Decimal::div($delta, $previous), '100'), 1) : null;

        return [
            'code' => $code, 'name' => $name,
            'previous' => $previous === null ? null : Decimal::round($previous, 2),
            'now' => Decimal::round($now, 2),
            'delta' => $delta === null ? null : Decimal::round($delta, 2),
            'pct' => $pct,
        ];
    }

    /** @return array<string, array<string, array{code: string, name: string, amount: string, sort: array}>> section => key => amount */
    private static function amounts(array $r): array
    {
        $out = ['earnings' => [], 'deductions' => [], 'employer' => [], 'not_paid' => []];
        $add = function (string $section, string $key, string $code, string $name, string $amount, array $sort) use (&$out) {
            $out[$section][$key] ??= ['code' => $code, 'name' => $name, 'amount' => '0', 'sort' => $sort];
            $out[$section][$key]['amount'] = Decimal::add($out[$section][$key]['amount'], $amount);
        };

        foreach ($r['lines'] as $l) {
            if (! $l['applies']) {
                continue;
            }
            $type = $l['type'];
            if ($type === 'employer_contribution') {
                $section = 'employer';
            } elseif (! in_array($type, PayComponent::PAY_TYPES, true)) {
                continue; // information only
            } elseif (! ($l['paid'] ?? true)) {
                $section = 'not_paid';
            } else {
                $section = $type === 'deduction' ? 'deductions' : 'earnings';
            }
            // a component and its manual lines are one row
            $add($section, 'item:'.$l['code'], $l['code'], $l['name'], (string) $l['amount'], [0, $l['group']['order'] ?? 999, $l['order'], $l['code']]);
        }

        $fund = strtoupper($r['statutory']['fund'] ?? 'EPF');
        foreach ([
            ['deductions', 'fund', $fund.' employee', $r['statutory']['employee_fund'], 1],
            ['deductions', 'apit', 'APIT', $r['statutory']['apit'], 2],
            ['deductions', 'dividend', 'Dividend tax', $r['statutory']['dividend_tax'], 3],
            ['employer', 'fund', $fund.' employer', $r['employer']['fund'], 1],
            ['employer', 'etf', 'ETF', $r['employer']['etf'], 2],
        ] as [$section, $key, $name, $amount, $order]) {
            if (Decimal::cmp((string) $amount, '0') !== 0) {
                $add($section, 'stat:'.$key, '', $name, (string) $amount, [1, $order, 0, '']); // same length as a component's sort key
            }
        }

        return $out;
    }
}
