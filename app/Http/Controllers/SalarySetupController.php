<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayComponent;
use App\Models\SalarySetupBatch;
use App\Models\SalarySetupRow;
use App\Models\SalaryStructure;
use App\Models\Scheme;
use App\Services\SalarySetupService;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk initial salary set-up (assign a structure and the starting amounts) for the schemes the user may see; out-of-scope set-ups are 404.
 * Nothing changes until a set-up is applied. Excel set-ups need the import permission, screen ones the manage permission.
 */
class SalarySetupController extends Controller
{
    public function __construct(private SalarySetupService $service) {}

    public function index(Request $request): View
    {
        $status = array_key_exists((string) $request->query('status'), SalarySetupBatch::STATUSES) ? $request->query('status') : null;

        return view('salary.setup.index', [
            'batches' => SalarySetupBatch::with('scheme')->when($status, fn ($q, $s) => $q->where('status', $s))
                ->when($request->query('scheme'), fn ($q, $s) => $q->where('scheme_id', $s))->latest('id')->paginate(20)->withQueryString(),
            'status' => $status, 'schemes' => Scheme::visibleTo($request->user())->orderBy('name')->get(),
        ]);
    }

    /* ------------------------------ on screen ------------------------------ */

    public function create(Request $request): View
    {
        $pick = $this->pick($request);
        $scheme = $pick['scheme'];

        $structures = $scheme ? $this->service->structures($scheme) : collect();

        // What the grid needs per structure: the components that carry an amount (and whether they take a fixed taxable amount). No amounts here.
        $cfg = $structures->mapWithKeys(function ($s) {
            $plan = $this->service->plan($s);

            return [(string) $s->id => ['problem' => $plan['problem'], 'lines' => collect($plan['lines'])->filter(fn ($l) => $l['carries'])->map(fn ($l) => [
                'id' => $l['id'], 'code' => $l['code'], 'name' => $l['name'], 'taxable' => $l['taxable_ok'], 'variable' => $l['variable'],
            ])->values()->all()]];
        })->all();

        return view('salary.setup.create', $pick + [
            'employees' => $scheme ? $this->service->eligibleEmployees($scheme) : collect(), 'structures' => $structures, 'cfg' => (object) $cfg,
        ]);
    }

    /**
     * Stages the chosen employees with ONE structure. Amounts and fixed taxable amounts typed in the grid (amounts[employee id][component id]) replace the
     * structure's defaults; a blank cell keeps the default, and a fixed amount with no default may stay blank here.
     */
    public function store(Request $request): RedirectResponse
    {
        $allowed = Scheme::visibleTo($request->user())->pluck('id')->all();
        $d = $request->validate([
            'scheme' => ['required', 'integer', Rule::in($allowed)], 'effective_from' => ['required', 'date'], 'reason' => ['required', 'string', 'max:500'],
            'structure_id' => ['required', 'integer'], 'employee_ids' => ['required', 'array', 'min:1', 'max:2000'], 'employee_ids.*' => ['integer'],
            'amounts' => ['nullable', 'array'], 'amounts.*' => ['array'], 'amounts.*.*' => ['nullable', 'string', 'max:20'],
            'taxables' => ['nullable', 'array'], 'taxables.*' => ['array'], 'taxables.*.*' => ['nullable', 'string', 'max:20'],
        ], ['scheme.in' => 'You can only use schemes that are allocated to you.', 'employee_ids.required' => 'Choose at least one employee.']);

        $scheme = Scheme::findOrFail($d['scheme']);
        $structure = SalaryStructure::where('scheme_id', $scheme->id)->findOrFail($d['structure_id']); // the scheme scope applies
        $ids = array_values(array_unique(array_map('intval', $d['employee_ids'])));
        $employees = Employee::query()->payrollEligible()->where('scheme_id', $scheme->id)->whereIn('id', $ids)->orderBy('employee_no')->get(); // the scheme scope applies
        if ($employees->count() !== count($ids)) {
            throw ValidationException::withMessages(['employee_ids' => 'An employee was not found, is not in this scheme, or is not in payroll.']);
        }

        // The grid names its cells by component id; the service works with codes
        $codes = PayComponent::pluck('code', 'id');
        $cells = function (array $all, int $employeeId) use ($codes): array {
            $out = [];
            foreach (($all[$employeeId] ?? []) as $componentId => $v) {
                if (is_scalar($v) && trim((string) $v) !== '' && isset($codes[(int) $componentId])) {
                    $out[$codes[(int) $componentId]] = trim((string) $v);
                }
            }

            return $out;
        };
        $entries = $employees->map(fn ($e) => ['row' => null, 'employee_no' => $e->employee_no, 'structure' => $structure->name,
            'amounts' => $cells($d['amounts'] ?? [], $e->id), 'taxables' => $cells($d['taxables'] ?? [], $e->id)])->all();
        $batch = $this->service->stage($scheme, Carbon::parse($d['effective_from']), $d['reason'], 'screen', null, $entries, $request->user(), true);

        return redirect()->route('salary-setup.show', $batch)->with('status', 'Review the structure and amounts, then confirm.');
    }

    /* ------------------------------ Excel ------------------------------ */

