<?php

namespace App\Http\Controllers;

use App\Models\PayRun;
use App\Services\PayRunLifecycleService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Review, approve and lock. Each step has its own permission (routes). An out-of-scope run is a 404. */
class PayRunLifecycleController extends Controller
{
    public function __construct(private PayRunLifecycleService $service) {}

    public function review(Request $request, PayRun $run): RedirectResponse
    {
        return $this->attempt($run, function () use ($run, $request) {
            $this->service->review($run, $request->user());

            return "{$run->label()} reviewed.";
        });
    }

    public function approve(Request $request, PayRun $run): RedirectResponse
    {
        return $this->attempt($run, function () use ($run, $request) {
            $this->service->approve($run, $request->user());

            return "{$run->label()} approved. Its results can no longer change.";
        });
    }

    public function lock(Request $request, PayRun $run): RedirectResponse
    {
        @set_time_limit(300);

        return $this->attempt($run, function () use ($run, $request) {
            $r = $this->service->lock($run, $request->user());

            return "{$run->label()} locked: {$r['loans']} loan and {$r['hire_purchases']} hire purchase installment(s) recorded as deducted, pay period locked.";
        });
    }

    private function attempt(PayRun $run, Closure $action): RedirectResponse
    {
        try {
            $msg = $action();
        } catch (ValidationException $e) {
            return redirect()->route('pay-runs.show', $run)->with('error', (string) collect($e->errors())->flatten()->first());
        }

        return redirect()->route('pay-runs.show', $run)->with('status', $msg);
    }
}
