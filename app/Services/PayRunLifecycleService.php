<?php

namespace App\Services;

use App\Models\CompanyBankAccount;
use App\Models\Employee;
use App\Models\EmployeeContributionRate;
use App\Models\EmployeeCostCenter;
use App\Models\EmployeeSalaryVersion;
use App\Models\HirePurchaseInstallment;
use App\Models\LoanInstallment;
use App\Models\PayComponentVersion;
use App\Models\PayInputAddition;
use App\Models\PayInputHistory;
use App\Models\PayPeriod;
use App\Models\PayRun;
use App\Models\PayRunEmployee;
use App\Models\SchemePaySetting;
use App\Models\StatutoryRateVersion;
use App\Models\TaxTableVersion;
use App\Models\User;
use App\Payroll\PayRunStatus;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Review, approve and lock a pay run. Every step runs in one transaction with the run locked and re-checks everything, so a screen that
 * showed "ready" a minute ago can never push a run through when something changed. Locking records the loan and hire purchase installments,
 * locks the pay period and snapshots the paying account. After approval the results can no longer change (only payment holds).
 * No amounts are written to the audit log.
 */
class PayRunLifecycleService
{
    public function __construct(
        private CostCenterService $costCenters,
        private PayPeriodService $periods,
        private LoanService $loans,
        private HirePurchaseService $hirePurchases,
    ) {}

    /* ------------------------------ checks ------------------------------ */

    /**
     * What stops a step (blocking) and what the person should know before taking it (notes). Used by the screen and by the actions.
     *
     * @param  string  $step  review | approve | lock
     * @return array{blocking: string[], notes: string[]}
     */
    public function checks(PayRun $run, string $step, ?User $by = null): array
    {
        $block = [];
        $notes = [];

        $need = PayRunStatus::requiredFor($step);
        if ($need === null) {
            return ['blocking' => ['Unknown step.'], 'notes' => []];
        }
        if ($run->status !== $need) {
            return ['blocking' => ["A pay run must be {$need} to {$step} it (this one is ".strtolower(PayRunStatus::ALL[$run->status] ?? $run->status).').'], 'notes' => []];
        }

        $period = PayPeriod::withoutGlobalScopes()->findOrFail($run->pay_period_id);
        $rows = PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->get(['id', 'employee_id', 'errors', 'on_hold']);
        $ids = $rows->pluck('employee_id')->map(fn ($i) => (int) $i)->all();

        $withErrors = $rows->filter(fn ($r) => ! empty($r->errors))->count();
        $uncalculated = PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->whereNull('results')->count();
        if ($uncalculated > 0) {
            $block[] = "{$uncalculated} employee(s) have no calculation. Recalculate the run.";
        }
        if ($withErrors > 0) {
            $block[] = "{$withErrors} employee(s) have errors. Fix them and recalculate.";
        }

        if ($stale = $this->staleReasons($run, $period, $ids)) {
            $block[] = 'Changed since the last calculation: '.implode(', ', $stale).'. Recalculate the run.';
        }

        if (in_array($step, ['approve', 'lock'], true)) {
            $missing = $this->costCenters->missing($ids, $period->period_end->copy());
            if ($missing->isNotEmpty()) {
                $block[] = $missing->count().' employee(s) have no cost center at the end of the period ('.$missing->take(8)->pluck('employee_no')->implode(', ').').';
            }

            $cash = (SchemePaySetting::find($period->scheme_pay_setting_id)?->disbursement ?? 'bank') === 'cash';
            $account = $run->company_bank_account_id ? CompanyBankAccount::find($run->company_bank_account_id) : null;
            if (! $cash && (! $account || ! $account->is_active)) {
                $block[] = 'Choose an active paying account for the run.';
            }
        }

        if ($step === 'approve' && $by && config('payruns.approver_differs_from_reviewer') && $run->reviewed_by && (int) $run->reviewed_by === (int) $by->id) {
            $block[] = 'This run must be approved by someone other than the person who reviewed it.';
        }

        if ($step === 'lock' && ! in_array($period->status, ['closed', 'locked'], true)) {
            $block[] = 'The pay period is still open. Close it (Pay periods) before locking the run.';
        }

        // ---- notes ----
        $sum = $run->calc_summary;
        if ($step === 'review' || $step === 'approve') {
            $warn = $sum['with_warnings'] ?? 0;
            if ($warn > 0) {
                $notes[] = "{$warn} employee(s) have warnings (open the run to read them).";
            }
            if (($sum['variance']['flagged'] ?? 0) > 0) {
                $notes[] = $sum['variance']['flagged'].' employee(s) are flagged on the variance check.';
            }
        }
        $held = $rows->where('on_hold', true)->count();
        if ($held > 0) {
            $notes[] = "{$held} employee(s) are on payment hold: they are calculated and recorded, but will not be paid until released.";
        }
        $inRuns = PayRunEmployee::withoutGlobalScopes()->where('pay_period_id', $period->id)->where('is_live', true)->pluck('employee_id')->all();
        $uncovered = Employee::withoutGlobalScopes()->payrollEligible()->where('scheme_id', $run->scheme_id)->whereNotIn('id', $inRuns)->count();
        if ($uncovered > 0) {
            $notes[] = "{$uncovered} payroll employee(s) of this scheme are in no run of this pay period.";
        }
        if ($step === 'lock') {
            $notes[] = 'Locking records this run\'s loan and hire purchase installments as deducted and locks the pay period. It cannot be undone.';
        }

        return ['blocking' => $block, 'notes' => $notes];
    }

