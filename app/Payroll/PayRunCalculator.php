<?php

namespace App\Payroll;

use App\Models\PayComponent;
use App\Payroll\Statutory\ContributionCalculator;
use App\Payroll\Statutory\DividendTax;
use App\Payroll\Statutory\SlabTax;
use App\Payroll\Statutory\TaxBase;

/**
 * A fixed taxable amount replaces the component's taxable percentage. It follows the same daily / hourly / proration rule as the
 * amount it belongs to; one typed for the period (pay input, manual line) is used as typed and wins over the salary's.
 * "Not Paid" components (payment_timing not_paid) are left out of gross, deductions, net and the EPF / MSPS / ETF bases:
 * they count only for tax. Type "non_cash" is calculated like an earning.
 *
 * Calculates ONE employee's pay for a pay run. Plain arrays in, plain arrays out: no database, no framework.
 * The caller (PayRunCalculationService) loads everything and passes it in; nothing here reads attendance or leave.
 *
 * Input:
 *  period      from, to, days, month_days, cycle_no, cycles, statutory_applies, tax_year_start
 *  employee    no, name, fund (epf|msps), joined, last, exempt (bool), max_hours (?string)
 *  employed_days (int), days_to_pay (?string), hours_to_pay (?string)
 *  lines       component id => [amount => ?string, basis => monthly|daily|hourly, taxable => ?string]   (salary in force at the period end)
 *  additions   component id => true          (added for this period only)
 *  inputs      component id => amount        (pay inputs of the period)
 *  input_taxable component id => amount      (fixed taxable amounts entered with them; optional)
 *  system_amounts component id => amount     (loans, hire purchases: already filtered to this cycle)
 *  manual_vars name => value;  manual_lines [[component_id, amount, reason, taxable => ?string]]
 *  components  component id => [code, name, type, active, def (?array), v (?array), group, order]
 *  rates (?array), tax_slabs (?array), dividend_slabs (?array), own_rate (?string), rounding [dp, mode]
 *
 * @return array{errors: string[], warnings: string[], results: ?array, net: ?string}
 */
final class PayRunCalculator
{
    /** Components paid outside the run. */
    public const OUTSIDE_TIMING = ['expense_claim', 'separate'];

    /** Does a component with this "Applies in" rule belong to this cycle? $everyMeansFirst: for once-a-month items (loan and hire purchase installments) "every period" means the first cycle. */
    public static function cycleApplies(string $rule, int $cycleNo, int $cycles, bool $everyMeansFirst = false): bool
    {
        return match ($rule) {
            'first_period' => $cycleNo === 1,
            'last_period' => $cycleNo === $cycles,
            default => $everyMeansFirst ? $cycleNo === 1 : true,
        };
    }

