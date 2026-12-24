<?php

namespace App\Http\Controllers;

use App\Models\CompanyBankAccount;
use App\Models\Employee;
use App\Models\PayComponent;
use App\Models\PayPeriod;
use App\Models\PayRun;
use App\Models\PayRunEmployee;
use App\Models\PayRunHold;
use App\Models\PayRunManualLine;
use App\Models\Scheme;
use App\Payroll\PayRunDays;
use App\Payroll\PayRunStatus;
use App\Services\CompanyBankAccountService;
use App\Services\PayInputService;
use App\Services\PayRunCalculationService;
use App\Services\PayRunRegisterService;
use App\Payroll\PayRunRegister;
use App\Support\Audit;
use App\Support\Csv;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Services\PayRunService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Pay runs of the schemes the user may see (an out-of-scope run is a 404). Package 1: set-up, manual entries and holds. */
class PayRunController extends Controller
{
    public function __construct(private PayRunService $service, private PayInputService $inputs, private PayRunCalculationService $calculation, private PayRunRegisterService $register) {}

    public function index(Request $request): View
    {
        $status = array_key_exists((string) $request->query('status'), PayRunStatus::ALL) ? $request->query('status') : null;

        return view('payroll.runs.index', [
            'runs' => PayRun::with(['scheme', 'period'])
                ->withCount(['employees as employee_count', 'employees as held_count' => fn ($q) => $q->where('on_hold', true)])
                ->when($status, fn ($q, $s) => $q->where('status', $s))
                ->when($request->query('scheme'), fn ($q, $s) => $q->where('scheme_id', $s))
                ->latest('id')->paginate(20)->withQueryString(),
            'status' => $status, 'schemes' => Scheme::visibleTo($request->user())->orderBy('name')->get(),
        ]);
    }

    /* ------------------------------ create ------------------------------ */

    public function create(Request $request): View
    {
        $pick = $this->inputs->picker($request->user(), (int) $request->query('scheme') ?: null, (int) $request->query('period') ?: null);
        $period = $pick['period'];
        $data = ['cfg' => null, 'taken' => collect(), 'outside' => 0, 'accounts' => collect(), 'defaultAccount' => null];

        if ($period && $period->status !== 'locked') {
            $p = $this->service->pickable($period);
            $data = [
                'cfg' => ['mode' => 'all', 'allowAll' => true, 'rows' => $this->pickRows($p['available'], $period)],
                'taken' => PayRun::whereIn('id', array_keys($p['taken']))->get()->map(fn ($r) => ['run' => $r, 'count' => $p['taken'][$r->id]]),
                'outside' => $p['outside'],
                'accounts' => app(CompanyBankAccountService::class)->payable(),
                'defaultAccount' => app(CompanyBankAccountService::class)->default()?->id,
            ];
        }

        return view('payroll.runs.create', $pick + $data);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'period' => ['required', 'integer'], 'scope' => ['required', 'in:all,selected'], 'employee_ids_json' => ['nullable', 'string', 'max:200000'],
            'company_bank_account_id' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $period = PayPeriod::findOrFail($d['period']); // the scheme scope applies
        $back = redirect()->route('pay-runs.create', ['scheme' => $period->scheme_id, 'period' => $period->id]);

        try {
            $ids = $d['scope'] === 'selected' ? $this->ids($d['employee_ids_json'] ?? '[]', 5000) : [];
            $run = $this->service->create($period, $d['scope'], $ids, ($d['company_bank_account_id'] ?? null) ? (int) $d['company_bank_account_id'] : null, $d['note'] ?? null, $request->user());
        } catch (ValidationException $e) {
            return $back->with('error', $this->message($e));
        }

        return redirect()->route('pay-runs.show', $run)->with('status', "Pay run {$run->label()} created. Enter days and hours, then calculate (the calculation comes in the next package).");
    }

    /* ------------------------------ one run ------------------------------ */