    /**
     * Things that changed after the run was calculated and could change its results. @return string[] short names
     *
     * @param  int[]  $ids  employee ids of the run
     */
    public function staleReasons(PayRun $run, PayPeriod $period, array $ids): array
    {
        $since = $run->calculated_at;
        if (! $since || ! $ids) {
            return [];
        }
        $end = $period->period_end->toDateString();
        $out = [];

        if (EmployeeSalaryVersion::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('created_at', '>', $since)->whereDate('effective_from', '<=', $end)->exists()) {
            $out[] = 'salary';
        }
        if (PayInputHistory::withoutGlobalScopes()->where('pay_period_id', $period->id)->whereIn('employee_id', $ids)->where('created_at', '>', $since)->exists()
            || PayInputAddition::withoutGlobalScopes()->where('pay_period_id', $period->id)->whereIn('employee_id', $ids)->where('created_at', '>', $since)->exists()) {
            $out[] = 'pay inputs';
        }
        if (EmployeeCostCenter::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('created_at', '>', $since)->whereDate('effective_from', '<=', $end)->exists()) {
            $out[] = 'cost centers';
        }
        if (EmployeeContributionRate::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('created_at', '>', $since)->whereDate('effective_from', '<=', $end)->exists()
            || StatutoryRateVersion::where('created_at', '>', $since)->whereDate('effective_from', '<=', $end)->exists()
            || TaxTableVersion::where('created_at', '>', $since)->whereDate('effective_from', '<=', $end)->exists()) {
            $out[] = 'statutory rates or tax tables';
        }
        if (PayComponentVersion::where('created_at', '>', $since)->whereDate('effective_from', '<=', $end)->exists()) {
            $out[] = 'pay components';
        }
        if (Employee::withoutGlobalScopes()->whereIn('id', $ids)->where('updated_at', '>', $since)->exists()) {
            $out[] = 'employee details';
        }

        return $out;
    }

    /** Is any pay run (not cancelled) made for this month? The manual "Record as deducted" screens refuse then: the run records installments itself. */
    public function monthHasRuns(Carbon $month): bool
    {
        return PayRun::withoutGlobalScopes()->where('status', '!=', 'cancelled')
            ->whereHas('period', fn ($q) => $q->withoutGlobalScopes()->where('year', $month->year)->where('month', $month->month))->exists();
    }

    /** Has a LOCKED run used the salary of these employees from $from on? Used to refuse a salary adjustment rollback. */
    public function salaryUsedByLockedRun(array $employeeIds, Carbon $from): bool
    {
        return PayRunEmployee::withoutGlobalScopes()->whereIn('employee_id', $employeeIds)
            ->whereHas('run', fn ($q) => $q->withoutGlobalScopes()->where('status', 'locked')
                ->whereHas('period', fn ($p) => $p->withoutGlobalScopes()->whereDate('period_end', '>=', $from->toDateString())))->exists();
    }

