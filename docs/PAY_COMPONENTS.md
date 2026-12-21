# Pay components + formula engine (step 1)

## Install
1. Make sure PHP's **bcmath** extension is enabled (`php -m | findstr bcmath`; in php.ini: `extension=bcmath`).
2. Copy over the project. (Overwrites config/permissions.php, config/navigation.php and routes/web.php: they already contain the earlier modules.)
3. `php artisan migrate`
4. `php artisan db:seed --class=AccessControlSeeder`   (adds the pay-components.* permissions to Super Admin)
5. `php artisan optimize:clear`
6. Optional starter data: `php artisan db:seed --class=PayComponentSampleSeeder` (BASIC, TRANSPORT, OT_NORMAL, OT_DOUBLE, INCENTIVE, NO_PAY, LOAN; no statutory rates)
7. Payroll > Compensation > Pay components.

## Permissions
* pay-components.view      : list, details, test panel
* pay-components.manage    : create components, add versions, edit details, activate/deactivate (fixed / input / system types)
* pay-components.formulas  : needed to create or change formula and percentage components (also to change a component that is already formula-based)

## Rules
* Component code: letters/digits/underscore, unique, cannot be changed, cannot be a reserved word or system variable.
* Calculation versions are immutable. A change = a new version with a later effective date, a reason, and an audit entry.
* A formula is validated on save: syntax, unknown variables, inactive components, and circular references (the loop is named).
* A component that other active components use cannot be deactivated.
* All maths is exact decimal (bcmath); each component rounds its own result (nearest / up / down, 0-6 decimals) and later
  components use the rounded amount, as on the payslip.

## Formula language
Operators + - * / ( )  10% (= /100)  = <> < <= > >=  AND OR NOT. Functions: IF MIN MAX ROUND ROUNDUP ROUNDDOWN FLOOR CEIL ABS MOD.
Names are case-insensitive. Variables: component codes and the system variables listed in app/Payroll/SystemVariables.php.
Formulas are parsed by our own parser and evaluated in a sandbox: they can only read the variables you give them.

## Tests (engine)
tests/Unit/Payroll: DecimalTest, FormulaTest, ComponentCalculatorTest. Run with `php artisan test tests/Unit/Payroll`.

## Non Cash, Not Paid and fixed taxable amounts
Run `php artisan migrate` (2028_08_01_000000_add_taxable_amounts).

* **Type "Non Cash"**: calculated exactly like an earning (gross, net, EPF / MSPS / ETF, tax). Listed under its own heading in the pay
  run calculation. It needs a payslip group of type Non Cash. Type and Not Paid are independent.
* **Paid "Not Paid"** (for example a company vehicle): the amount is allocated but left out of gross, deductions, net pay and the
  EPF / MSPS / ETF bases. It counts only for tax, when "Taxable income" is ticked. Not allowed for "Supplied by another module".
* **Fixed taxable amount**: for taxable components whose amount is typed in (fixed, variable, entered each period). It replaces the
  taxable percentage. Empty = use the percentage. Where to enter it: component default (fixed only), salary structure, employee
  salary, pay inputs (screen and Excel "CODE TAXABLE" column), manual pay run lines, salary adjustments (screen and Excel "Taxable value").
  * Run `php artisan migrate` (2028_09_10_000000_add_taxable_basis_to_pay_component_versions). On the component form ("Taxable income" ticked, method
    fixed, variable or entered each period) a radio chooses **Percentage of the amount** (Tax treatment and Taxable percentage) or **Fixed taxable
    amount**. For a fixed component the second shows Tax treatment and Default taxable amount (required); choosing Percentage clears that default.
    For a variable or entered-each-period component there is no default: the taxable amount is typed with each employee's amount (salary, pay inputs)
    and the taxable percentage still applies where none is typed. The choice is stored on the version as `taxable_basis`; existing versions with a
    default taxable amount became "amount", all others "percentage". The pay run is unchanged: a typed taxable amount wins, otherwise the percentage.
  * The component / structure default is copied to the employee when assigned or added, like the amount.
  * One typed for a period wins over the salary's. It is used as typed.
  * The salary's taxable amount follows the line's rate basis and proration (a daily rate has a daily taxable amount).