    public static function employee(array $in): array
    {
        Decimal::ensureAvailable();
        $err = [];
        $warn = [];
        $p = $in['period'];
        $emp = $in['employee'];
        [$dp, $mode] = $in['rounding'];
        $comps = $in['components'];
        $round = fn (string $v) => Decimal::round($v, $dp, $mode);

        if (! $in['lines']) {
            $err[] = 'No salary is in force at the end of the period.';
        }

        // ---- days, hours and the variables formulas can use ----
        $periodDays = (int) $p['days'];
        $daysGiven = $in['days_to_pay'] !== null;
        $days = Decimal::make($daysGiven ? $in['days_to_pay'] : (string) (int) $in['employed_days']);
        $hoursGiven = $in['hours_to_pay'] !== null;
        $paidHours = $hoursGiven ? Decimal::make($in['hours_to_pay']) : '0';
        $maxHours = $emp['max_hours'] !== null ? Decimal::make($emp['max_hours']) : null;
        if ($hoursGiven && $maxHours !== null && Decimal::cmp($maxHours, '0') > 0 && Decimal::cmp($paidHours, $maxHours) > 0) {
            $warn[] = 'Hours to pay ('.$paidHours.') are above the hours limit ('.$maxHours.'): the limit is paid.';
            $paidHours = $maxHours;
        }

        $values = array_fill_keys(SystemVariables::names(), '0');
        $values['PERIOD_DAYS'] = (string) $periodDays;
        $values['DAYS_IN_MONTH'] = (string) (int) $p['month_days'];
        foreach ($in['manual_vars'] as $name => $v) {
            $values[$name] = Decimal::plain(Decimal::make($v));
        }
        $values['PAID_DAYS'] = $days;
        $values['PAID_HOURS'] = $paidHours;
        $values['MAX_HOURS'] = $maxHours === null ? '0' : $maxHours;

        // ---- which components take part ----
        $members = $in['lines'];
        foreach (array_keys($in['additions']) as $cid) {
            $members[$cid] ??= ['amount' => null, 'basis' => 'monthly'];
        }
        foreach (array_keys($in['system_amounts']) as $cid) {
            $members[$cid] ??= ['amount' => null, 'basis' => 'monthly'];
        }

        $defs = [];
        $byCode = [];
        foreach ($members as $cid => $m) {
            $c = $comps[$cid] ?? null;
            if (! $c) {
                continue;
            }
            $code = $c['code'];
            if (! $c['active']) {
                $warn[] = "{$code} is inactive and was left out.";
                continue;
            }
            if ($c['def'] === null || $c['v'] === null) {
                $err[] = "{$code} has no calculation in force at the end of the period.";
                continue;
            }
            if ($c['v']['payment_timing'] === 'expense_claim') {
                continue;
            }
            if ($c['v']['payment_timing'] === 'separate' || $c['v']['tax_treatment'] === 'lump_sum') {
                $warn[] = "{$code} is paid separately or is a lump sum (bonus), so it is not in the pay run.";
                continue;
            }
            $defs[$code] = $c['def'];
            $byCode[$code] = $cid;
        }
        foreach ($in['system_amounts'] as $cid => $amount) {
            $c = $comps[$cid] ?? null;
            if (Decimal::cmp((string) $amount, '0') > 0 && (! $c || ! isset($byCode[$c['code']]))) {
                $err[] = 'A loan or hire purchase installment cannot be deducted because its pay item ('.($c['code'] ?? 'unknown').') is not usable in the run.';
            }
        }

        // ---- amount of every leaf component ----
        $warnedWorking = [];
        $taxable = []; // code => fixed taxable amount (only where there is one)
        foreach ($byCode as $code => $cid) {
            $m = $members[$cid];
            $v = $comps[$cid]['v'];
            $method = $defs[$code]['method'];

            if ($method === 'input') {
                $values[$code] = $in['inputs'][$cid] ?? '0';
            } elseif ($method === 'system') {
                $values[$code] = $in['system_amounts'][$cid] ?? '0';
            } elseif ($method === 'variable' && isset($in['inputs'][$cid])) {
                $values[$code] = $in['inputs'][$cid]; // entered for this period: used as entered
            } elseif ($method === 'fixed' || $method === 'variable') {
                $amt = $m['amount'];
                if ($amt === null) {
                    if ($method === 'variable') {
                        $warn[] = "No amount was entered for {$code}: 0 is used. Enter it under Pay inputs.";
                    } else {
                        $err[] = "{$code} has no amount on the employee's salary.";
                    }
                    $values[$code] = '0';
                    continue;
                }
                $amt = Decimal::make($amt);
                $basis = $m['basis'] ?? 'monthly';
                if ($basis === 'daily') {
                    if (! $daysGiven) {
                        $err[] = "Days to pay are needed for the daily-wage line {$code}.";
                        $values[$code] = '0';
                    } else {
                        $values[$code] = Decimal::mul($amt, $days);
                    }
                } elseif ($basis === 'hourly') {
                    if (! $hoursGiven) {
                        $err[] = "Hours to pay are needed for the hourly line {$code}.";
                        $values[$code] = '0';
                    } else {
                        $values[$code] = Decimal::mul($amt, $paidHours);
                    }
                } elseif ($v['proration'] === 'calendar_days' && Decimal::cmp($days, (string) $periodDays) !== 0) {
                    $values[$code] = Decimal::div(Decimal::mul($amt, $days), (string) $periodDays);
                } else {
                    if ($v['proration'] === 'working_days' && ! isset($warnedWorking[$code])) {
                        $warnedWorking[$code] = true;
                        $warn[] = "{$code} is prorated by working days, which is not applied (no attendance): the full amount is used. Use days to pay with a calendar-day component, or a manual line.";
                    }
                    $values[$code] = $amt;
                }
            }

            // ---- fixed taxable amount, if one was entered ----
            if (! $v['tax'] || ! in_array($method, ['fixed', 'variable', 'input'], true)) {
                continue;
            }
            $entered = isset($in['inputs'][$cid]) && $method !== 'fixed';
            $t = $entered ? ($in['input_taxable'][$cid] ?? null) : null;
            if ($t === null && $method !== 'input' && ($m['taxable'] ?? null) !== null) {
                $t = Decimal::make($m['taxable']);
                $basis = $m['basis'] ?? 'monthly';
                if ($basis === 'daily') {
                    $t = Decimal::mul($t, $days);
                } elseif ($basis === 'hourly') {
                    $t = Decimal::mul($t, $paidHours);
                } elseif ($v['proration'] === 'calendar_days' && Decimal::cmp($days, (string) $periodDays) !== 0) {
                    $t = Decimal::div(Decimal::mul($t, $days), (string) $periodDays);
                }
            }
            if ($t !== null) {
                $taxable[$code] = Decimal::round(Decimal::make($t), (int) ($defs[$code]['rounding_dp'] ?? 2), $defs[$code]['rounding_mode'] ?? 'half_up');
            }
        }

        // ---- formulas, in dependency order ----
        try {
            $calc = (new ComponentCalculator)->calculate($defs, $values);
        } catch (FormulaException $e) {
            $err[] = $e->getMessage();

            return ['errors' => array_values(array_unique($err)), 'warnings' => $warn, 'results' => null, 'net' => null];
        }

        // ---- lines and totals ----
        $lines = [];
        $gross = $ded = $employerCost = $nonCash = $notPaid = '0';
        $baseLines = [];
        foreach ($calc['order'] as $code) {
            $r = $calc['results'][$code];
            $cid = $byCode[$code];
            $c = $comps[$cid];
            $v = $c['v'];
            $applies = $defs[$code]['method'] === 'system' || self::cycleApplies($v['pay_cycle_rule'], (int) $p['cycle_no'], (int) $p['cycles']);

            $paid = $v['payment_timing'] !== 'not_paid';
            $fixedTaxable = $taxable[$code] ?? null;
            if ($applies && $fixedTaxable !== null && Decimal::cmp($fixedTaxable, $r['value']) > 0) {
                $warn[] = "The taxable amount of {$code} is more than its amount. Check it.";
            }

            $lines[] = [
                'paid' => $paid, 'taxable' => $fixedTaxable, 'kind' => 'component', 'id' => $cid, 'code' => $code, 'name' => $c['name'], 'type' => $c['type'], 'method' => $r['method'],
                'group' => $c['group'], 'order' => $c['order'], 'basis' => $members[$cid]['basis'] ?? 'monthly', 'amount' => $r['value'], 'applies' => $applies,
            ];
            if (! $applies) {
                continue;
            }
            [$gross, $ded, $employerCost] = self::tally($c['type'], $r['value'], $paid, $gross, $ded, $employerCost);
            [$nonCash, $notPaid] = self::separately($c['type'], $r['value'], $paid, $nonCash, $notPaid);
            if (in_array($c['type'], PayComponent::PAY_TYPES, true)) {
                $baseLines[] = self::baseLine($c['type'], $r['value'], $v, $fixedTaxable);
            }
        }

        foreach ($in['manual_lines'] as $ml) {
            $c = $comps[$ml['component_id']] ?? null;
            if (! $c || $c['v'] === null || ! in_array($c['type'], PayComponent::PAY_TYPES, true)) {
                $err[] = 'A manual line uses a pay component that is not an earning, non cash item or deduction in force at the end of the period.';
                continue;
            }
            $paid = $c['v']['payment_timing'] !== 'not_paid';
            $fixedTaxable = $c['v']['tax'] && ($ml['taxable'] ?? null) !== null ? $round(Decimal::make($ml['taxable'])) : null;
            $lines[] = [
                'paid' => $paid, 'taxable' => $fixedTaxable, 'kind' => 'manual', 'id' => $ml['component_id'], 'code' => $c['code'], 'name' => $c['name'], 'type' => $c['type'], 'method' => 'manual',
                'group' => $c['group'], 'order' => $c['order'], 'basis' => 'monthly', 'amount' => $round(Decimal::make($ml['amount'])), 'applies' => true, 'reason' => $ml['reason'] ?? null,
            ];
            [$gross, $ded, $employerCost] = self::tally($c['type'], $ml['amount'], $paid, $gross, $ded, $employerCost);
            [$nonCash, $notPaid] = self::separately($c['type'], $ml['amount'], $paid, $nonCash, $notPaid);
            $baseLines[] = self::baseLine($c['type'], $ml['amount'], $c['v'], $fixedTaxable);
        }

        usort($lines, fn ($a, $b) => [$a['group']['order'] ?? 999, $a['order'], $a['code'], $a['kind']] <=> [$b['group']['order'] ?? 999, $b['order'], $b['code'], $b['kind']]);

        // ---- statutory: EPF / MSPS / ETF and tax ----
        $base = function (string $flag) use ($baseLines) {
            $t = '0';
            foreach ($baseLines as $l) {
                if ($l[$flag]) {
                    $t = $l['sign'] > 0 ? Decimal::add($t, $l['amount']) : Decimal::sub($t, $l['amount']);
                }
            }

            return Decimal::cmp($t, '0') > 0 ? $t : '0';
        };
        $fund = $emp['fund'];
        $fundBase = $base($fund === 'msps' ? 'msps' : 'epf');
        $etfBase = $base('etf');
        $zero = $round('0'); // unused statutory amounts print as 0.00, like the others
        $epfEmployee = $employerFund = $etf = $apit = $dividendTax = $zero;
        $contribution = null;
        $taxLines = array_map(fn ($l) => ['amount' => $l['amount'], 'taxable' => $l['tax'], 'treatment' => $l['treatment'], 'percentage' => $l['percentage'], 'taxable_amount' => $l['taxable_amount'], 'sign' => $l['sign']], $baseLines);
        $regularBase = TaxBase::split($taxLines, $dp, $mode)['regular'];
        $dividendBase = TaxBase::dividend($taxLines, $dp, $mode);

        if ($p['statutory_applies']) {
            if (! in_array($fund, ContributionCalculator::FUNDS, true)) {
                $err[] = 'The employee has no provident fund (EPF or MSPS) set.';
            } elseif (! $emp['exempt'] && (Decimal::cmp($fundBase, '0') > 0 || Decimal::cmp($etfBase, '0') > 0)) {
                if ($in['rates'] === null) {
                    $err[] = 'No EPF / MSPS / ETF rates are in force at the end of the period (Payroll > Statutory > Contribution rates).';
                } else {
                    $contribution = ContributionCalculator::calculate($fund, $fundBase, $etfBase, $in['rates'], $in['own_rate'], false, $dp, $mode);
                    $epfEmployee = $contribution['employee'];
                    $employerFund = $contribution['employer'];
                    $etf = $contribution['etf_employer'];
                }
            }
            if (Decimal::cmp($regularBase, '0') > 0) {
                if ($in['tax_slabs'] === null) {
                    $err[] = 'The monthly APIT tax table (Table 1) is not in force at the end of the period (Payroll > Statutory > Tax tables).';
                } else {
                    $apit = SlabTax::tax($in['tax_slabs'], $regularBase, $dp, $mode)['tax'];
                }
            }
            if ((int) $p['cycles'] > 1) {
                $warn[] = "This scheme is paid {$p['cycles']} times a month: EPF / MSPS / ETF and APIT are worked out on this cycle's pay only (APIT uses the monthly table).";
            }
            $joined = $emp['joined'];
            $last = $emp['last'];
            if (($joined !== null && $joined >= $p['tax_year_start']) || ($last !== null && $last <= $p['to'])) {
                $warn[] = 'The employee joined or leaves during this tax year: IRD Table 5 may apply. APIT was worked out with Table 1.';
            }
        }
        if (Decimal::cmp($dividendBase, '0') > 0) {
            if ($in['dividend_slabs'] === null) {
                $err[] = 'The dividend tax rate is not in force at the end of the period (Payroll > Statutory > Tax tables).';
            } else {
                $dividendTax = DividendTax::tax($in['dividend_slabs'], $dividendBase, $dp, $mode)['tax'];
            }
        }

        $gross = $round($gross);
        $ded = $round($ded);
        $net = $round(Decimal::sub(Decimal::sub(Decimal::sub(Decimal::sub($gross, $ded), $epfEmployee), $apit), $dividendTax));
        if (Decimal::cmp($net, '0') < 0) {
            $err[] = 'Net pay is negative. Check the deductions.';
        }
        $err = array_values(array_unique($err));

        $results = [
            'v' => 1,
            'employee' => ['no' => $emp['no'], 'name' => $emp['name'], 'fund' => $fund, 'exempt' => (bool) $emp['exempt']],
            'period' => ['from' => $p['from'], 'to' => $p['to'], 'days' => $periodDays, 'cycle_no' => (int) $p['cycle_no'], 'cycles' => (int) $p['cycles'], 'statutory_applies' => (bool) $p['statutory_applies']],
            'basis' => ['employed_days' => (int) $in['employed_days'], 'days_used' => Decimal::plain($days), 'days_entered' => $daysGiven, 'hours_used' => Decimal::plain($paidHours), 'hours_entered' => $hoursGiven, 'max_hours' => $maxHours === null ? null : Decimal::plain($maxHours)],
            'variables' => array_intersect_key($values, array_flip(SystemVariables::names())),
            'lines' => $lines,
            'gross' => $gross, 'deductions' => $ded,
            'non_cash' => $round($nonCash), // paid Non Cash items; already part of gross
            'not_paid' => $round($notPaid), // Not Paid earnings and Non Cash items; NOT part of gross or net
            'bases' => ['fund' => $round($fundBase), 'etf' => $round($etfBase), 'tax_regular' => $regularBase, 'dividend' => $dividendBase],
            'statutory' => [
                'applies' => (bool) $p['statutory_applies'], 'fund' => $fund,
                'employee_fund' => $epfEmployee, 'employee_rate' => $contribution ? Decimal::plain($contribution['employee_rate']) : null, 'rate_source' => $contribution['employee_rate_source'] ?? null,
                'apit' => $apit, 'dividend_tax' => $dividendTax,
            ],
            'employer' => ['fund' => $employerFund, 'etf' => $etf, 'components' => $round($employerCost)],
            'net' => $net,
        ];

        return ['errors' => $err, 'warnings' => $warn, 'results' => $results, 'net' => $err ? null : $net];
    }

