<?php

namespace App\Payroll;

/**
 * The pay run register as plain tables. Plain arrays in, plain arrays out: no database, no framework.
 * An item: ['no', 'name', 'dept', 'hold' => bool, 'results' => the calculation result of PayRunCalculator].
 * A table: ['head' => string[], 'textCols' => int (columns before this index are text, the rest are amounts), 'rows' => [['cells' => [], 'hold' => bool, 'indent' => int]], 'foot' => ?array].
 * Amounts are plain 2-decimal strings: the screen formats them, the CSV writes them as they are.
 */
final class PayRunRegister
{
    public const VIEWS = ['summary' => 'Summary', 'item' => 'By pay item', 'group' => 'By group', 'cost' => 'By cost center'];

    public static function build(string $by, array $items, array $levelNames = [1 => 'Division', 2 => 'Department', 3 => 'Section']): array
    {
        return match ($by) {
            'item' => self::columns($items, 'item'),
            'group' => self::columns($items, 'group'),
            'cost' => self::cost($items, $levelNames),
            default => self::summary($items),
        };
    }

    /** Employee contributions and tax withheld: EPF / MSPS + APIT + dividend tax. */
    public static function statutory(array $r): string
    {
        return Decimal::round(Decimal::add(Decimal::add($r['statutory']['employee_fund'], $r['statutory']['apit']), $r['statutory']['dividend_tax']), 2);
    }

    /** Tax withheld: APIT + dividend tax. */
    public static function tax(array $r): string
    {
        return Decimal::round(Decimal::add($r['statutory']['apit'], $r['statutory']['dividend_tax']), 2);
    }

    /** Employee contributions: EPF / MSPS */
    public static function employee_contribution(array $r): string
    {
        return Decimal::round($r['statutory']['employee_fund'], 2);
    }

    /** Employer EPF / MSPS + ETF + employer-contribution components. */
    public static function employer(array $r): string
    {
        return Decimal::round(Decimal::add(Decimal::add($r['employer']['fund'], $r['employer']['etf']), $r['employer']['components']), 2);
    }

    private static function summary(array $items): array
    {
        $rows = [];
        $sum = array_fill_keys(['gross', 'deductions', 'employee_contribution', 'tax', 'net', 'employer'], '0');
        foreach ($items as $i) {
            $r = $i['results'];
            $v = ['gross' => $r['gross'], 'deductions' => $r['deductions'], 'employee_contribution' => self::employee_contribution($r), 'tax' => self::tax($r), 'net' => $r['net'], 'employer' => self::employer($r)];
            foreach ($v as $k => $x) {
                $sum[$k] = Decimal::add($sum[$k], $x);
            }
            $rows[] = ['cells' => [$i['no'], $i['name'], $i['dept'] ?? '', $r['cost_center']['path'] ?? '', $i['hold'] ? 'On hold' : 'To be paid', $v['gross'], $v['deductions'], $v['employee_contribution'], $v['tax'], $v['net'], $v['employer']], 'hold' => $i['hold'], 'indent' => 0];
        }

        return [
            'head' => ['Employee no', 'Name', 'Department', 'Cost center', 'Payment', 'Gross', 'Deductions', 'EPF / MSPS', 'Tax', 'Net pay', 'Employer cost'], 'textCols' => 5, 'rows' => $rows,
            'foot' => ['', 'Total', '', '', '', ...self::money(array_values($sum))],
        ];
    }

