# Pay runs, package 4: review, approve, lock

Needs pay runs packages 1 to 3.

## Install
1. Copy over the project. OVERWRITES: app/Payroll/PayRunStatus.php, app/Models/PayRun.php, app/Models/PayRunEmployee.php,
   config/payruns.php (same values, plus one new setting), routes/pay_runs.php.
   New: 1 migration, app/Services/PayRunLifecycleService.php, app/Http/Controllers/PayRunLifecycleController.php,
   resources/views/payroll/runs/_lifecycle.blade.php, tests/Unit/Payroll/PayRunLifecycleStatusTest.php.
2. Manual edits (below).
3. `php artisan migrate`
4. `php artisan db:seed --class=AccessControlSeeder`, then `php artisan optimize:clear` and `php artisan route:clear`
5. Give roles pay-runs.review / pay-runs.approve / pay-runs.lock.
6. Tests: `php artisan test tests/Unit/Payroll`

## Manual edits

### config/permissions.php ('Pay runs' group)
    'pay-runs.review'  => 'Review a calculated pay run',
    'pay-runs.approve' => 'Approve a reviewed pay run',
    'pay-runs.lock'    => 'Lock an approved pay run (records loan and hire purchase installments, locks the pay period)',

### resources/views/payroll/runs/show.blade.php
Right after the closing `@endif` of the first alert block (the one ending with "Press Recalculate."), add:
    @include('payroll.runs._lifecycle')

### app/Services/PayPeriodService.php, in reopen(), after the "locked by a pay run" check
    if (\App\Models\PayRun::withoutGlobalScopes()->where('pay_period_id', $p->id)->whereIn('status', ['approved', 'locked'])->exists()) {
        throw ValidationException::withMessages(['period' => 'An approved or locked pay run uses this pay period, so it cannot be reopened.']);
    }

### app/Http/Controllers/LoanDeductionController.php and HirePurchaseDeductionController.php, first lines of record()
    $month = \Carbon\Carbon::createFromFormat('Y-m-d', $request->input('month').'-01');
    if (app(\App\Services\PayRunLifecycleService::class)->monthHasRuns($month)) {
        return back()->with('error', 'A pay run exists for this month: the run records the installments itself when it is locked.');
    }

### app/Services/SalaryAdjustmentService.php, in rollback(), after the $byEmployee->isEmpty() check
    if (app(PayRunLifecycleService::class)->salaryUsedByLockedRun($byEmployee->keys()->map(fn ($i) => (int) $i)->all(), $batch->effective_from)) {
        throw ValidationException::withMessages(['reason' => 'A locked pay run has already used this salary, so the adjustment cannot be rolled back. Make a new adjustment instead.']);
    }
    (add `use App\Services\PayRunLifecycleService;` is not needed inside the same namespace)

### app/Services/PayRunCalculationService.php, in the employee loop, after the hire purchase "has left" warning
    if (HirePurchaseService::hasLeft($e) && \App\Models\Loan::withoutGlobalScopes()->where('employee_id', $eid)->where('status', 'active')->exists()) {
        $extraWarn[] = 'The employee has left or is inactive but still has an active loan. Decide how it is recovered.';
    }

## Rules
* **Review** (calculated): refused when any employee has errors or no calculation, or when something that feeds the results changed after the
  calculation. Notes (warnings, flagged variance, held payments, employees in no run) are shown, not blocking. Typed REVIEW.
* **Approve** (reviewed): the same checks, plus every employee has a cost center at the period end, and an active paying account is chosen (unless the
  scheme pays cash). If PAYRUN_SEPARATE_APPROVER=true the approver must differ from the reviewer; default false (one person with both permissions may do both).
  Typed APPROVE. After approval: no edits, no recalculation, no cancel; the results table refuses changes (only the payment hold). The paying account may still change.
* **Lock** (approved): the same checks again, and the pay period must be Closed. Inside ONE transaction: every loan and hire purchase installment stored in the
  results is recorded as deducted on the period end date (any installment no longer pending undoes the whole lock), the period is locked
  (PayPeriodService::lock; if another run already locked it, nothing more), and the paying account is saved on the run (bank, branch, last 4 digits, holder).
  Typed LOCK. A locked run is final. Payment holds remain possible.
* **Staleness**: checked at every step against the calculation time: salary versions, pay inputs and additions, cost centers, employee contribution rates,
  contribution rate / tax table versions, pay component versions, employee details. Any of these = "Recalculate the run".
* Period locking by the first locked run freezes the period for other runs of it too (they can still be locked, but inputs and reopening are closed).
* Audit: reviewed, approved, locked (counts only, no amounts).

## Decisions I made (please confirm or change)
1. Close the pay period before LOCK (not before approve), as the earlier docs said.
2. Same person may review and approve unless PAYRUN_SEPARATE_APPROVER is set.
3. Installments are recorded on the period END date.
4. No unapprove and no unlock, as decided earlier.
5. variance_percent is 10 in config/payruns.php while PAY_RUN_RESULTS.md says 20: I left it at 10. Tell me which is right.

## Not built yet
Payment file (pay date, bank formats, released holds), payslips, statutory returns, reports.
