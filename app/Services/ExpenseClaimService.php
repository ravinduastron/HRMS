<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeSalaryLine;
use App\Models\EmployeeSalaryVersion;
use App\Models\ExpenseClaimPayment;
use App\Models\PayComponent;
use App\Models\PayPeriod;
use App\Models\User;
use App\Payroll\Decimal;
use App\Payroll\ExpenseClaim;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Expense claims: pay components whose "Paid" setting is "As expense claim". They are NOT part of the pay run. For a pay period this lists
 * each employee's expense-claim items with a total, and lets a user mark employees as paid on a date. The amounts are snapshotted when marked.
 * Amount of an item = the pay input of the period if there is one, otherwise the amount on the salary at the end of the period
 * (prorated by calendar days when the component says so). No amounts are written to the audit log.
 */
class ExpenseClaimService
{
    public function __construct(private PayInputService $inputs) {}

    /**
     * Expense-claim components in force on the period end that apply in this cycle. Only fixed, variable and entered-each-period items can be listed:
     * calculated ones (formula, percentage, system) need the pay run.
     *
     * @return array{items: array<int, array{component: PayComponent, version: \App\Models\PayComponentVersion}>, unsupported: string[]}
     */
    public function items(PayPeriod $period): array
    {
        $cycles = (int) PayPeriod::withoutGlobalScopes()->where('scheme_id', $period->scheme_id)->where('year', $period->year)->where('month', $period->month)->max('cycle_no');
        $items = [];
        $unsupported = [];

        foreach (PayComponent::with('versions')->where('is_active', true)->orderBy('payslip_order')->orderBy('code')->get() as $c) {
            $v = $c->current($period->period_end);
            if (! $v || $v->payment_timing !== 'expense_claim') {
                continue;
            }
            $applies = match ($v->pay_cycle_rule) {
                'first_period' => (int) $period->cycle_no === 1,
                'last_period' => (int) $period->cycle_no === $cycles,
                default => true,
            };
            if (! $applies) {
                continue;
            }
            if (in_array($v->calc_method, ['fixed', 'variable', 'input'], true)) {
                $items[$c->id] = ['component' => $c, 'version' => $v];
            } else {
                $unsupported[] = $c->code;
            }
        }

        return ['items' => $items, 'unsupported' => $unsupported];
    }

