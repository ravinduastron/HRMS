<?php

namespace App\Services;

use App\Models\CompanyBankAccount;
use App\Models\Employee;
use App\Models\EmployeeSalaryLine;
use App\Models\EmployeeSalaryVersion;
use App\Models\PayComponent;
use App\Models\PayPeriod;
use App\Models\PayRun;
use App\Models\PayRunEmployee;
use App\Models\PayRunHold;
use App\Models\PayRunManualLine;
use App\Models\PayRunManualVar;
use App\Models\User;
use App\Payroll\Decimal;
use App\Payroll\PayInputSheet;
use App\Payroll\PayRunDays;
use App\Payroll\PayRunInput;
use App\Payroll\PayRunStatus;
use App\Support\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pay run set-up: choosing employees, manual days / hours / variables / lines (no attendance or leave is read), payment holds, cancelling.
 * The calculation, approval and lock come in later packages. Every change checks the run's status under a lock; a change to a calculated or
 * reviewed run sends it back to draft. No amounts are written to the audit log.
 */
class PayRunService
{
    /** Variables a user may type in. PAID_DAYS and PAID_HOURS are the "days / hours to pay" boxes; PERIOD_DAYS, DAYS_IN_MONTH and MAX_HOURS come from the calendar and the salary. */
    public const MANUAL_VARIABLES = ['WORKING_DAYS', 'PRESENT_DAYS', 'ABSENT_DAYS', 'LWP_DAYS', 'LATE_HOURS', 'OT_HOURS', 'OT_DOUBLE_HOURS', 'OT_TRIPLE_HOURS', 'WORKED_HOURS'];

    /* ------------------------------ choosing employees ------------------------------ */

    /**
     * Who can be put in a run for this period: payroll-active employees of the scheme (that the user may see), employed in the period,
     * and not already in another live run of it.
     *
     * @return array{available: Collection, taken: array<int, int>, outside: int} taken = run id => number of employees already in it
     */
    public function pickable(PayPeriod $period): array
    {
        $employees = Employee::query()->payrollEligible()->where('scheme_id', $period->scheme_id)->orderBy('employee_no')->get();
        $live = PayRunEmployee::withoutGlobalScopes()->where('pay_period_id', $period->id)->where('is_live', true)->pluck('pay_run_id', 'employee_id');
        $from = $period->period_start->toDateString();
        $to = $period->period_end->toDateString();

        $available = collect();
        $taken = [];
        $outside = 0;
        foreach ($employees as $e) {
            if ($live->has($e->id)) {
                $taken[$live[$e->id]] = ($taken[$live[$e->id]] ?? 0) + 1;
                continue;
            }
            if (PayRunDays::employed($from, $to, $e->date_joined?->toDateString(), $e->last_working_date?->toDateString()) === 0) {
                $outside++;
                continue;
            }
            $available->push($e);
        }

        return ['available' => $available, 'taken' => $taken, 'outside' => $outside];
    }

    public function create(PayPeriod $period, string $scope, array $employeeIds, ?int $accountId, ?string $note, User $by): PayRun
    {
        if (! in_array($scope, ['all', 'selected'], true)) {
            throw ValidationException::withMessages(['scope' => 'Choose all employees or a selection.']);
        }
        $account = $this->account($accountId);

        try {
            return DB::transaction(function () use ($period, $scope, $employeeIds, $account, $note, $by) {
                $p = PayPeriod::withoutGlobalScopes()->whereKey($period->id)->lockForUpdate()->firstOrFail(); // one run being made per period at a time
                if ($p->status === 'locked') {
                    throw ValidationException::withMessages(['period' => 'This pay period is locked by an earlier pay run.']);
                }
                if ($p->status === 'pending') {
                    throw ValidationException::withMessages(['period' => 'This pay period is pending. Open it first (Pay periods).']);
                }
                $ids = $this->idsToAdd($p, $scope === 'all' ? null : $employeeIds);

                $run = new PayRun;
                $run->forceFill([
                    'scheme_id' => $p->scheme_id, 'pay_period_id' => $p->id, 'company_bank_account_id' => $account?->id, 'scope' => $scope, 'status' => 'draft',
                    'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null, 'created_by' => $by->id, 'created_by_name' => $by->name,
                ])->save();
                $this->insertEmployees($run, $ids);

                Audit::log('pay_run.employees_set', $run, "{$run->label()} created for {$p->label()} with ".count($ids).' employee(s)',
                    context: ['scope' => $scope, 'count' => count($ids), 'scheme_id' => $p->scheme_id, 'pay_period_id' => $p->id]);

                return $run;
            });
        } catch (QueryException $e) {
            throw $this->conflict($e);
        }
    }

