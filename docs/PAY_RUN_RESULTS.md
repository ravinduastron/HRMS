# Pay runs, package 3: variance, register, checks (and two corrections to package 2)

Needs pay runs packages 1 and 2.

## Install
1. Copy over the project. OVERWRITES (they contain packages 1 and 2 plus the changes): app/Http/Controllers/PayRunController.php, app/Models/PayRun.php,
   app/Payroll/PayRunCalculator.php, app/Services/PayRunCalculationService.php, routes/pay_runs.php, resources/views/payroll/runs/show.blade.php,
   tests/Unit/Payroll/PayRunCalculatorTest.php.
   New: config/payruns.php, 1 migration, app/Payroll/{PayRunVariance,PayRunRegister}.php, app/Services/PayRunRegisterService.php,
   resources/views/payroll/runs/{register,variance}.blade.php, tests/Unit/Payroll/{PayRunVarianceTest,PayRunRegisterTest}.php.
2. Two manual edits:
   * config/permissions.php, in the 'Pay runs' group:
         'pay-runs.export' => 'Export the pay run register to CSV (also needs the permission to see amounts)',
   * config/reencrypt.php (tables), IMPORTANT for APP_KEY rotation:
         'pay_runs' => ['columns' => ['calc_summary']],
3. `php artisan migrate`
   **This migration clears the saved totals of every run already calculated** (see "Corrections"). Press Recalculate on those runs.
4. `php artisan db:seed --class=AccessControlSeeder`, then `php artisan optimize:clear` and `php artisan route:clear`
5. Give roles pay-runs.export where needed. Register and variance need pay-runs.amounts (package 2).
6. Tests: `php artisan test tests/Unit/Payroll`

## Corrections to package 2
* The saved run totals (gross, net, employer cost) were stored as plain JSON. They are now encrypted like every other payroll amount, and never in the audit log.
* Two error messages (negative net pay, an installment that cannot be deducted) printed an amount into the plain `errors` column. They no longer do.
  Errors and warnings never contain amounts (variance warnings give a percentage only). Errors already saved keep the old text until you recalculate.

## Variance against the previous run
* On every Calculate: each employee's net pay is compared with the SAME employee's latest earlier run (calculated, reviewed, approved or locked; not cancelled),
  whose period ended before this one began and within config('payruns.variance_lookback_days') = 120 days. A different cycle or scheme counts.
* Flagged when the change is BOTH more than config('payruns.variance_percent') = 20 % AND at least config('payruns.variance_min_amount') = 1,000. If the previous net was
  zero there is no percentage: it is flagged when the change reaches the minimum amount. These three numbers are my defaults: change them in config/payruns.php.
* A flagged employee gets a warning (percentage and previous run, no amounts). No previous run = "new" (counted, not flagged).
* Screen: Pay runs > a run > Variance (flagged first, search, flagged-only / new-only). The run page shows the counts.
* Not approved yet: a previous run may itself be wrong. The screen shows the previous run's status.

## Register (Pay runs > a run > Register)
Four views of the last calculation, for employees without errors, with totals over the whole table: Summary (gross, deductions, EPF / MSPS + tax, net, employer cost,
payment status, cost center), By pay item (one column per item), By group (one column per payslip group), By cost center (Division > Department > Section, rolled up
from the cost center stored in each result, so later changes to the tree never alter it). Held employees are included and shaded. Pay items marked "Not in this cycle"
are left out. CSV export of the chosen view needs pay-runs.export and is written to the audit log (view and row count, no amounts).

## New check
The run page warns when payroll employees of the scheme are not in ANY live run of the pay period (they would silently not be paid), with a link to add them.

## Not built yet
Review / approve / lock (loan and hire purchase recording, period lock, approval refusing runs with errors), payslips, the payment file for normal and released-hold payments.
Held-employee totals are visible (to be paid now = net minus held).