    public function importIndex(Request $request): View
    {
        $pick = $this->pick($request);

        return view('salary.setup.import', $pick + [
            'structures' => $pick['scheme'] ? $this->service->structures($pick['scheme']) : collect(),
            'waiting' => $pick['scheme'] ? $this->service->eligibleEmployees($pick['scheme'])->count() : 0,
            'batches' => SalarySetupBatch::with('scheme')->where('source', 'import')->latest('id')->limit(15)->get(),
        ]);
    }

    public function template(Request $request): Response
    {
        $d = $request->validate(['scheme' => ['required', 'integer'], 'structure_id' => ['nullable', 'integer']]);
        $scheme = Scheme::visibleTo($request->user())->findOrFail($d['scheme']);
        $structure = ! empty($d['structure_id']) ? SalaryStructure::where('scheme_id', $scheme->id)->findOrFail($d['structure_id']) : null;

        $binary = $this->service->template($scheme, $structure);
        Audit::log('salary_setup.template_downloaded', $scheme, "Salary set-up sheet downloaded for {$scheme->name}", context: ['scheme_id' => $scheme->id]);

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="salary-setup-scheme'.$scheme->id.'.xlsx"', 'Cache-Control' => 'no-store',
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $allowed = Scheme::visibleTo($request->user())->pluck('id')->all();
        $d = $request->validate([
            'scheme' => ['required', 'integer', Rule::in($allowed)], 'effective_from' => ['required', 'date'], 'reason' => ['required', 'string', 'max:500'],
            'file' => ['required', 'file', 'extensions:xlsx', 'max:8192'],
        ], ['file.extensions' => 'Upload an Excel .xlsx file (use the template).', 'file.max' => 'The file is too large.', 'scheme.in' => 'You can only use schemes that are allocated to you.']);

        $file = $request->file('file');
        $batch = $this->service->stageFile($file->getRealPath(), $file->getClientOriginalName(), Scheme::findOrFail($d['scheme']), Carbon::parse($d['effective_from']), $d['reason'], $request->user());

        return redirect()->route('salary-setup.show', $batch)->with('status', 'File checked. Review the result, then confirm.');
    }

    /* ------------------------------ one set-up ------------------------------ */

    public function show(Request $request, SalarySetupBatch $batch): View
    {
        $status = in_array($request->query('status'), ['valid', 'error', 'applied'], true) ? $request->query('status') : null;
        $batch->load('scheme');

        return view('salary.setup.show', [
            'batch' => $batch, 'status' => $status,
            'rows' => $batch->rows()->when($status, fn ($q, $s) => $q->where('status', $s))->paginate(40)->withQueryString(),
            'warningRows' => $batch->rows()->whereNotNull('warnings')->count(),
            'canAct' => $request->user()->can($this->permission($batch)),
        ]);
    }

    /** Starting amounts of the rows on the page, on demand, always logged. */
    public function reveal(Request $request, SalarySetupBatch $batch): JsonResponse
    {
        $ids = collect(explode(',', (string) $request->query('rows')))->map(fn ($i) => (int) $i)->filter()->take(100)->all();
        $rows = SalarySetupRow::where('salary_setup_batch_id', $batch->id)->whereIn('id', $ids)->get();
        Audit::log('salary_setup.revealed', $batch, "Salary set-up #{$batch->id} amounts viewed", context: ['batch_id' => $batch->id, 'rows' => $rows->count(), 'scheme_id' => $batch->scheme_id]);

        return response()->json([
            'rows' => $rows->mapWithKeys(fn ($r) => [$r->id => collect($r->data['lines'] ?? [])->mapWithKeys(fn ($l) => [$l['code'] => ['amount' => $l['amount'] ?? null, 'taxable' => $l['taxable'] ?? null]])->all()]),
            'seconds' => (int) config('salary.reveal_seconds'),
        ])->header('Cache-Control', 'no-store');
    }

    public function apply(Request $request, SalarySetupBatch $batch): RedirectResponse
    {
        abort_unless($request->user()->can($this->permission($batch)), 403);

        return $this->attempt($batch, function () use ($batch, $request) {
            $r = $this->service->apply($batch, $request->user());

            return "Salary set up for {$r['employees']} employee(s).";
        });
    }

    public function discard(Request $request, SalarySetupBatch $batch): RedirectResponse
    {
        abort_unless($request->user()->can($this->permission($batch)), 403);

        return $this->attempt($batch, function () use ($batch) {
            $this->service->discard($batch);

            return 'Set-up discarded. Nothing was changed.';
        });
    }

    /* ------------------------------ internals ------------------------------ */

    private function permission(SalarySetupBatch $batch): string
    {
        return $batch->source === 'import' ? 'salary-setup.import' : 'salary-setup.manage';
    }

    private function pick(Request $request): array
    {
        $schemes = Scheme::visibleTo($request->user())->orderBy('name')->get();
        $date = $request->query('date') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->query('date')) ? Carbon::parse($request->query('date'))->startOfDay() : today();

        return ['schemes' => $schemes, 'scheme' => $schemes->firstWhere('id', (int) $request->query('scheme')) ?? $schemes->first(), 'date' => $date];
    }

    private function attempt(SalarySetupBatch $batch, callable $action): RedirectResponse
    {
        try {
            return redirect()->route('salary-setup.show', $batch)->with('status', $action());
        } catch (ValidationException $e) {
            return redirect()->route('salary-setup.show', $batch)->with('error', (string) collect($e->errors())->flatten()->first());
        }
    }
}