    public function show(Request $request, PayRun $run): View
    {
        $run->load(['scheme', 'period', 'account.bank']);
        $q = trim((string) $request->query('q'));
        $held = $request->boolean('held');
        $errorsOnly = $request->boolean('errors');

        $rows = $run->employees()->with('employee')->withCount(['manualVars', 'manualLines'])
            ->when($held, fn ($w) => $w->where('on_hold', true))
            ->when($errorsOnly, fn ($w) => $w->whereNotNull('errors'))
            ->when($q !== '', fn ($w) => $w->whereHas('employee', fn ($e) => $e->where('employee_no', 'like', "%{$q}%")->orWhere('full_name', 'like', "%{$q}%")->orWhere('display_name', 'like', "%{$q}%")))
            ->orderBy(Employee::withoutGlobalScopes()->select('employee_no')->whereColumn('employees.id', 'pay_run_employees.employee_id'))
            ->paginate(50)->withQueryString();

        $pick = $run->status === 'cancelled' ? null : $this->service->pickable($run->period);

        return view('payroll.runs.show', [
            'notInRun' => $pick ? ['count' => $pick['available']->count(), 'sample' => $pick['available']->take(8)->pluck('employee_no')->all()] : null,
            'run' => $run, 'rows' => $rows, 'q' => $q, 'held' => $held, 'errorsOnly' => $errorsOnly,
            'flags' => $this->service->basisFlags($run->period, $rows->pluck('employee_id')->all()),
            'counts' => [
                'employees' => $run->employees()->count(), 'held' => $run->employees()->where('on_hold', true)->count(),
                'lines' => \App\Models\PayRunManualLine::where('pay_run_id', $run->id)->count(),
            ],
            'accounts' => PayRunStatus::canChangeAccount($run->status) ? app(CompanyBankAccountService::class)->payable() : collect(),
        ]);
    }

    /** Calculates (or recalculates) the whole run. Manual entries are kept. */
    public function calculate(Request $request, PayRun $run): RedirectResponse
    {
        @set_time_limit(300);
        try {
            $sum = $this->calculation->calculate($run, $request->user());
        } catch (ValidationException $e) {
            return redirect()->route('pay-runs.show', $run)->with('error', $this->message($e));
        }
        $msg = "{$run->label()} calculated: {$sum['ok']} employee(s) without problems".($sum['with_errors'] ? ", {$sum['with_errors']} with errors to fix before approval" : '').'.';

        return redirect()->route('pay-runs.show', $run)->with($sum['with_errors'] ? 'warning' : 'status', $msg);
    }

