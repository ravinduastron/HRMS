# Pay runs, package 1: set-up, manual entries, holds

Needs pay periods, pay inputs, company (paying accounts), cost centers and salary packages already installed.
Package 1 does NOT calculate anything yet (package 2), approve or lock (package 4).

## Install
1. Copy over the project. Overwrites nothing. New: 1 migration, 5 models, 1 scope, app/Payroll/{PayRunStatus,PayRunDays,PayRunInput}.php,
   app/Services/PayRunService.php, app/Http/Controllers/PayRunController.php, routes/pay_runs.php, resources/views/payroll/runs/*,
   tests/Unit/Payroll/PayRunRulesTest.php.
2. Four small manual edits (these files are large and already contain your earlier modules):

### app/Providers/AppServiceProvider.php (in boot(), with the other route groups). Without this line every pay run URL is a 404.
    Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/pay_runs.php'));

### config/permissions.php (a new group)
    'Pay runs' => [
        'pay-runs.view'   => 'View pay runs (of your schemes)',
        'pay-runs.create' => 'Create pay runs, add and remove employees, change the paying account',
        'pay-runs.manual' => 'Enter days, hours, manual variables and manual lines in a pay run',
        'pay-runs.cancel' => 'Cancel a pay run that is not approved',
        'pay-runs.hold'   => 'Hold and release an employee\'s payment (any time, also after lock)',
    ],

### config/navigation.php (Payroll section, after the Pay inputs item)
    ['label' => 'Pay runs', 'icon' => 'banknotes', 'url' => '/payroll/runs', 'can' => 'pay-runs.view', 'live' => true],

### config/reencrypt.php (tables)
    'pay_run_employees'    => ['columns' => ['results', 'net_pay']],
    'pay_run_manual_lines' => ['columns' => ['amount']],

3. `php artisan migrate`
4. `php artisan db:seed --class=AccessControlSeeder`
5. `php artisan optimize:clear` and `php artisan route:clear`
6. Give roles the permissions. Payroll > Pay runs.
7. Tests: `php artisan test tests/Unit/Payroll/PayRunRulesTest.php`

## What it does
* **New pay run**: scheme and stored pay period (same picker as pay inputs), then ALL available payroll employees or the ones you tick, an optional
  paying account (default preselected) and a note. Available = payroll-active, in the scheme, in your schemes, employed at least one day in the period
  (joiners and leavers inside the period are included), and not already in another live run of that period. A locked period takes no new run.
* **One live run per employee and period**: enforced by the database (a unique key on pay period, employee and a "live" flag). Different employee sets can
  have separate runs of the same period. Two people creating at once: the second gets a clear message.
* **Add / remove employees** while the run is not approved. A run always keeps at least one employee (cancel it instead).
* **Days & hours** (Days & hours button, bulk grid with filters and "set for selected"): days to pay (0 to the calendar days of the period) and hours to pay
  (0 to 744), up to 2 decimals. Empty = default: monthly lines use the days employed in the period. Daily-wage staff need days and hourly staff need hours;
  the run page marks them "Needed". The calculation package will refuse to calculate until they are filled. They map to PAID_DAYS and PAID_HOURS.
  Values are sent as one JSON field, so large runs cannot hit PHP's max_input_vars.
* **Employee page** (open an employee in the run): days and hours, manual variables (WORKING_DAYS, PRESENT_DAYS, ABSENT_DAYS, LWP_DAYS, LATE_HOURS,
  OT_HOURS, OT_DOUBLE_HOURS, OT_TRIPLE_HOURS, WORKED_HOURS: they feed your formulas like the system variables), and manual lines.
* **Manual lines**: a one-off earning or deduction (positive amount, the component's type decides the sign) with a reason. Components in force at the period
  end only. Expense-claim components and lump-sum (bonus) components are refused: they are paid outside the run. Amounts are encrypted.
* **Payment hold**: Hold / Release with a reason each time, at any time (also after lock), not on a cancelled run. A held employee is still calculated;
  only the payment is held. History is kept (immutable). Holds never send a run back to draft.
* **Cancel**: with a reason, until the run is approved. The employees are freed (a new run can take them). A cancelled run stays visible.
* **Paying account**: changeable until the run is locked.
* **Status**: a change to a calculated or reviewed run (employees, days, hours, variables, lines) sends it back to draft, because the calculation is out of date.
  Approved runs cannot be changed or sent back.
* Users see only runs of their schemes (out-of-scope runs and employees are 404). Audit entries record who, what and counts, never amounts.

## Not built yet
Calculation and checks (package 2), results and variance screens (3), review/approve/lock with loan, hire purchase and period recording (4),
payment file for normal and released-hold payments (later; the hold flag and history are ready for it).

## Rules decided with you
Daily wage = daily rate x days to pay, entered by hand with no default. Bonus is not in the run. No attendance or leave is read. No pay date on the run.
A locked run is final. No unapprove.