    /** @return array{0: string, 1: string, 2: string} gross, deductions, employer cost */
    private static function tally(string $type, string $amount, bool $paid, string $gross, string $ded, string $employer): array
    {
        if (! $paid && in_array($type, PayComponent::PAY_TYPES, true)) {
            return [$gross, $ded, $employer];
        }

        return match ($type) {
            'earning', 'non_cash' => [Decimal::add($gross, $amount), $ded, $employer],
            'deduction' => [$gross, Decimal::add($ded, $amount), $employer],
            'employer_contribution' => [$gross, $ded, Decimal::add($employer, $amount)],
            default => [$gross, $ded, $employer],
        };
    }

    /** @return array{0: string, 1: string} totals shown on their own: paid Non Cash, and Not Paid earnings / Non Cash */
    private static function separately(string $type, string $amount, bool $paid, string $nonCash, string $notPaid): array
    {
        if (! in_array($type, PayComponent::EARNING_TYPES, true)) {
            return [$nonCash, $notPaid];
        }
        if (! $paid) {
            return [$nonCash, Decimal::add($notPaid, $amount)];
        }

        return [$type === 'non_cash' ? Decimal::add($nonCash, $amount) : $nonCash, $notPaid];
    }

    private static function baseLine(string $type, string $amount, array $v, ?string $taxableAmount = null): array
    {
        $paid = $v['payment_timing'] !== 'not_paid';

        return [
            'amount' => $amount, 'sign' => in_array($type, PayComponent::EARNING_TYPES, true) ? 1 : -1, 'taxable_amount' => $taxableAmount,
            'epf' => $paid && $v['epf'], 'msps' => $paid && $v['msps'], 'etf' => $paid && $v['etf'], 'tax' => (bool) $v['tax'],
            'treatment' => $v['tax_treatment'], 'percentage' => $v['taxable_percentage'],
        ];
    }
}
