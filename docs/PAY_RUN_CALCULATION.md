# Pay runs, package 2: calculation

Needs pay runs package 1. Calculates every employee of a run; nothing is paid, recorded or locked.

## Install
1. Copy over the project. OVERWRITES (they contain package 1 plus the changes): app/Http/Controllers/PayRunController.php, app/Models/PayRun.php,
   app/Payroll/PayRunStatus.php, routes/pay_runs.php, resources/views/payroll/runs/show.blade.php, resources/views/payroll/runs/employee.blade.php,
   tests/Unit/Payroll/PayRunRulesTest.php.
   New: 1 migration, app/Payroll/PayRunCalculator.php, app/Services/PayRunCalculationService.php, tests/Unit/Payroll/PayRunCalculatorTest.php.
2. One manual edit in config/permissions.php, inside the 'Pay runs' group:
       'pay-runs.calculate' => 'Calculate and recalculate a pay run',
       'pay-runs.amounts'   => 'See calculated amounts (net pay, totals, pay lines) in a pay run',
3. `php artisan migrate`   (adds pay_runs.calc_summary)
4. `php artisan db:seed --class=AccessControlSeeder`, then `php artisan optimize:clear` and `php artisan route:clear`
5. Give roles the two permissions.
6. Tests: `php artisan test tests/Unit/Payroll/PayRunCalculatorTest.php tests/Unit/Payroll/PayRunRulesTest.php`

## What Calculate does (per employee)
1. **Salary** at the period end (version in force, latest saved on the last date). No salary = error.
2. **Pay of each line** by rate basis: monthly = the amount (prorated by calendar days when the component says so: amount x days to pay / calendar days,
   where days to pay = what you entered, else the days employed in the period); daily = rate x days to pay; hourly = rate x hours to pay (capped at the
   employee's hours limit, with a warning). Daily needs days and hourly needs hours entered, otherwise an error.
3. **Variable** components: the pay input of the period if any (used as entered), else the salary amount. **Entered each period**: the pay input, else 0.
4. **Formulas and percentages** through the existing engine, with the system variables: PERIOD_DAYS, DAYS_IN_MONTH, PAID_DAYS (= days to pay), PAID_HOURS,
   MAX_HOURS from the run and salary, and your manual variables (default 0). Rounding is per component, as on the payslip.
5. **Left out**: components paid as expense claim (silently), paid separately or lump sum / bonus (with a warning), inactive ones (warning).
   A component "Applies in" first / last period is still calculated (so formulas depending on it work) but marked "Not in this cycle" and not counted.
6. **Manual lines**: earning adds, deduction subtracts, and they count in the EPF / MSPS / ETF / tax bases like their component.
7. **Loans and hire purchase**: the month's installments, through the existing capital / interest / pay item split. Overdue loan installments = error;
   overdue hire purchase = warning and not deducted. Once a month, in the cycle of the pay item's "Applies in" ("every period" means the first cycle).
8. **EPF / MSPS / ETF** on the bases of the employee's own fund (ETF for everyone), the employee's own rate if set, none if exempt, only in cycles where the
   scheme deducts statutory amounts. **APIT** from Table 1 on the regular taxable base. **Dividend tax** (flat rate) on dividend components.
9. **Net** = gross - deductions - employee EPF/MSPS - APIT - dividend tax. Negative = error. Net is stored only when there are no errors.
10. **Snapshots** in the encrypted result: cost center path (missing = error), bank account (missing = warning unless the scheme pays cash), the installment ids.

## Screens
Run page: Calculate / Recalculate, totals (gross, net, to be paid now = net minus held, employer cost), "What needs attention" (problems grouped with counts and
examples), net per employee, filter "With errors only". Employee page: the full calculation (lines, bases, statutory, net, employer cost) with errors and warnings.
Amounts need pay-runs.amounts. Recalculating keeps all manual entries and sends nothing anywhere.

## Decisions I made (please confirm or change)
* Multi-cycle schemes: a monthly line is paid in full in every cycle unless its "Applies in" limits it. EPF / MSPS / ETF and APIT use THIS cycle's pay only
  (APIT with the monthly table), with a warning on every employee. This is almost certainly wrong for a scheme paid twice a month.
* Table 5 (joiners and leavers in the tax year): APIT uses Table 1 and the employee gets a warning. There is no year-to-date data to do better.
* Working-day proration is not applied (full amount, warning): use days to pay with a calendar-day component, or a manual line.
* WORKING_DAYS, PRESENT_DAYS, LWP_DAYS and the other manual variables are 0 unless you enter them.
* Calculation runs inside the request (up to 300 seconds) in one transaction. If a very large run is too slow, it should become a queued job.

## Not built yet
Variance against the previous run, review / approve / lock (with loan and hire purchase recording and period lock), full result register and payslips,
payment file. Approval will refuse a run with any error.
