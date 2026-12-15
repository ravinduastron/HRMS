# Pending pay periods, "open next" on close

## Install
1. Copy over the project. OVERWRITES: app/Models/PayPeriod.php, app/Services/PayPeriodService.php (this already contains the reopen guard from
   package 4, so you can skip that manual edit), app/Http/Controllers/PayPeriodController.php, routes/pay_periods.php,
   resources/views/payroll/periods/index.blade.php. No migration (the status column already fits "pending").
2. Manual edits:

### config/permissions.php, group 'Pay periods'
    'pay-periods.open' => 'Open a pending pay period (also lets you open the next period when closing one)',

### app/Services/PayInputService.php, in picker()
Replace
    $periods = $scheme ? PayPeriod::where('scheme_id', $scheme->id)->orderByDesc('period_start')->orderByDesc('cycle_no')->limit(60)->get() : collect();
with
    $periods = $scheme ? PayPeriod::where('scheme_id', $scheme->id)->where('status', '!=', 'pending')->orderByDesc('period_start')->orderByDesc('cycle_no')->limit(60)->get() : collect();
(The same picker feeds pay inputs, Excel import, history, expense claims and pay run create, so pending periods vanish from all of them.)

### app/Services/PayRunService.php, in create(), right after the "locked" check
    if ($p->status === 'pending') {
        throw ValidationException::withMessages(['period' => 'This pay period is pending. Open it first (Pay periods).']);
    }

3. `php artisan db:seed --class=AccessControlSeeder`, `php artisan optimize:clear`, `php artisan route:clear`. Give roles pay-periods.open.

## Behaviour
* Generate creates every period as **Pending**. Refresh updates or removes Pending and Open periods; Closed and Locked never change.
* **Open** (per row, needs pay-periods.open): Pending to Open. Any pending period can be opened, in any order.
* Pay inputs, import, history, expense claims and pay runs do not list pending periods; changes to one are refused (assertOpen needs Open).
* **Close**: the confirmation shows "Also open the next period" (ticked) only when the user has pay-periods.open AND the next period of the scheme
  (next cycle, or first cycle of the next month, even in the next tax year) has been generated and is still Pending. Ticked = it is opened in the same transaction
  as the close. Without the permission the box is not shown and is ignored if posted. If the next period is not generated or not pending, nothing else happens.
* Existing periods keep their status (open ones stay open). Audit: pay_period.opened (with a flag when it was opened by a close).