    public function addEmployees(PayRun $run, array $employeeIds, User $by): int
    {
        try {
            return DB::transaction(function () use ($run, $employeeIds, $by) {
                $run = $this->lock($run);
                $this->assertEditable($run);
                $p = PayPeriod::withoutGlobalScopes()->findOrFail($run->pay_period_id);
                $ids = $this->idsToAdd($p, $employeeIds);
                $this->insertEmployees($run, $ids);
                $this->touch($run);

                Audit::log('pay_run.employees_added', $run, count($ids)." employee(s) added to {$run->label()}", context: ['count' => count($ids), 'employee_ids' => array_slice($ids, 0, 200)]);

                return count($ids);
            });
        } catch (QueryException $e) {
            throw $this->conflict($e);
        }
    }

    public function removeEmployee(PayRun $run, PayRunEmployee $row, User $by): void
    {
        DB::transaction(function () use ($run, $row, $by) {
            $run = $this->lock($run);
            $this->assertEditable($run);
            $row = $this->member($run, $row->id, true);
            if (PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->count() <= 1) {
                throw ValidationException::withMessages(['run' => 'A pay run needs at least one employee. Cancel the run instead.']);
            }
            PayRunManualVar::withoutGlobalScopes()->where('pay_run_employee_id', $row->id)->delete();
            PayRunManualLine::withoutGlobalScopes()->where('pay_run_employee_id', $row->id)->delete();
            $row->delete();
            $this->touch($run);

            Audit::log('pay_run.employee_removed', $run, "Employee removed from {$run->label()}", context: ['employee_id' => $row->employee_id]);
        });
    }

    /* ------------------------------ manual entries ------------------------------ */

    /**
     * Days and hours to pay. $entries: pay_run_employees.id => ['days' => raw, 'hours' => raw]; a key that is present is set (empty = back to default), an absent key is untouched.
     *
     * @return int how many employees changed
     */
    public function setBasis(PayRun $run, array $entries, User $by): int
    {
        return DB::transaction(function () use ($run, $entries, $by) {
            $run = $this->lock($run);
            $this->assertEditable($run);
            $period = PayPeriod::withoutGlobalScopes()->findOrFail($run->pay_period_id);
            $maxDays = PayRunDays::periodDays($period->period_start->toDateString(), $period->period_end->toDateString());

            $rows = PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->whereIn('id', array_keys($entries))->get()->keyBy('id');
            $numbers = Employee::withoutGlobalScopes()->whereIn('id', $rows->pluck('employee_id'))->pluck('employee_no', 'id');
            $changed = [];

            foreach ($entries as $id => $e) {
                $row = $rows->get((int) $id);
                if (! $row) {
                    throw ValidationException::withMessages(['run' => 'An employee in the list is not part of this run.']);
                }
                $no = $numbers[$row->employee_id] ?? '?';
                $new = [];
                if (array_key_exists('days', $e)) {
                    $v = PayRunInput::days((string) ($e['days'] ?? ''), $maxDays);
                    if ($v === false) {
                        throw ValidationException::withMessages(['run' => "Days to pay for {$no} must be a number from 0 to {$maxDays} with up to 2 decimals."]);
                    }
                    $new['days_to_pay'] = $v;
                }
                if (array_key_exists('hours', $e)) {
                    $v = PayRunInput::hours((string) ($e['hours'] ?? ''));
                    if ($v === false) {
                        throw ValidationException::withMessages(['run' => "Hours to pay for {$no} must be a number from 0 to 744 with up to 2 decimals."]);
                    }
                    $new['hours_to_pay'] = $v;
                }
                $diff = array_filter($new, fn ($v, $k) => ($row->{$k} === null ? null : (string) $row->{$k}) !== $v, ARRAY_FILTER_USE_BOTH);
                if ($diff) {
                    $row->forceFill($diff)->save();
                    $changed[] = $row->employee_id;
                }
            }

            if ($changed) {
                $this->touch($run);
                Audit::log('pay_run.basis_changed', $run, count($changed)." employee(s): days or hours to pay changed in {$run->label()}", context: ['count' => count($changed), 'employee_ids' => array_slice($changed, 0, 200)]);
            }

            return count($changed);
        });
    }

