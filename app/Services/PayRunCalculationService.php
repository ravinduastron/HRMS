<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\EmployeeContributionRate;
use App\Models\EmployeeSalaryLine;
use App\Models\EmployeeSalaryVersion;
use App\Models\PayComponent;
use App\Models\PayInputAddition;
use App\Models\PayPeriod;
use App\Models\PayRun;
use App\Models\PayRunEmployee;
use App\Models\PayRunManualLine;
use App\Models\PayRunManualVar;
use App\Models\Scopes\BankAccountScope;
use App\Models\SchemePaySetting;
use App\Models\User;
use App\Payroll\Decimal;
use App\Payroll\PayRunCalculator;
use App\Payroll\PayRunDays;
use App\Payroll\PayRunStatus;
use App\Payroll\PayRunVariance;
use App\Payroll\Statutory\TaxYear;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads everything a pay run needs, runs PayRunCalculator for every employee and saves the results (encrypted) with their errors and warnings.
 * Nothing is read from attendance or leave. Manual entries (days, hours, variables, lines) are kept: recalculating only refreshes the results.
 * All in ONE transaction with the run locked, so a failure changes nothing. No amounts go to the audit log.
 */
class PayRunCalculationService
{
    public function __construct(
        private LoanService $loans,
        private HirePurchaseService $hirePurchases,
        private StatutoryService $statutory,
        private CostCenterService $costCenters,
        private PayInputService $inputs,
    ) {}

    /** @return array the saved summary */
    public function calculate(PayRun $run, User $by): array
    {
        return DB::transaction(function () use ($run, $by) {
            $run = PayRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! PayRunStatus::canCalculate($run->status)) {
                throw ValidationException::withMessages(['run' => 'This pay run is '.strtolower(PayRunStatus::ALL[$run->status] ?? $run->status).', so it cannot be calculated.']);
            }
            $period = PayPeriod::withoutGlobalScopes()->findOrFail($run->pay_period_id);
            $rows = PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['run' => 'The pay run has no employees.']);
            }

            $end = $period->period_end->copy();
            $from = $period->period_start->toDateString();
            $to = $end->toDateString();
            $ids = $rows->pluck('employee_id')->map(fn ($i) => (int) $i)->all();
            $employees = Employee::withoutGlobalScopes()->whereIn('id', $ids)->get()->keyBy('id');

            $cycles = (int) PayPeriod::withoutGlobalScopes()->where('scheme_id', $period->scheme_id)->where('year', $period->year)->where('month', $period->month)->max('cycle_no');
            $periodIn = [
                'from' => $from, 'to' => $to, 'days' => PayRunDays::periodDays($from, $to), 'month_days' => Carbon::create($period->year, $period->month, 1)->daysInMonth,
                'cycle_no' => (int) $period->cycle_no, 'cycles' => max(1, $cycles), 'statutory_applies' => (bool) $period->statutory_applies,
                'tax_year_start' => TaxYear::for($period->period_start, (int) config('statutory.tax_year_start_month', 4))['start'],
            ];

            // ---- shared data ----
            $components = $this->components($end);
            $salary = $this->salary($ids, $end);
            $inputs = $this->inputs->amountsForRun($period, $ids);
            $inputTaxable = $this->inputs->taxableForRun($period, $ids);
            $additions = [];
            PayInputAddition::withoutGlobalScopes()->where('pay_period_id', $period->id)->whereIn('employee_id', $ids)->get(['employee_id', 'pay_component_id'])
                ->each(function ($a) use (&$additions) {
                    $additions[$a->employee_id][$a->pay_component_id] = true;
                });
            $vars = PayRunManualVar::withoutGlobalScopes()->where('pay_run_id', $run->id)->get()->groupBy('pay_run_employee_id');
            $manual = PayRunManualLine::withoutGlobalScopes()->where('pay_run_id', $run->id)->orderBy('id')->get()->groupBy('pay_run_employee_id');

            $month = Carbon::create($period->year, $period->month, 1);
            $loanDue = $this->loans->dueForPeriod($month, $ids, true);
            $hpDue = $this->hirePurchases->dueForPeriod($month, $ids, true);

