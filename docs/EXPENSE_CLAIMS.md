# Removed employees in the sync, and expense claims

## Install
1. Copy over the project. OVERWRITES: app/Services/Mihcm/{MihcmClient,EmployeeMapper,EmployeeSyncService}.php (existing behaviour unchanged).
   New: 2 migrations, app/Payroll/ExpenseClaim.php, app/Models/ExpenseClaimPayment.php, app/Services/ExpenseClaimService.php,
   app/Http/Controllers/ExpenseClaimController.php, routes/expense_claims.php, resources/views/payroll/expense-claims/index.blade.php,
   tests/Unit/Payroll/ExpenseClaimTest.php.
2. Manual edits (below).
3. `php artisan migrate`
4. `php artisan db:seed --class=AccessControlSeeder`
5. `php artisan optimize:clear` and `php artisan route:clear`; restart the queue worker.
6. Give roles expense-claims.view / expense-claims.pay. Payroll > Expense claims.
7. Tests: `php artisan test tests/Unit/Payroll/ExpenseClaimTest.php`

## Manual edits

### app/Providers/AppServiceProvider.php (boot)
    Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/expense_claims.php'));

### config/permissions.php (new group)
    'Expense claims' => [
        'expense-claims.view' => 'View expense claims of a pay period (of your schemes)',
        'expense-claims.pay'  => 'Mark expense claims as paid',
    ],

### config/navigation.php (Payroll section items, e.g. after Pay inputs)
    ['label' => 'Expense claims', 'icon' => 'banknotes', 'url' => '/payroll/expense-claims', 'can' => 'expense-claims.view', 'live' => true],

### config/reencrypt.php (tables)
    'expense_claim_payments' => ['columns' => ['total', 'lines']],

### app/Http/Controllers/PayComponentController.php (versionRules)
Replace   'payment_timing' => ['required', Rule::in(['regular', 'separate'])],
with      'payment_timing' => ['required', Rule::in(['regular', 'separate', 'expense_claim'])],

### resources/views/payroll/components/_form.blade.php
Replace   @foreach (['regular' => 'With salary', 'separate' => 'Separately'] as $k => $t)
with      @foreach (['regular' => 'With salary', 'separate' => 'Separately', 'expense_claim' => 'As expense claim (not in the pay run)'] as $k => $t)

### resources/views/payroll/components/show.blade.php
Replace   {{ $cur->payment_timing === 'separate' ? 'Separately' : 'With salary' }}
with      {{ ['separate' => 'Separately', 'expense_claim' => 'As expense claim'][$cur->payment_timing] ?? 'With salary' }}

### resources/views/payroll/components/index.blade.php
After the block   @if ($v->payment_timing === 'separate') <x-badge color="amber">Separate</x-badge> @endif   add
    @if ($v->payment_timing === 'expense_claim')<x-badge color="brand">Expense claim</x-badge>@endif

### resources/views/employees/show.blade.php ($employment array)
After   'Last working day' => $d($employee->last_working_date),   add   'Resignation type' => $employee->resignation_type,

### app/Services/PayInputService.php (an input cannot change after the employee's expense claim was paid)
1. In check(), right after the   if (! $periodChecked) { ... }   block, add
       $this->assertNotPaidAsExpense($period, $employee->id, $component);
2. In remove(), right after   $component = PayComponent::findOrFail($input->pay_component_id);   add
       $this->assertNotPaidAsExpense($period, $input->employee_id, $component);
3. Add this method next to the other internals:
       private function assertNotPaidAsExpense(PayPeriod $period, int $employeeId, PayComponent $component): void
       {
           if ($component->loadMissing('versions')->current($period->period_end)?->payment_timing !== 'expense_claim') {
               return;
           }
           if (\App\Models\ExpenseClaimPayment::withoutGlobalScopes()->where('pay_period_id', $period->id)->where('employee_id', $employeeId)->exists()) {
               throw ValidationException::withMessages(['amounts' => 'This employee\'s expense claim for this period is already marked as paid, so '.$component->code.' cannot be changed.']);
           }
       }

## Removed employees (MiHCM sync)
* The sync fetches the active list, then /profile/employees/deleted/batch/{n}, stopping at isLastRecord = true or an empty page (employees: null).
  Both lists are fetched before anything is written; a failure of either changes nothing. `mihcm:sync-employees` does the same.
* An employee in the removed list that we hold: resigned_date, resignation_effect_date, last_working_date and the new resignation_type are updated,
  mihcm_deleted = true and mihcm_active = false. A date MiHCM sends empty or as 1901 never blanks a value we hold; an empty type does not either.
  Changes appear in the run's change log (type "deactivated" when it newly became removed, otherwise "updated") and in the run counts.
* In both lists (re-hired): the active record wins. Not in our database: skipped (the count is in the sync's audit entry, not in the run log).
* Employees found in the removed list are no longer treated as "missing from the API".
* Fetched = active records + removed records that matched an employee here.
* ASSUMPTION: resignationType is sent as plain text. If it is an object, tell me its shape.

## Expense claims
* Pay component > "Paid" has a new value, As expense claim. The pay run (not built) must leave these out.
* Payroll > Expense claims: pick scheme and pay period. Each payroll employee of the scheme who has an expense-claim item with an amount is listed,
  one column per item and a Total. Select one or more unpaid employees, choose the paid date (not in the future) and Mark as paid.
  Paid shows the date and who; the amounts are a snapshot taken at that moment (encrypted). An employee can be marked once per period. There is no undo yet.
* Amount of an item: the pay input of the period if there is one (used as entered); otherwise the salary amount at the period end, prorated by
  calendar days (joiners and leavers) when the component's proration is "By calendar days". "By working days" shows the full amount with a note.
  Daily or hourly rates need a pay input. Fixed, variable and entered-each-period items are supported; formula/percentage/system items are named in a warning.
* "Applies in" (every / first / last period) is respected per pay period.
* Upload: items of method "Variable amount" or "Entered each period" are already in Pay inputs > Import from Excel. Fixed items come from the salary.
* Not built yet: separate bank accounts for expense claims, paying through a bank file, undo, approval.
* Limitation: reversing a pay input upload (Pay inputs) after an employee was paid is not blocked.