    /** Manual variables of one employee. $vars: name => raw value; an empty value removes it. @return int how many changed */
    public function setVariables(PayRun $run, PayRunEmployee $row, array $vars, User $by): int
    {
        return DB::transaction(function () use ($run, $row, $vars, $by) {
            $run = $this->lock($run);
            $this->assertEditable($run);
            $row = $this->member($run, $row->id);

            $new = [];
            foreach ($vars as $name => $raw) {
                if (! in_array($name, self::MANUAL_VARIABLES, true)) {
                    throw ValidationException::withMessages(['run' => "{$name} cannot be entered by hand."]);
                }
                $v = PayRunInput::variable((string) $raw);
                if ($v === false) {
                    throw ValidationException::withMessages(['run' => "{$name} must be a number, zero or more, with up to 4 decimals."]);
                }
                $new[$name] = $v;
            }

            $existing = PayRunManualVar::withoutGlobalScopes()->where('pay_run_employee_id', $row->id)->get()->keyBy('name');
            $changed = [];
            foreach ($new as $name => $v) {
                $ex = $existing->get($name);
                if ($v === null) {
                    if ($ex) {
                        $ex->delete();
                        $changed[] = $name;
                    }
                } elseif (! $ex) {
                    (new PayRunManualVar)->forceFill(['pay_run_id' => $run->id, 'pay_run_employee_id' => $row->id, 'name' => $name, 'value' => $v])->save();
                    $changed[] = $name;
                } elseif (Decimal::cmp((string) $ex->value, $v) !== 0) {
                    $ex->forceFill(['value' => $v])->save();
                    $changed[] = $name;
                }
            }

            if ($changed) {
                $this->touch($run);
                Audit::log('pay_run.variables_changed', $run, 'Manual variables changed in '.$run->label(), context: ['employee_id' => $row->employee_id, 'variables' => $changed]);
            }

            return count($changed);
        });
    }