            $rates = $this->statutory->ratesAt($end);
            $table1 = $this->statutory->taxTableVersionAt('apit_monthly', $end);
            $dividend = $this->statutory->taxTableVersionAt('dividend', $end);
            $own = EmployeeContributionRate::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('approval_status', 'approved')
                ->whereDate('effective_from', '<=', $to)->orderByDesc('effective_from')->orderByDesc('id')->get()->unique('employee_id')
                ->mapWithKeys(fn ($r) => [$r->employee_id => $r->employee_rate !== null ? Decimal::plain((string) $r->employee_rate) : null]);

            $costCenters = $this->costCenters->snapshots($ids, $end);
            $banks = BankAccount::withoutGlobalScope(BankAccountScope::class)->payable()->whereIn('employee_id', $ids)->with(['bank', 'branch'])->get()->keyBy('employee_id');
            $previous = $this->previous($ids, $period, $run->id);
            $cash = (SchemePaySetting::find($period->scheme_pay_setting_id)?->disbursement ?? 'bank') === 'cash';

            // ---- every employee ----
            $groupIssues = ['error' => [], 'warning' => []];
            $tot = array_fill_keys(['gross', 'deductions', 'statutory_employee', 'net', 'employer_fund', 'employer_etf', 'employer_components', 'held_net'], '0');
            $ok = $withErrors = $withWarnings = 0;
            $var = ['compared' => 0, 'flagged' => 0, 'new' => 0, 'previous_net' => '0', 'this_net' => '0'];
            $thr = (string) config('payruns.variance_percent', 20);
            $min = (string) config('payruns.variance_min_amount', '1000');
            $now = now();