    /* ------------------------------ steps ------------------------------ */

    public function review(PayRun $run, User $by): void
    {
        DB::transaction(function () use ($run, $by) {
            $run = $this->begin($run, 'review', $by);
            $run->forceFill(['status' => 'reviewed', 'reviewed_at' => now(), 'reviewed_by' => $by->id, 'reviewed_by_name' => $by->name])->save();
            Audit::log('pay_run.reviewed', $run, "{$run->label()} reviewed", context: ['scheme_id' => $run->scheme_id]);
        });
    }

    public function approve(PayRun $run, User $by): void
    {
        DB::transaction(function () use ($run, $by) {
            $run = $this->begin($run, 'approve', $by);
            // approval engine hooks in here later (a second approver for sensitive items)
            $run->forceFill(['status' => 'approved', 'approved_at' => now(), 'approved_by' => $by->id, 'approved_by_name' => $by->name])->save();
            Audit::log('pay_run.approved', $run, "{$run->label()} approved", context: ['scheme_id' => $run->scheme_id, 'reviewed_by' => $run->reviewed_by_name]);
        });
    }

    /** @return array{loans: int, hire_purchases: int} installments recorded as deducted */
    public function lock(PayRun $run, User $by): array
    {
        return DB::transaction(function () use ($run, $by) {
            $run = $this->begin($run, 'lock', $by);
            $period = PayPeriod::withoutGlobalScopes()->whereKey($run->pay_period_id)->lockForUpdate()->firstOrFail();
            $on = $period->period_end->copy();
            $loans = $hp = 0;

            $rows = PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->orderBy('id')->get();
            foreach ($rows as $row) {
                $taken = $row->results['installments'] ?? [];
                foreach ($taken['loans'] ?? [] as $id) {
                    $i = LoanInstallment::withoutGlobalScopes()->find($id)
                        ?? throw ValidationException::withMessages(['run' => 'A loan installment of this run no longer exists. Recalculate the run.']);
                    $this->loans->recordDeduction($i, $on, $by); // refuses an installment that is no longer pending: the whole lock is undone
                    $loans++;
                }
                foreach ($taken['hire_purchases'] ?? [] as $id) {
                    $i = HirePurchaseInstallment::withoutGlobalScopes()->find($id)
                        ?? throw ValidationException::withMessages(['run' => 'A hire purchase installment of this run no longer exists. Recalculate the run.']);
                    $this->hirePurchases->recordDeduction($i, $on, $by);
                    $hp++;
                }
            }

            if ($period->status === 'closed') {
                $this->periods->lock($period, $by);
            }

            $account = $run->company_bank_account_id ? CompanyBankAccount::with(['bank', 'branch'])->find($run->company_bank_account_id) : null;
            $run->forceFill([
                'status' => 'locked', 'locked_at' => now(), 'locked_by_name' => $by->name,
                'recorded_loan_installments' => $loans, 'recorded_hp_installments' => $hp,
                'account_snapshot' => $account ? [
                    'account_id' => $account->id, 'name' => $account->name, 'bank' => $account->bank->name, 'bank_code' => $account->bank->code,
                    'branch' => $account->branch->name, 'branch_code' => $account->branch->code, 'last4' => $account->account_last4, 'holder' => $account->account_holder_name,
                ] : null,
            ])->save();

            Audit::log('pay_run.locked', $run, "{$run->label()} locked", context: ['scheme_id' => $run->scheme_id, 'loan_installments' => $loans, 'hire_purchase_installments' => $hp, 'pay_period_id' => $period->id]);

            return ['loans' => $loans, 'hire_purchases' => $hp];
        });
    }

    /* ------------------------------ internals ------------------------------ */

    private function begin(PayRun $run, string $step, User $by): PayRun
    {
        $run = PayRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();
        $c = $this->checks($run, $step, $by);
        if ($c['blocking']) {
            throw ValidationException::withMessages(['run' => implode(' ', $c['blocking'])]);
        }

        return $run;
    }
}