    /**
     * The screen data. $onlyIds limits it to some employees (used when marking as paid).
     *
     * @return array{columns: array<int, array{code: string, name: string}>, rows: array, colTotals: array, unpaidTotal: string, paidTotal: string, noAmount: int, unsupported: string[]}
     */
    public function sheet(PayPeriod $period, ?array $onlyIds = null): array
    {
        ['items' => $items, 'unsupported' => $unsupported] = $this->items($period);

        $paid = ExpenseClaimPayment::where('pay_period_id', $period->id)->when($onlyIds !== null, fn ($q) => $q->whereIn('employee_id', $onlyIds))->get()->keyBy('employee_id');
        $eligible = Employee::query()->payrollEligible()->where('scheme_id', $period->scheme_id)->when($onlyIds !== null, fn ($q) => $q->whereIn('id', $onlyIds))->get();
        $paidEmployees = $paid->isEmpty() ? collect() : Employee::query()->whereIn('id', $paid->keys())->get();
        $employees = $eligible->concat($paidEmployees)->unique('id')->sortBy('employee_no')->values();

        $ids = $employees->pluck('id')->all();
        $member = $items && $ids ? $this->inputs->salaryMap($period, $ids) : [];
        $inputs = $items && $ids ? $this->inputs->amountsForRun($period, $ids) : [];
        $lines = $items && $ids ? $this->salaryLines($period, $ids, array_keys($items)) : [];

        $columns = [];
        $rows = [];
        $noAmount = 0;
        foreach ($employees as $e) {
            if ($p = $paid->get($e->id)) { // paid: show what was paid, not a recalculation
                $amounts = [];
                foreach ($p->lines as $l) {
                    $amounts[$l['id']] = (string) $l['amount'];
                    $columns[$l['id']] ??= ['code' => $l['code'], 'name' => $l['name']];
                }
                $rows[] = ['employee' => $e, 'amounts' => $amounts, 'notes' => [], 'total' => Decimal::round((string) $p->total, 2), 'paid' => ['on' => $p->paid_on, 'by' => $p->paid_by_name]];
                continue;
            }

            $amounts = [];
            $notes = [];
            $sum = '0';
            $hasItem = false;
            foreach ($items as $cid => $it) {
                if (! isset($member[$e->id][$cid])) {
                    continue;
                }
                $hasItem = true;
                [$amount, $note] = $this->amountFor($e, $it, $period, $inputs, $lines);
                if ($note) {
                    $notes[] = $it['component']->code.': '.$note;
                }
                if ($amount !== null && Decimal::cmp($amount, '0') > 0) {
                    $amounts[$cid] = $amount;
                    $sum = Decimal::add($sum, $amount);
                    $columns[$cid] ??= ['code' => $it['component']->code, 'name' => $it['component']->name];
                }
            }
            if ($amounts) {
                $rows[] = ['employee' => $e, 'amounts' => $amounts, 'notes' => $notes, 'total' => Decimal::round($sum, 2), 'paid' => null];
            } elseif ($hasItem) {
                $noAmount++;
            }
        }
        uasort($columns, fn ($a, $b) => strcmp($a['code'], $b['code']));

        $colTotals = [];
        $unpaid = $paidSum = '0';
        foreach ($rows as $r) {
            foreach ($r['amounts'] as $cid => $a) {
                $colTotals[$cid] = Decimal::add($colTotals[$cid] ?? '0', $a);
            }
            if ($r['paid']) {
                $paidSum = Decimal::add($paidSum, $r['total']);
            } else {
                $unpaid = Decimal::add($unpaid, $r['total']);
            }
        }

        return [
            'columns' => $columns, 'rows' => $rows, 'colTotals' => array_map(fn ($v) => Decimal::round($v, 2), $colTotals),
            'unpaidTotal' => Decimal::round($unpaid, 2), 'paidTotal' => Decimal::round($paidSum, 2), 'noAmount' => $noAmount, 'unsupported' => $unsupported,
        ];
    }

    /** @return array{0: ?string, 1: ?string} amount and a note for the screen */
    private function amountFor(Employee $e, array $it, PayPeriod $period, array $inputs, array $lines): array
    {
        $cid = $it['component']->id;
        $v = $it['version'];

        if (($in = $inputs[$e->id][$cid] ?? null) !== null) {
            return [$in, null]; // entered for this period: used as entered
        }
        $line = $lines[$e->id][$cid] ?? null;
        if (! $line || $line['amount'] === null) {
            return [null, null];
        }
        if ($line['basis'] !== 'monthly') {
            return [null, 'daily or hourly rate: enter the amount as a pay input'];
        }

        $amount = (string) $line['amount'];
        $note = null;
        if ($v->proration === 'calendar_days') {
            $r = ExpenseClaim::prorate($amount, $period->period_start->toDateString(), $period->period_end->toDateString(),
                $e->date_joined?->toDateString(), $e->last_working_date?->toDateString(), (int) $v->rounding_dp, $v->rounding_mode);
            $amount = $r['amount'];
            if ($r['days'] < $r['period_days']) {
                $note = "prorated {$r['days']}/{$r['period_days']} days";
            }
        } else {
            $amount = Decimal::round(Decimal::make($amount), (int) $v->rounding_dp, $v->rounding_mode);
            if ($v->proration === 'working_days') {
                $note = 'working-day proration is not applied yet (full amount shown)';
            }
        }

        return [$amount, $note];
    }