            foreach ($rows as $row) {
                $eid = (int) $row->employee_id;
                $e = $employees[$eid];
                $sal = $salary[$eid] ?? ['lines' => [], 'max_hours' => null, 'exempt' => false];
                $extraErr = [];
                $extraWarn = [];

                // loans and hire purchase: once a month, in the cycle the component says ("every period" = the first cycle)
                $sys = [];
                $taken = ['loans' => [], 'hire_purchases' => []];
                $take = [];
                foreach ($loanDue[$eid]['lines'] ?? [] as $l) {
                    if ($l['overdue']) {
                        $extraErr[] = 'Loan installments of earlier months were never deducted (overdue). Settle or record them before this run.';
                        continue;
                    }
                    if (! $l['capital_component_id'] || ! $l['interest_component_id']) {
                        $extraErr[] = "Loan {$l['reference']} has a loan type without capital and interest pay items.";
                        continue;
                    }
                    $rule = $components[$l['capital_component_id']]['v']['pay_cycle_rule'] ?? 'every_period';
                    if (PayRunCalculator::cycleApplies($rule, $periodIn['cycle_no'], $periodIn['cycles'], true)) {
                        $take[] = $l;
                        $taken['loans'][] = $l['installment_id'];
                    }
                }
                foreach ($this->loans->componentAmounts($take) as $cid => $a) {
                    $sys[$cid] = Decimal::add($sys[$cid] ?? '0', $a);
                }
                $hpTake = [];
                $hpOverdue = 0;
                foreach ($hpDue[$eid]['lines'] ?? [] as $l) {
                    if ($l['overdue']) {
                        $hpOverdue++;
                        continue;
                    }
                    $rule = $components[$l['pay_component_id']]['v']['pay_cycle_rule'] ?? 'every_period';
                    if (PayRunCalculator::cycleApplies($rule, $periodIn['cycle_no'], $periodIn['cycles'], true)) {
                        $hpTake[] = $l;
                        $taken['hire_purchases'][] = $l['installment_id'];
                    }
                }
                foreach ($this->hirePurchases->componentAmounts($hpTake) as $cid => $a) {
                    $sys[$cid] = Decimal::add($sys[$cid] ?? '0', $a);
                }
                if ($hpOverdue) {
                    $extraWarn[] = "{$hpOverdue} hire purchase installment(s) of earlier months were never deducted and are NOT included. Decide how to recover them.";
                }
                if (! empty($hpDue[$eid]['lines']) && HirePurchaseService::hasLeft($e)) {
                    $extraWarn[] = 'The employee has left or is inactive but still has hire purchase installments. Nothing is stopped automatically.';
                }
                if (HirePurchaseService::hasLeft($e) && \App\Models\Loan::withoutGlobalScopes()->where('employee_id', $eid)->where('status', 'active')->exists()) {
                    $extraWarn[] = 'The employee has left or is inactive but still has an active loan. Decide how it is recovered.';
                }

                $r = PayRunCalculator::employee([
                    'period' => $periodIn,
                    'employee' => [
                        'no' => $e->employee_no, 'name' => $e->display_name ?? $e->full_name ?? $e->employee_no, 'fund' => $e->provident_fund,
                        'joined' => $e->date_joined?->toDateString(), 'last' => $e->last_working_date?->toDateString(), 'exempt' => $sal['exempt'], 'max_hours' => $sal['max_hours'],
                    ],
                    'employed_days' => PayRunDays::employed($from, $to, $e->date_joined?->toDateString(), $e->last_working_date?->toDateString()),
                    'days_to_pay' => $row->days_to_pay !== null ? (string) $row->days_to_pay : null,
                    'hours_to_pay' => $row->hours_to_pay !== null ? (string) $row->hours_to_pay : null,
                    'lines' => $sal['lines'], 'additions' => $additions[$eid] ?? [], 'inputs' => $inputs[$eid] ?? [], 'input_taxable' => $inputTaxable[$eid] ?? [], 'system_amounts' => $sys,
                    'manual_vars' => ($vars[$row->id] ?? collect())->mapWithKeys(fn ($v) => [$v->name => (string) $v->value])->all(),
                    'manual_lines' => ($manual[$row->id] ?? collect())->map(fn ($l) => ['component_id' => $l->pay_component_id, 'amount' => (string) $l->amount, 'reason' => $l->reason, 'taxable' => $l->taxable_amount !== null ? (string) $l->taxable_amount : null])->all(),
                    'components' => $components, 'rates' => $rates?->rates(), 'tax_slabs' => $table1?->toSlabs(), 'dividend_slabs' => $dividend?->toSlabs(),
                    'own_rate' => $own[$eid] ?? null, 'rounding' => StatutoryService::rounding(),
                ]);

                if (($costCenters[$eid] ?? null) === null) {
                    $extraErr[] = 'No cost center is assigned at the end of the period (Payroll > Cost centers).';
                }
                $bank = $banks->get($eid);
                if (! $bank && ! $cash) {
                    $extraWarn[] = 'No active approved bank account (the scheme is paid by bank transfer).';
                }

                $errors = array_values(array_unique(array_merge($r['errors'], $extraErr)));
                $warnings = array_values(array_unique(array_merge($r['warnings'], $extraWarn)));
                $results = $r['results'];
                if ($results !== null) {
                    $results['cost_center'] = $costCenters[$eid] ?? null;
                    $results['bank'] = $bank ? [
                        'account_id' => $bank->id, 'bank' => $bank->bank->name, 'bank_code' => $bank->bank->code, 'branch' => $bank->branch->name, 'branch_code' => $bank->branch->code,
                        'last4' => $bank->account_last4, 'holder' => $bank->account_holder_name,
                    ] : null;
                    $results['installments'] = $taken;
                }
                $net = $errors ? null : $r['net'];

                // variance against the same employee's previous run (never with amounts in the warning text)
                if ($results !== null && $net !== null) {
                    if ($prev = $previous[$eid] ?? null) {
                        $v = PayRunVariance::compare($prev['net'], $net, $thr, $min);
                        $results['variance'] = [
                            'run_id' => $prev['run_id'], 'run' => $prev['run'], 'status' => $prev['status'], 'period' => $prev['period'],
                            'gross' => $prev['gross'], 'net' => $prev['net'], 'delta' => $v['delta'], 'pct' => $v['pct'], 'flagged' => $v['flagged'],
                        ];
                        $var['compared']++;
                        $var['previous_net'] = Decimal::add($var['previous_net'], $prev['net']);
                        $var['this_net'] = Decimal::add($var['this_net'], $net);
                        if ($v['flagged']) {
                            $var['flagged']++;
                            $warnings[] = PayRunVariance::message($v['pct'], $prev['run'], $prev['period']);
                        }
                    } else {
                        $var['new']++;
                    }
                }

                $row->forceFill(['results' => $results, 'net_pay' => $net, 'errors' => $errors ?: null, 'warnings' => $warnings ?: null, 'updated_at' => $now])->save();

                foreach ($errors as $m) {
                    $groupIssues['error'][$m]['n'] = ($groupIssues['error'][$m]['n'] ?? 0) + 1;
                    $groupIssues['error'][$m]['sample'][] = $e->employee_no;
                }
                foreach ($warnings as $m) {
                    $groupIssues['warning'][$m]['n'] = ($groupIssues['warning'][$m]['n'] ?? 0) + 1;
                    $groupIssues['warning'][$m]['sample'][] = $e->employee_no;
                }
                $errors ? $withErrors++ : $ok++;
                $warnings ? $withWarnings++ : null;

                if ($results !== null && ! $errors) {
                    $tot['gross'] = Decimal::add($tot['gross'], $results['gross']);
                    $tot['deductions'] = Decimal::add($tot['deductions'], $results['deductions']);
                    $tot['statutory_employee'] = Decimal::add($tot['statutory_employee'], Decimal::add(Decimal::add($results['statutory']['employee_fund'], $results['statutory']['apit']), $results['statutory']['dividend_tax']));
                    $tot['net'] = Decimal::add($tot['net'], $results['net']);
                    $tot['employer_fund'] = Decimal::add($tot['employer_fund'], $results['employer']['fund']);
                    $tot['employer_etf'] = Decimal::add($tot['employer_etf'], $results['employer']['etf']);
                    $tot['employer_components'] = Decimal::add($tot['employer_components'], $results['employer']['components']);
                    if ($row->on_hold) {
                        $tot['held_net'] = Decimal::add($tot['held_net'], $results['net']);
                    }
                }
            }