    public function addLine(PayRun $run, PayRunEmployee $row, PayComponent $component, string $amountRaw, string $reason, User $by, ?string $taxableRaw = null): PayRunManualLine
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the manual line.']);
        }
        $amount = PayInputSheet::amount($amountRaw);
        if ($amount === null || Decimal::cmp($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than 0, with up to 2 decimals. The component decides whether it is added or deducted.']);
        }

        $taxable = null;
        if ($taxableRaw !== null && trim($taxableRaw) !== '') {
            $taxable = PayInputSheet::amount($taxableRaw);
            if ($taxable === null) {
                throw ValidationException::withMessages(['taxable_amount' => 'The taxable amount must be a number with up to 2 decimals (zero or more).']);
            }
        }

        return DB::transaction(function () use ($run, $row, $component, $amount, $taxable, $reason, $by) {
            $run = $this->lock($run);
            $this->assertEditable($run);
            $row = $this->member($run, $row->id);
            $period = PayPeriod::withoutGlobalScopes()->findOrFail($run->pay_period_id);
            if ($problem = $this->lineProblem($component, $period)) {
                throw ValidationException::withMessages(['pay_component_id' => $problem]);
            }
            if ($taxable !== null && ! $component->allowsTaxableAmount($period->period_end)) {
                throw ValidationException::withMessages(['taxable_amount' => "{$component->code} does not take a fixed taxable amount (it must be taxable and not calculated)."]);
            }

            $line = new PayRunManualLine;
            $line->forceFill([
                'pay_run_id' => $run->id, 'pay_run_employee_id' => $row->id, 'pay_component_id' => $component->id, 'amount' => $amount, 'taxable_amount' => $taxable,
                'reason' => mb_substr($reason, 0, 255), 'created_by' => $by->id, 'created_by_name' => $by->name,
            ])->save();
            $this->touch($run);

            Audit::log('pay_run.line_added', $run, "Manual line {$component->code} added in {$run->label()}", context: ['employee_id' => $row->employee_id, 'component' => $component->code, 'reason' => $reason]);

            return $line;
        });
    }

    public function removeLine(PayRun $run, PayRunManualLine $line, User $by): void
    {
        DB::transaction(function () use ($run, $line, $by) {
            $run = $this->lock($run);
            $this->assertEditable($run);
            $line = PayRunManualLine::withoutGlobalScopes()->where('pay_run_id', $run->id)->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $code = PayComponent::whereKey($line->pay_component_id)->value('code');
            $employeeId = PayRunEmployee::withoutGlobalScopes()->whereKey($line->pay_run_employee_id)->value('employee_id');
            $line->delete();
            $this->touch($run);

            Audit::log('pay_run.line_removed', $run, "Manual line {$code} removed from {$run->label()}", context: ['employee_id' => $employeeId, 'component' => $code]);
        });
    }

    /** Components a manual line may use: active earnings and deductions in force at the period end, not expense claims, not lump sums (bonus is paid outside the run). */
    public function lineComponents(PayPeriod $period): Collection
    {
        return PayComponent::with('versions')->where('is_active', true)->whereIn('type', PayComponent::PAY_TYPES)->orderBy('code')->get()
            ->filter(fn ($c) => $this->lineProblem($c, $period) === null)->values();
    }

    private function lineProblem(PayComponent $component, PayPeriod $period): ?string
    {
        $component->loadMissing('versions');
        $v = $component->current($period->period_end);
        if (! $component->is_active || ! in_array($component->type, PayComponent::PAY_TYPES, true) || ! $v) {
            return "{$component->code} is not an active earning, non cash item or deduction with a calculation in force for this period.";
        }
        if ($v->payment_timing === 'expense_claim') {
            return "{$component->code} is paid as an expense claim, not in the pay run.";
        }
        if ($v->tax_treatment === 'lump_sum') {
            return "{$component->code} is a lump-sum item (bonus). Bonuses are paid outside the pay run.";
        }

        return null;
    }

    /* ------------------------------ account, hold, cancel ------------------------------ */

    public function changeAccount(PayRun $run, ?int $accountId, User $by): void
    {
        $account = $this->account($accountId);
        DB::transaction(function () use ($run, $account) {
            $run = $this->lock($run);
            if (! PayRunStatus::canChangeAccount($run->status)) {
                throw ValidationException::withMessages(['run' => 'The paying account can no longer be changed ('.strtolower(PayRunStatus::ALL[$run->status] ?? $run->status).').']);
            }
            $run->forceFill(['company_bank_account_id' => $account?->id])->save(); // Auditable records old and new
        });
    }

    /** Holds or releases one employee's PAYMENT. The employee is still calculated. Possible at any time except on a cancelled run. */
    public function setHold(PayRun $run, PayRunEmployee $row, bool $hold, string $reason, User $by): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason.']);
        }
        DB::transaction(function () use ($run, $row, $hold, $reason, $by) {
            $run = $this->lock($run);
            if (! PayRunStatus::canHold($run->status)) {
                throw ValidationException::withMessages(['run' => 'This pay run is cancelled.']);
            }
            $row = $this->member($run, $row->id, true);
            if ((bool) $row->on_hold === $hold) {
                throw ValidationException::withMessages(['run' => $hold ? 'This employee is already on hold.' : 'This employee is not on hold.']);
            }
            $row->forceFill(['on_hold' => $hold])->save();
            (new PayRunHold)->forceFill([
                'pay_run_id' => $run->id, 'employee_id' => $row->employee_id, 'action' => $hold ? 'hold' : 'release',
                'reason' => mb_substr($reason, 0, 500), 'created_by' => $by->id, 'created_by_name' => $by->name,
            ])->save();

            Audit::log($hold ? 'pay_run.payment_held' : 'pay_run.payment_released', $run, ($hold ? 'Payment held' : 'Payment released')." in {$run->label()}",
                context: ['employee_id' => $row->employee_id, 'reason' => $reason, 'run_status' => $run->status]);
        });
    }

    public function cancel(PayRun $run, string $reason, User $by): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for cancelling the pay run.']);
        }
        DB::transaction(function () use ($run, $reason, $by) {
            $run = $this->lock($run);
            if (! PayRunStatus::canCancel($run->status)) {
                throw ValidationException::withMessages(['run' => 'Only a pay run that is not approved yet can be cancelled.']);
            }
            // The employees are freed: a new run can take them
            PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->toBase()->update(['is_live' => false, 'updated_at' => now()]);
            $run->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by_name' => $by->name, 'cancelled_reason' => mb_substr($reason, 0, 500)])->save();

            Audit::log('pay_run.cancelled', $run, "{$run->label()} cancelled", context: ['reason' => $reason]);
        });
    }

    /* ------------------------------ for the screens ------------------------------ */

    /**
     * What each employee's salary at the period end looks like, so the screens can say who needs days or hours.
     *
     * @return array<int, array{salary: bool, daily: bool, hourly: bool}> employee id => flags
     */
    public function basisFlags(PayPeriod $period, array $employeeIds): array
    {
        $out = [];
        foreach ($employeeIds as $id) {
            $out[$id] = ['salary' => false, 'daily' => false, 'hourly' => false];
        }
        foreach (array_chunk(array_values(array_unique($employeeIds)), 1000) as $ids) {
            $versions = EmployeeSalaryVersion::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('approval_status', 'approved')
                ->whereDate('effective_from', '<=', $period->period_end->toDateString())->orderByDesc('effective_from')->orderByDesc('id')
                ->get(['id', 'employee_id'])->unique('employee_id');
            $owner = $versions->pluck('employee_id', 'id');
            foreach ($owner->keys()->chunk(500) as $chunk) {
                EmployeeSalaryLine::whereIn('employee_salary_version_id', $chunk->all())->get(['employee_salary_version_id', 'rate_basis'])
                    ->each(function ($l) use ($owner, &$out) {
                        $e = $owner[$l->employee_salary_version_id];
                        $out[$e]['salary'] = true;
                        $out[$e]['daily'] = $out[$e]['daily'] || $l->rate_basis === 'daily';
                        $out[$e]['hourly'] = $out[$e]['hourly'] || $l->rate_basis === 'hourly';
                    });
            }
        }

        return $out;
    }

    /* ------------------------------ internals ------------------------------ */

    private function lock(PayRun $run): PayRun
    {
        return PayRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();
    }

    private function assertEditable(PayRun $run): void
    {
        if (! PayRunStatus::canEdit($run->status)) {
            throw ValidationException::withMessages(['run' => 'This pay run is '.strtolower(PayRunStatus::ALL[$run->status] ?? $run->status).', so it can no longer be changed.']);
        }
    }

    /** A change to a calculated or reviewed run makes the calculation out of date. */
    private function touch(PayRun $run): void
    {
        $next = PayRunStatus::afterEdit($run->status);
        if ($next !== $run->status) {
            $run->forceFill(['status' => $next])->save();
        }
    }

    /** A row of this run (a row of another run is "not found"). */
    private function member(PayRun $run, int $rowId, bool $forUpdate = false): PayRunEmployee
    {
        $q = PayRunEmployee::withoutGlobalScopes()->where('pay_run_id', $run->id)->whereKey($rowId);

        return ($forUpdate ? $q->lockForUpdate() : $q)->firstOrFail();
    }

    private function account(?int $id): ?CompanyBankAccount
    {
        if (! $id) {
            return null;
        }

        return CompanyBankAccount::where('is_active', true)->find($id)
            ?? throw ValidationException::withMessages(['company_bank_account_id' => 'Choose an active paying account.']);
    }

    /** $chosen null = everyone available. @return int[] */
    private function idsToAdd(PayPeriod $period, ?array $chosen): array
    {
        $pick = $this->pickable($period);
        $available = $pick['available']->pluck('id')->map(fn ($i) => (int) $i)->all();

        if ($chosen === null) {
            $ids = $available;
        } else {
            $ids = array_values(array_unique(array_map('intval', $chosen)));
            if ($bad = array_diff($ids, $available)) {
                $nos = Employee::withoutGlobalScopes()->whereIn('id', array_slice($bad, 0, 10))->pluck('employee_no')->implode(', ');
                throw ValidationException::withMessages(['employee_ids' => "These employees cannot be added (not in the scheme, not in payroll, not employed in this period, or already in another run of it): {$nos}."]);
            }
        }
        if (! $ids) {
            throw ValidationException::withMessages(['employee_ids' => 'There are no employees to add. Everyone available is already in a run of this period, or none was chosen.']);
        }

        return $ids;
    }

    private function insertEmployees(PayRun $run, array $ids): void
    {
        $now = now();
        foreach (array_chunk($ids, 500) as $chunk) {
            PayRunEmployee::insert(array_map(fn ($id) => [
                'pay_run_id' => $run->id, 'pay_period_id' => $run->pay_period_id, 'employee_id' => $id,
                'is_live' => true, 'on_hold' => false, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
    }

    /** The database refused a second live run for the same employee and period (two people at once). */
    private function conflict(QueryException $e): \Throwable
    {
        return str_contains($e->getMessage(), 'pay_run_emp_live_unique')
            ? ValidationException::withMessages(['employee_ids' => 'Some of these employees were just added to another run of this period. Reload the page and choose again.'])
            : $e;
    }
}