    /** One column per pay item (code) or per payslip group. Manual lines count under their component. */
    private static function columns(array $items, string $mode): array
    {
        $cols = []; // key => [label, sort]
        $per = [];
        foreach ($items as $idx => $i) {
            foreach ($i['results']['lines'] as $l) {
                if (! $l['applies']) {
                    continue;
                }
                $notPaid = ! ($l['paid'] ?? true); // kept in its own column: it is not part of Gross or Net pay
                if ($mode === 'item') {
                    $key = $l['code'];
                    $label = $l['code'].($l['type'] === 'non_cash' ? ' (non cash)' : '');
                    $sort = [$l['group']['order'] ?? 999, $l['order'], $l['code']];
                } else {
                    $key = (string) ($l['group']['id'] ?? 0);
                    $label = $l['group']['name'] ?? 'No group';
                    $sort = [$l['group']['order'] ?? 999, 0, $label];
                }
                if ($notPaid) {
                    $key .= '|not_paid';
                    $label .= ' (not paid)';
                }
                $cols[$key] ??= ['label' => $label, 'sort' => $sort];
                $per[$idx][$key] = Decimal::add($per[$idx][$key] ?? '0', $l['amount']);
            }
        }
        uasort($cols, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        $rows = [];
        $colSum = array_fill_keys(array_keys($cols), '0');
        $sum = array_fill_keys(['gross', 'deductions', 'employee_contribution', 'tax', 'net'], '0');
        foreach ($items as $idx => $i) {
            $r = $i['results'];
            $cells = [$i['no'], $i['name']];
            foreach (array_keys($cols) as $k) {
                $a = $per[$idx][$k] ?? '0';
                $colSum[$k] = Decimal::add($colSum[$k], $a);
                $cells[] = Decimal::round($a, 2);
            }
            $tail = ['gross' => $r['gross'], 'deductions' => $r['deductions'], 'employee_contribution' => self::employee_contribution($r), 'tax' => self::tax($r),  'net' => $r['net']];
            foreach ($tail as $k => $x) {
                $sum[$k] = Decimal::add($sum[$k], $x);
                $cells[] = $x;
            }
            $rows[] = ['cells' => $cells, 'hold' => $i['hold'], 'indent' => 0];
        }

        return [
            'head' => array_merge(['Employee no', 'Name'], array_column(array_values($cols), 'label'), ['Gross', 'Deductions', 'EPF / MSPS', 'Tax', 'Net pay']), 'textCols' => 2, 'rows' => $rows,
            'foot' => ['', 'Total', ...self::money(array_values($colSum)), ...self::money(array_values($sum))],
        ];
    }

    private static function cost(array $items, array $levelNames): array
    {
        $agg = [];
        $add = function (string $key, int $level, string $name, string $sort, bool $leaf, array $r) use (&$agg) {
            $agg[$key] ??= ['level' => $level, 'name' => $name, 'sort' => $sort, 'leaf' => $leaf, 'count' => 0, 'gross' => '0', 'deductions' => '0', 'employee_contribution' => '0', 'tax' => '0', 'net' => '0', 'employer' => '0'];
            $agg[$key]['count']++;
            foreach (['gross' => $r['gross'], 'deductions' => $r['deductions'], 'employee_contribution' => self::employee_contribution($r), 'tax' => self::tax($r), 'net' => $r['net'], 'employer' => self::employer($r)] as $k => $x) {
                $agg[$key][$k] = Decimal::add($agg[$key][$k], $x);
            }
        };

        foreach ($items as $i) {
            $r = $i['results'];
            $cc = $r['cost_center'] ?? null;
            if (! is_array($cc) || ! isset($cc['groups'], $cc['cost_center_id'])) {
                $add('none', 0, 'Not available (recalculate the run)', "\\xFF", false, $r);
                continue;
            }
            $ids = [];
            $names = [];
            $depth = 0;
            foreach ([1, 2] as $lv) {
                $g = $cc['groups'][$lv] ?? null;
                if (! $g) {
                    break;
                }
                $ids[] = 'g'.$g['id'];
                $names[] = $g['name'];
                $depth++;
                $add(implode('/', $ids), $depth, $g['name'], implode("\\0", $names), false, $r);
            }
            $ids[] = 'c'.$cc['cost_center_id'];
            $names[] = $cc['cost_center_name'];
            $add(implode('/', $ids), $depth + 1, $cc['cost_center_name'], implode("\\0", $names), true, $r);
        }
        uasort($agg, fn ($a, $b) => strcmp($a['sort'], $b['sort']));

        $leafName = $levelNames[3] ?? 'Cost center';
        $rows = [];
        $top = ['count' => 0, 'gross' => '0', 'deductions' => '0', 'employee_contribution' => '0', 'tax' => '0', 'net' => '0', 'employer' => '0'];
        foreach ($agg as $a) {
            $label = $a['level'] === 0 ? '' : ($a['leaf'] ? $leafName : ($levelNames[$a['level']] ?? 'Level '.$a['level']));
            $rows[] = ['cells' => [$a['name'], $label, (string) $a['count'], ...self::money([$a['gross'], $a['deductions'], $a['employee_contribution'], $a['tax'], $a['net'], $a['employer']])], 'hold' => false, 'indent' => max(0, $a['level'] - 1)];
            if ($a['level'] <= 1 && ! $a['leaf']) { // top-level groups (and the "not available" line) add up to the total
                $top['count'] += $a['count'];
                foreach (['gross', 'deductions', 'employee_contribution', 'tax', 'net', 'employer'] as $k) {
                    $top[$k] = Decimal::add($top[$k], $a[$k]);
                }
            }
        }

        return [
            'head' => ['Group / cost center', 'Level', 'Employees', 'Gross', 'Deductions', 'EPF / MSPS', 'Tax', 'Net pay', 'Employer cost'], 'textCols' => 3, 'rows' => $rows,
            'foot' => ['Total', '', (string) $top['count'], ...self::money([$top['gross'], $top['deductions'], $top['employee_contribution'], $top['tax'], $top['net'], $top['employer']])],
        ];
    }

    /** @param string[] $values @return string[] */
    private static function money(array $values): array
    {
        return array_map(fn ($v) => Decimal::round($v, 2), $values);
    }
}