            [$dp, $mode] = StatutoryService::rounding();
            $tot = array_map(fn ($v) => Decimal::round($v, $dp, $mode), $tot);
            $tot['to_pay_now'] = Decimal::round(Decimal::sub($tot['net'], $tot['held_net']), $dp, $mode);
            $issues = [];
            foreach ($groupIssues as $kind => $list) {
                foreach ($list as $message => $d) {
                    $issues[] = ['kind' => $kind, 'message' => $message, 'count' => $d['n'], 'sample' => array_slice($d['sample'], 0, 8)];
                }
            }
            usort($issues, fn ($a, $b) => [$a['kind'] === 'error' ? 0 : 1, -$a['count']] <=> [$b['kind'] === 'error' ? 0 : 1, -$b['count']]);

            $summary = [
                'employees' => $rows->count(), 'ok' => $ok, 'with_errors' => $withErrors, 'with_warnings' => $withWarnings, 'totals' => $tot, 'issues' => $issues,
                'period_open' => $period->status === 'open',
                'variance' => ['compared' => $var['compared'], 'flagged' => $var['flagged'], 'new' => $var['new'], 'threshold' => $thr, 'min_amount' => $min,
                    'previous_net' => Decimal::round($var['previous_net'], $dp, $mode), 'this_net' => Decimal::round($var['this_net'], $dp, $mode)],
                'rates_from' => $rates?->effective_from->toDateString(), 'tax_table' => $table1?->label, 'dividend_table' => $dividend?->label,
            ];
            $run->forceFill([
                'status' => 'calculated', 'calculated_at' => $now, 'calculated_by_name' => $by->name, 'reviewed_at' => null, 'reviewed_by_name' => null, 'calc_summary' => $summary,
            ])->save();

            Audit::log('pay_run.calculated', $run, "{$run->label()} calculated: {$ok} without problems, {$withErrors} with errors",
                context: ['employees' => $rows->count(), 'with_errors' => $withErrors, 'with_warnings' => $withWarnings, 'scheme_id' => $run->scheme_id]);