    /** @return array<int, array<int, array{amount: ?string, basis: string}>> employee id => [component id => line] on the salary at the period end */
    private function salaryLines(PayPeriod $period, array $ids, array $componentIds): array
    {
        $out = [];
        $versions = EmployeeSalaryVersion::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('approval_status', 'approved')
            ->whereDate('effective_from', '<=', $period->period_end->toDateString())->orderByDesc('effective_from')->orderByDesc('id')
            ->get(['id', 'employee_id'])->unique('employee_id');
        $owner = $versions->pluck('employee_id', 'id');
        foreach ($owner->keys()->chunk(500) as $chunk) {
            EmployeeSalaryLine::whereIn('employee_salary_version_id', $chunk->all())->whereIn('pay_component_id', $componentIds)->get()
                ->each(function ($l) use ($owner, &$out) {
                    $out[$owner[$l->employee_salary_version_id]][$l->pay_component_id] = ['amount' => $l->amount, 'basis' => $l->rate_basis ?: 'monthly'];
                });
        }

        return $out;
    }

    /**
     * Marks employees as paid on a date. All or nothing. The amounts are recalculated here (never taken from the browser) and saved as a snapshot.
     *
     * @return int how many employees
     */
    public function markPaid(PayPeriod $period, array $employeeIds, Carbon $paidOn, User $by): int
    {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        if (! $ids) {
            throw ValidationException::withMessages(['employee_ids' => 'Choose at least one employee.']);
        }
        if ($paidOn->copy()->startOfDay()->gt(today())) {
            throw ValidationException::withMessages(['paid_on' => 'The paid date cannot be in the future.']);
        }

        return DB::transaction(function () use ($period, $ids, $paidOn, $by) {
            PayPeriod::withoutGlobalScopes()->whereKey($period->id)->lockForUpdate()->firstOrFail(); // one marking at a time per period
            Employee::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');

            $employees = Employee::query()->whereIn('id', $ids)->get()->keyBy('id'); // the scheme scope applies
            if ($employees->count() !== count($ids)) {
                throw ValidationException::withMessages(['employee_ids' => 'An employee was not found, or is not in your schemes.']);
            }

            $sheet = $this->sheet($period, $ids);
            $byId = collect($sheet['rows'])->keyBy(fn ($r) => $r['employee']->id);
            $already = $none = [];
            foreach ($ids as $id) {
                $r = $byId->get($id);
                if ($r && $r['paid']) {
                    $already[] = $employees[$id]->employee_no;
                } elseif (! $r) {
                    $none[] = $employees[$id]->employee_no;
                }
            }
            if ($already) {
                throw ValidationException::withMessages(['employee_ids' => 'Already marked as paid for this period: '.implode(', ', array_slice($already, 0, 10)).'.']);
            }
            if ($none) {
                throw ValidationException::withMessages(['employee_ids' => 'No expense claim amount for this period, or not in the scheme of the period: '.implode(', ', array_slice($none, 0, 10)).'.']);
            }

            foreach ($ids as $id) {
                $r = $byId[$id];
                $lines = [];
                foreach ($r['amounts'] as $cid => $amount) {
                    $lines[] = ['id' => $cid, 'code' => $sheet['columns'][$cid]['code'], 'name' => $sheet['columns'][$cid]['name'], 'amount' => $amount];
                }
                (new ExpenseClaimPayment)->forceFill([
                    'pay_period_id' => $period->id, 'employee_id' => $id, 'total' => $r['total'], 'lines' => $lines,
                    'paid_on' => $paidOn->toDateString(), 'paid_by' => $by->id, 'paid_by_name' => $by->name,
                    'approval_status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), // approval engine hooks in here later
                ])->save();
            }

            Audit::log('expense_claim.paid', $period, count($ids)." expense claim(s) marked as paid for {$period->label()} on ".$paidOn->format('d M Y'),
                context: ['count' => count($ids), 'paid_on' => $paidOn->toDateString(), 'scheme_id' => $period->scheme_id, 'employee_ids' => array_slice($ids, 0, 200)]);

            return count($ids);
        });
    }
}
