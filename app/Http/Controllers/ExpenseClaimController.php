<?php

namespace App\Http\Controllers;

use App\Models\PayPeriod;
use App\Services\ExpenseClaimService;
use App\Services\PayInputService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Expense claims of a pay period (scheme restrictions apply; out-of-scope periods are 404). */
class ExpenseClaimController extends Controller
{
    public function __construct(private ExpenseClaimService $service, private PayInputService $inputs) {}

    public function index(Request $request): View
    {
        $pick = $this->inputs->picker($request->user(), (int) $request->query('scheme') ?: null, (int) $request->query('period') ?: null);

        return view('payroll.expense-claims.index', $pick + ['sheet' => $pick['period'] ? $this->service->sheet($pick['period']) : null]);
    }

    public function pay(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'period' => ['required', 'integer'], 'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'employee_ids' => ['required', 'array', 'min:1', 'max:2000'], 'employee_ids.*' => ['integer'],
        ], ['employee_ids.required' => 'Choose at least one employee.', 'employee_ids.min' => 'Choose at least one employee.', 'paid_on.before_or_equal' => 'The paid date cannot be in the future.']);

        $period = PayPeriod::findOrFail($d['period']); // the scheme scope applies
        $back = redirect()->route('expense-claims.index', ['scheme' => $period->scheme_id, 'period' => $period->id]);

        try {
            $n = $this->service->markPaid($period, $d['employee_ids'], Carbon::parse($d['paid_on'])->startOfDay(), $request->user());
        } catch (ValidationException $e) {
            return $back->with('error', (string) collect($e->errors())->flatten()->first());
        }

        return $back->with('status', "{$n} employee(s) marked as paid on ".Carbon::parse($d['paid_on'])->format('d M Y').'.');
    }
}
