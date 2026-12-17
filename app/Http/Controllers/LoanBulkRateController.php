<?php

namespace App\Http\Controllers;

use App\Models\LoanType;
use App\Models\Scheme;
use App\Services\LoanBulkRateService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Change the interest rate of many loans: choose scheme, loan type, month and rate, review, tick the loans, apply. */
class LoanBulkRateController extends Controller
{
    public function __construct(private LoanBulkRateService $bulk) {}

    public function index(Request $request): View|RedirectResponse
    {
        $rows = $filters = null;
        if ($request->has('rate')) {
            $filters = $this->filters($request);
            $rows = $this->bulk->preview($this->bulk->candidates($filters['scheme'], $filters['type']), $filters['month'], $filters['rate']);
        }

        return view('loans.rates.index', [
            'schemes' => Scheme::visibleTo($request->user())->orderBy('name')->get(),
            'types' => LoanType::orderBy('name')->get(), // inactive types too: their loans are still running
            'filters' => $filters, 'rows' => $rows,
        ]);
    }

    public function apply(Request $request): RedirectResponse
    {
        $f = $this->filters($request);
        $d = $request->validate([
            'loan_ids' => ['required', 'string', 'regex:/^\d+(,\d+)*$/'], 'change_note' => ['required', 'string', 'max:500'],
        ], ['loan_ids.required' => 'Select at least one loan.']);

        set_time_limit(600);
        $result = $this->bulk->apply($f['scheme'], $f['type'], array_map('intval', explode(',', $d['loan_ids'])), $f['month'], $f['rate'], $d['change_note'], $request->user());

        return redirect()->route('loans.rates.index', ['scheme' => $f['scheme'], 'type' => $f['type'], 'month' => $f['month']->format('Y-m'), 'rate' => $f['rate']])
            ->with('status', "Interest rate changed on {$result['changed']} loan(s).")
            ->with('skipped', $result['skipped']);
    }

    /** @return array{scheme: int, type: int, month: Carbon, rate: string} */
    private function filters(Request $request): array
    {
        $d = $request->validate([
            'scheme' => ['required', 'integer'], 'type' => ['required', 'integer', 'exists:loan_types,id'],
            'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'rate' => ['required', 'regex:/^\d{1,3}(\.\d{1,4})?$/', 'numeric', 'max:100'],
        ], ['rate.regex' => 'Enter a rate from 0 to 100 (up to 4 decimals).']);
        abort_unless(Scheme::visibleTo($request->user())->whereKey((int) $d['scheme'])->exists(), 404);

        return ['scheme' => (int) $d['scheme'], 'type' => (int) $d['type'], 'month' => Carbon::createFromFormat('Y-m-d', $d['month'].'-01')->startOfDay(), 'rate' => (string) $d['rate']];
    }
}