    public function cancel(Request $request, PayRun $run): RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->attempt($run, fn () => $this->service->cancel($run, $d['reason'], $request->user()), "Pay run {$run->label()} cancelled. Its employees are free for a new run.");
    }

    public function account(Request $request, PayRun $run): RedirectResponse
    {
        $d = $request->validate(['company_bank_account_id' => ['nullable', 'integer']]);

        return $this->attempt($run, fn () => $this->service->changeAccount($run, ($d['company_bank_account_id'] ?? null) ? (int) $d['company_bank_account_id'] : null, $request->user()), 'Paying account changed.');
    }

    /* ------------------------------ employees of the run ------------------------------ */

    public function add(Request $request, PayRun $run): View|RedirectResponse
    {
        if (! $run->isEditable()) {
            return redirect()->route('pay-runs.show', $run)->with('error', 'This pay run can no longer be changed.');
        }
        $run->load(['scheme', 'period']);
        $p = $this->service->pickable($run->period);

        return view('payroll.runs.add', [
            'run' => $run, 'cfg' => ['mode' => 'selected', 'allowAll' => false, 'rows' => $this->pickRows($p['available'], $run->period)], 'outside' => $p['outside'],
        ]);
    }

    public function addStore(Request $request, PayRun $run): RedirectResponse
    {
        $d = $request->validate(['employee_ids_json' => ['required', 'string', 'max:200000']]);
        $back = redirect()->route('pay-runs.add', $run);

        try {
            $n = $this->service->addEmployees($run, $this->ids($d['employee_ids_json'], 5000), $request->user());
        } catch (ValidationException $e) {
            return $back->with('error', $this->message($e));
        }

        return redirect()->route('pay-runs.show', $run)->with('status', "{$n} employee(s) added.");
    }

    public function destroyEmployee(Request $request, PayRun $run, PayRunEmployee $runEmployee): RedirectResponse
    {
        $this->owned($run, $runEmployee);

        return $this->attempt($run, fn () => $this->service->removeEmployee($run, $runEmployee, $request->user()), 'Employee removed from the pay run.');
    }

    public function employee(Request $request, PayRun $run, PayRunEmployee $runEmployee): View
    {
        $this->owned($run, $runEmployee);
        $run->load(['scheme', 'period']);
        $runEmployee->load(['employee', 'manualVars']);
        $e = $runEmployee->employee;
        $from = $run->period->period_start->toDateString();
        $to = $run->period->period_end->toDateString();

        return view('payroll.runs.employee', [
            'run' => $run, 're' => $runEmployee, 'e' => $e,
            'vars' => $runEmployee->manualVars->keyBy('name'),
            'lines' => $runEmployee->manualLines()->with('component')->get(),
            'holds' => PayRunHold::where('pay_run_id', $run->id)->where('employee_id', $runEmployee->employee_id)->orderByDesc('id')->get(),
            'flags' => $this->service->basisFlags($run->period, [$e->id])[$e->id],
            'defaultDays' => PayRunDays::employed($from, $to, $e->date_joined?->toDateString(), $e->last_working_date?->toDateString()),
            'periodDays' => PayRunDays::periodDays($from, $to),
            'dayNote' => PayRunDays::note($from, $to, $e->date_joined?->toDateString(), $e->last_working_date?->toDateString()),
            'components' => $run->isEditable() ? $this->service->lineComponents($run->period)->map(fn ($c) => ['value' => $c->id, 'label' => $c->code.' · '.$c->name.' ('.(in_array($c->type, PayComponent::EARNING_TYPES, true) ? 'added' : 'deducted').')'])->values() : collect(),
        ]);
    }

    /* ------------------------------ manual entries ------------------------------ */

    public function entry(Request $request, PayRun $run): View|RedirectResponse
    {
        $run->load(['scheme', 'period']);
        $from = $run->period->period_start->toDateString();
        $to = $run->period->period_end->toDateString();
        $rows = $run->employees()->with('employee')->get()->sortBy(fn ($r) => $r->employee->employee_no)->values();
        $flags = $this->service->basisFlags($run->period, $rows->pluck('employee_id')->all());

        $cfg = [
            'periodDays' => PayRunDays::periodDays($from, $to),
            'rows' => $rows->map(fn ($r) => [
                'id' => $r->id, 'no' => $r->employee->employee_no, 'name' => $r->employee->display_name ?? $r->employee->full_name ?? $r->employee->employee_no,
                'dept' => $r->employee->department ?? '', 'hold' => (bool) $r->on_hold,
                'defaultDays' => PayRunDays::employed($from, $to, $r->employee->date_joined?->toDateString(), $r->employee->last_working_date?->toDateString()),
                'daily' => $flags[$r->employee_id]['daily'], 'hourly' => $flags[$r->employee_id]['hourly'], 'noSalary' => ! $flags[$r->employee_id]['salary'],
                'days' => $r->days_to_pay !== null ? (string) $r->days_to_pay : '', 'hours' => $r->hours_to_pay !== null ? (string) $r->hours_to_pay : '',
            ])->all(),
        ];

        return view('payroll.runs.entry', ['run' => $run, 'cfg' => $cfg]);
    }

    public function entrySave(Request $request, PayRun $run): RedirectResponse
    {
        $d = $request->validate(['entries_json' => ['required', 'string', 'max:3000000']]);
        $back = redirect()->route('pay-runs.entry', $run);

        try {
            $raw = json_decode($d['entries_json'], true);
            if (! is_array($raw) || count($raw) > 10000) {
                throw ValidationException::withMessages(['run' => 'The values could not be read. Reload the page and try again.']);
            }
            $entries = [];
            foreach ($raw as $id => $e) {
                if (is_array($e)) {
                    $entries[(int) $id] = array_intersect_key($e, ['days' => 1, 'hours' => 1]);
                }
            }
            $n = $this->service->setBasis($run, $entries, $request->user());
        } catch (ValidationException $e) {
            return $back->with('error', $this->message($e));
        }

        return $back->with('status', $n ? "{$n} employee(s) updated." : 'Nothing changed.');
    }

    public function basis(Request $request, PayRun $run, PayRunEmployee $runEmployee): RedirectResponse
    {
        $this->owned($run, $runEmployee);
        $d = $request->validate(['days' => ['nullable', 'string', 'max:10'], 'hours' => ['nullable', 'string', 'max:10']]);

        return $this->attemptEmployee($run, $runEmployee, fn () => $this->service->setBasis($run, [$runEmployee->id => ['days' => $d['days'] ?? '', 'hours' => $d['hours'] ?? '']], $request->user()), 'Days and hours saved.');
    }

    public function variables(Request $request, PayRun $run, PayRunEmployee $runEmployee): RedirectResponse
    {
        $this->owned($run, $runEmployee);
        $d = $request->validate(['vars' => ['nullable', 'array'], 'vars.*' => ['nullable', 'string', 'max:15']]);

        return $this->attemptEmployee($run, $runEmployee, fn () => $this->service->setVariables($run, $runEmployee, $d['vars'] ?? [], $request->user()), 'Variables saved.');
    }

    public function addLine(Request $request, PayRun $run, PayRunEmployee $runEmployee): RedirectResponse
    {
        $this->owned($run, $runEmployee);
        $d = $request->validate(['pay_component_id' => ['required', 'integer', 'exists:pay_components,id'], 'amount' => ['required', 'string', 'max:20'], 'reason' => ['required', 'string', 'max:255'], 'taxable_amount' => ['nullable', 'string', 'max:20']]);

        return $this->attemptEmployee($run, $runEmployee, fn () => $this->service->addLine($run, $runEmployee, PayComponent::findOrFail($d['pay_component_id']), $d['amount'], $d['reason'], $request->user(), $d['taxable_amount'] ?? null), 'Manual line added.');
    }

    public function removeLine(Request $request, PayRun $run, PayRunEmployee $runEmployee, PayRunManualLine $line): RedirectResponse
    {
        $this->owned($run, $runEmployee);
        abort_unless($line->pay_run_employee_id === $runEmployee->id, 404);

        return $this->attemptEmployee($run, $runEmployee, fn () => $this->service->removeLine($run, $line, $request->user()), 'Manual line removed.');
    }

    /* ------------------------------ hold ------------------------------ */

    public function hold(Request $request, PayRun $run, PayRunEmployee $runEmployee): RedirectResponse
    {
        $this->owned($run, $runEmployee);
        $d = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->back($request, $run, $runEmployee, fn () => $this->service->setHold($run, $runEmployee, true, $d['reason'], $request->user()), 'Payment held. The employee is still calculated; no payment will be made until released.');
    }

    public function release(Request $request, PayRun $run, PayRunEmployee $runEmployee): RedirectResponse
    {
        $this->owned($run, $runEmployee);
        $d = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->back($request, $run, $runEmployee, fn () => $this->service->setHold($run, $runEmployee, false, $d['reason'], $request->user()), 'Payment released.');
    }

    /* ------------------------------ results ------------------------------ */

    /** The register in four views. Needs the permission to see amounts. */
    public function register(Request $request, PayRun $run): View
    {
        $by = array_key_exists((string) $request->query('by'), PayRunRegister::VIEWS) ? $request->query('by') : 'summary';
        $data = $this->register->items($run);
        $table = PayRunRegister::build($by, $data['items'], config('costcenters.levels'));

        $page = max(1, (int) $request->query('page', 1));
        $rows = new LengthAwarePaginator(array_slice($table['rows'], ($page - 1) * 100, 100), count($table['rows']), 100, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return view('payroll.runs.register', ['run' => $run->load(['scheme', 'period']), 'by' => $by, 'table' => $table, 'rows' => $rows, 'excluded' => $data['excluded']]);
    }

    public function registerExport(Request $request, PayRun $run)
    {
        $by = array_key_exists((string) $request->query('by'), PayRunRegister::VIEWS) ? $request->query('by') : 'summary';
        $table = PayRunRegister::build($by, $this->register->items($run)['items'], config('costcenters.levels'));
        Audit::log('pay_run.register_exported', $run, "{$run->label()} register exported ({$by})", context: ['view' => $by, 'rows' => count($table['rows'])]);

        $rows = array_map(fn ($r) => $r['cells'], $table['rows']);
        if ($table['foot']) {
            $rows[] = $table['foot'];
        }

        return Csv::download('pay-run-'.$run->label().'-'.$by.'.csv', $table['head'], $rows);
    }

    public function variance(Request $request, PayRun $run): View
    {
        $filter = in_array($request->query('show'), ['flagged', 'new'], true) ? $request->query('show') : 'all';
        $data = $this->register->variance($run, $filter, (string) $request->query('q'));

        $page = max(1, (int) $request->query('page', 1));
        $entries = new LengthAwarePaginator(array_slice($data['entries'], ($page - 1) * 50, 50), count($data['entries']), 50, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return view('payroll.runs.variance', ['run' => $run->load(['scheme', 'period']), 'entries' => $entries, 'breakdowns' => $this->register->breakdowns($run, $entries->items()), 'filter' => $filter, 'q' => (string) $request->query('q'), 'excluded' => $data['excluded'], 'sum' => $run->calc_summary]);
    }

    /* ------------------------------ internals ------------------------------ */

    private function owned(PayRun $run, PayRunEmployee $row): void
    {
        abort_unless($row->pay_run_id === $run->id, 404);
    }

    /** @return int[] */
    private function ids(string $json, int $max): array
    {
        $v = json_decode($json, true);
        if (! is_array($v) || count($v) > $max) {
            throw ValidationException::withMessages(['employee_ids' => "Choose up to {$max} employees."]);
        }

        return array_values(array_unique(array_filter(array_map('intval', $v))));
    }

    private function message(ValidationException $e): string
    {
        return (string) collect($e->errors())->flatten()->first();
    }

    private function attempt(PayRun $run, Closure $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return redirect()->route('pay-runs.show', $run)->with('error', $this->message($e));
        }

        return redirect()->route('pay-runs.show', $run)->with('status', $success);
    }

    private function attemptEmployee(PayRun $run, PayRunEmployee $row, Closure $action, string $success): RedirectResponse
    {
        $back = redirect()->route('pay-runs.employee', [$run, $row]);
        try {
            $action();
        } catch (ValidationException $e) {
            return $back->with('error', $this->message($e));
        }

        return $back->with('status', $success);
    }

    /** Hold and release are used from the run page and the employee page: go back to where the user was. */
    private function back(Request $request, PayRun $run, PayRunEmployee $row, Closure $action, string $success): RedirectResponse
    {
        $to = $request->input('return') === 'employee' ? redirect()->route('pay-runs.employee', [$run, $row]) : redirect()->route('pay-runs.show', $run);
        try {
            $action();
        } catch (ValidationException $e) {
            return $to->with('error', $this->message($e));
        }

        return $to->with('status', $success);
    }

    /** Rows for the employee picker (create and add screens). */
    private function pickRows($employees, PayPeriod $period): array
    {
        $from = $period->period_start->toDateString();
        $to = $period->period_end->toDateString();

        return $employees->map(fn ($e) => [
            'id' => $e->id, 'no' => $e->employee_no, 'name' => $e->display_name ?? $e->full_name ?? $e->employee_no, 'dept' => $e->department ?? '',
            'note' => PayRunDays::note($from, $to, $e->date_joined?->toDateString(), $e->last_working_date?->toDateString()) ?? '',
        ])->values()->all();
    }
}