            return $summary;
        });
    }

    /**
     * The same employees' latest earlier run (calculated, reviewed, approved or locked; not cancelled) whose period ended before this one started,
     * within config payruns.variance_lookback_days. Net and gross are decrypted here.
     *
     * @return array<int, array{run_id: int, run: string, status: string, period: string, net: string, gross: string}>
     */
    private function previous(array $ids, PayPeriod $period, int $runId): array
    {
        $cut = $period->period_start->toDateString();
        $floor = $period->period_start->copy()->subDays((int) config('payruns.variance_lookback_days', 120))->toDateString();
        $out = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $cand = DB::table('pay_run_employees as e')
                ->join('pay_runs as r', 'r.id', '=', 'e.pay_run_id')->join('pay_periods as p', 'p.id', '=', 'r.pay_period_id')
                ->whereIn('e.employee_id', $chunk)->where('e.pay_run_id', '!=', $runId)->whereIn('r.status', ['calculated', 'reviewed', 'approved', 'locked'])
                ->whereNotNull('e.net_pay')->where('p.period_end', '<', $cut)->where('p.period_end', '>=', $floor)
                ->orderByDesc('p.period_end')->orderByDesc('r.id')
                ->get(['e.id as row_id', 'e.employee_id', 'r.id as run_id', 'r.status', 'p.period_start', 'p.cycle_no'])->unique('employee_id');
            if ($cand->isEmpty()) {
                continue;
            }
            $rows = PayRunEmployee::withoutGlobalScopes()->whereIn('id', $cand->pluck('row_id'))->get()->keyBy('id');
            foreach ($cand as $c) {
                $row = $rows->get($c->row_id);
                if (! $row || $row->net_pay === null) {
                    continue;
                }
                $out[(int) $c->employee_id] = [
                    'run_id' => (int) $c->run_id, 'run' => 'PR-'.str_pad((string) $c->run_id, 6, '0', STR_PAD_LEFT), 'status' => $c->status,
                    'period' => Carbon::parse($c->period_start)->format('M Y').' · cycle '.$c->cycle_no,
                    'net' => (string) $row->net_pay, 'gross' => (string) ($row->results['gross'] ?? '0'),
                ];
            }
        }

        return $out;
    }

    /** @return array<int, array> every pay component with the version in force at $end */
    private function components(Carbon $end): array
    {
        $out = [];
        foreach (PayComponent::with(['versions', 'group'])->get() as $c) {
            $v = $c->current($end);
            $out[$c->id] = [
                'code' => $c->code, 'name' => $c->name, 'type' => $c->type, 'active' => (bool) $c->is_active, 'order' => (int) $c->payslip_order,
                'def' => $v?->toDefinition($c),
                'v' => $v ? [
                    'payment_timing' => $v->payment_timing, 'pay_cycle_rule' => $v->pay_cycle_rule, 'proration' => $v->proration,
                    'tax_treatment' => $v->tax_treatment ?? 'regular', 'taxable_percentage' => (string) ($v->taxable_percentage ?? '100'),
                    'epf' => (bool) $v->epf_applicable, 'msps' => (bool) $v->msps_applicable, 'etf' => (bool) $v->etf_applicable, 'tax' => (bool) $v->tax_applicable,
                ] : null,
                'group' => $c->group ? ['id' => $c->group->id, 'name' => $c->group->name, 'combine' => (bool) $c->group->combine_on_payslip, 'order' => (int) $c->group->payslip_order] : null,
            ];
        }

        return $out;
    }

    /** @return array<int, array{max_hours: ?string, exempt: bool, lines: array}> employee id => the salary in force at $end */
    private function salary(array $ids, Carbon $end): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $versions = EmployeeSalaryVersion::withoutGlobalScopes()->whereIn('employee_id', $chunk)->where('approval_status', 'approved')
                ->whereDate('effective_from', '<=', $end->toDateString())->orderByDesc('effective_from')->orderByDesc('id')
                ->get(['id', 'employee_id', 'max_hours', 'statutory_exempt'])->unique('employee_id');
            $owner = $versions->pluck('employee_id', 'id');
            foreach ($versions as $v) {
                $out[$v->employee_id] = ['max_hours' => $v->max_hours !== null ? (string) $v->max_hours : null, 'exempt' => (bool) $v->statutory_exempt, 'lines' => []];
            }
            foreach ($owner->keys()->chunk(500) as $vids) {
                EmployeeSalaryLine::whereIn('employee_salary_version_id', $vids->all())->get(['employee_salary_version_id', 'pay_component_id', 'amount', 'taxable_amount', 'rate_basis'])
                    ->each(function ($l) use ($owner, &$out) {
                        $out[$owner[$l->employee_salary_version_id]]['lines'][$l->pay_component_id] = ['amount' => $l->amount !== null ? (string) $l->amount : null, 'basis' => $l->rate_basis ?: 'monthly', 'taxable' => $l->taxable_amount !== null ? (string) $l->taxable_amount : null];
                    });
            }
        }

        return $out;
    }
}
