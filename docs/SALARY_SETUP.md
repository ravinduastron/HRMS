# Salary setup (bulk structure assignment and initial amounts)

Assign a salary structure, and the starting amounts of its components, to MANY employees of ONE scheme at once, on screen or through one Excel sheet.
Every set-up is staged and reviewed before it is applied. Needs the salary structures / employee salary, pay inputs (Excel reader and writer)
and salary adjustments packages already installed.

## Why a separate module (and not Salary adjustments)
Salary adjustments change amounts an employee ALREADY has: every row is "current amount -> new amount" and the base salary must exist
(EmployeeSalaryService::setAmounts() refuses an employee with no salary). Setting up a salary is a different job: choose a structure, copy its components,
give starting amounts. It has no current amount, no mode (increment / portion), and it cannot be rolled back the same way. The two modules share the
same pattern (stage, review, apply, audit, encrypted rows) and the same Excel plumbing, but keep their own tables, permissions and screens.

## Install
1. Copy over the project. Overwrites: app/Providers/AppServiceProvider.php, config/permissions.php, config/navigation.php, config/reencrypt.php,
   app/Services/EmployeeSalaryService.php (assign() got an optional last argument, `$amounts`; existing callers are unchanged).
   New: 1 migration, 2 models, app/Payroll/SalarySetupSheet.php, app/Services/SalarySetupService.php, app/Http/Controllers/SalarySetupController.php,
   routes/salary_setup.php, resources/views/salary/setup/*, tests/Unit/Payroll/SalarySetupSheetTest.php.
2. `php artisan migrate`
3. `php artisan db:seed --class=AccessControlSeeder`   (adds the salary-setup.* permissions to Super Admin)
4. `php artisan optimize:clear` and `php artisan route:clear`
5. Give roles the permissions. Compensation > Salary setup.
6. Tests: `php artisan test tests/Unit/Payroll/SalarySetupSheetTest.php`

## Permissions
* salary-setup.view: list and open set-ups of your schemes (amounts masked; "Show amounts" also needs employee-salary.reveal and is audited).
* salary-setup.manage: prepare on screen, apply and discard SCREEN set-ups.
* salary-setup.import: download the sheet, upload, apply and discard EXCEL set-ups.
Users see only set-ups of schemes allocated to them (schemes.all sees every scheme); out-of-scope pages are 404.

## Who can be set up
Active, in-payroll employees of the scheme who have NO approved salary version yet. An employee who already has a salary is an error row
("use Salary adjustments or the employee's Salary tab"), so this module can never overwrite an existing salary.

## On screen
Compensation > Salary setup > New set-up: scheme and effective date > Show employees > choose the structure and a reason, tick employees > Preview.
Choosing the structure adds a grid column per component that carries an amount, and a "taxable" column next to components that take a fixed taxable amount.
* A blank cell keeps the default (structure line default, else the component's default); type a value to replace it.
* The small box under each column heading with "Set" fills that column for the ticked, shown employees (empty clears it).
* A fixed component that has no amount anywhere may stay blank on screen: the review shows a note and the employee gets the component without an amount, to be set later
  on the Salary tab. (In Excel such a cell is still an error: the sheet is meant to carry every amount.)
* Only ticked employees are set up; typed values for unticked rows are ignored.

## Excel (one row per employee)
Import from Excel: choose scheme and date, download the sheet, fill it, upload with a reason.
* Columns: Employee No, Name (information only), Structure (drop-down of the scheme's active structures, pre-filled with the one you chose),
  then one column per pay component that carries an amount in any structure of the scheme (header = component code), each followed by a
  "CODE taxable" column when the component takes a fixed taxable amount.
* A blank amount cell uses the structure's default. A fixed component with no default must be filled. A variable component may stay blank.
* An amount in a column that is not in the row's structure is an error. Amounts: 0 or more, up to 2 decimals, commas allowed.
* Rows with Employee No but no Structure and no amounts are ignored (that employee is not being set up now).
* The sheet belongs to ONE scheme (an Info sheet says which). Download is audited (no amounts). Excel may drop leading zeros of an employee number:
  it is still matched when only one employee fits (with a note).
* A blank taxable cell uses the structure line's / component's default taxable amount, else none (the taxable part is then worked out from the component's
  percentage). A taxable value in a column that does not take one is an error. Taxable amounts are 0 or more, up to 2 decimals.
* Rate basis (monthly, daily, hourly) comes from the structure line, as when assigning a structure on the employee. Change it afterwards on the Salary tab if needed.

## Review, apply, discard
Both ways create a STAGED set-up: every row is checked (employee found, in the scheme, active, no salary yet, structure usable, amounts valid, no duplicates)
and shows the structure, each starting amount and each fixed taxable amount (masked until "Show amounts"). Nothing changes until you press Apply (typed APPLY).
* Only the valid rows are applied, all together; error rows are skipped (fix and prepare them again).
* If any employee got a salary, left payroll, or their structure changed (default amount, components) since the preview, NOTHING is applied.
* Each employee gets ONE immutable salary version effective on the set-up's date, through EmployeeSalaryService::assign(), so history, encryption,
  scheme scope, dependency checks and the existing audit entries are unchanged. The version id is stored on the row.
* A back-dated set-up shows a note (arrears belong to the pay run).
* Discard (staged only) changes nothing.
* There is no rollback: salary versions are immutable history and an employee needs a salary in force. Correct a mistake with Salary adjustments
  (New salary mode) or the employee's Salary tab.

## Amounts and audit
Staged rows are encrypted at rest and listed in config/reencrypt.php. No amounts are written to the audit log: it records who, which scheme, the date,
counts and the reason (staged, applied, discarded, template downloaded, amounts revealed).

## Not covered
* Changing the structure of an employee who already has a salary (use the employee's Salary tab).
* Loading default amounts INTO the structure itself (Compensation > Salary structures).
* A rate-basis column in the sheet or the grid.
