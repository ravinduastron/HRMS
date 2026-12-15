<?php

use App\Http\Controllers\PayRunController;
use App\Http\Controllers\PayRunLifecycleController;
use Illuminate\Support\Facades\Route;

/*
 | Loaded by AppServiceProvider inside the same middleware as routes/web.php (web, auth, EnforceAccountPolicy).
 | Pay runs. The scheme scope limits what each user sees (out-of-scope runs are 404). Literal paths come before /{run}.
 */
Route::prefix('payroll/runs')->group(function () {
    Route::get('/', [PayRunController::class, 'index'])->middleware('can:pay-runs.view')->name('pay-runs.index');
    Route::get('create', [PayRunController::class, 'create'])->middleware('can:pay-runs.create')->name('pay-runs.create');
    Route::post('/', [PayRunController::class, 'store'])->middleware('can:pay-runs.create')->name('pay-runs.store');

    Route::get('{run}', [PayRunController::class, 'show'])->middleware('can:pay-runs.view')->whereNumber('run')->name('pay-runs.show');
    Route::get('{run}/register', [PayRunController::class, 'register'])->middleware('can:pay-runs.amounts')->whereNumber('run')->name('pay-runs.register');
    Route::get('{run}/register/export', [PayRunController::class, 'registerExport'])->middleware(['can:pay-runs.amounts', 'can:pay-runs.export'])->whereNumber('run')->name('pay-runs.register.export');
    Route::get('{run}/variance', [PayRunController::class, 'variance'])->middleware('can:pay-runs.amounts')->whereNumber('run')->name('pay-runs.variance');
    Route::post('{run}/calculate', [PayRunController::class, 'calculate'])->middleware('can:pay-runs.calculate')->whereNumber('run')->name('pay-runs.calculate');
    Route::post('{run}/review', [PayRunLifecycleController::class, 'review'])->middleware('can:pay-runs.review')->whereNumber('run')->name('pay-runs.review');
    Route::post('{run}/approve', [PayRunLifecycleController::class, 'approve'])->middleware('can:pay-runs.approve')->whereNumber('run')->name('pay-runs.approve');
    Route::post('{run}/lock', [PayRunLifecycleController::class, 'lock'])->middleware('can:pay-runs.lock')->whereNumber('run')->name('pay-runs.lock');
    Route::post('{run}/cancel', [PayRunController::class, 'cancel'])->middleware('can:pay-runs.cancel')->whereNumber('run')->name('pay-runs.cancel');
    Route::patch('{run}/account', [PayRunController::class, 'account'])->middleware('can:pay-runs.create')->whereNumber('run')->name('pay-runs.account');

    Route::get('{run}/add', [PayRunController::class, 'add'])->middleware('can:pay-runs.create')->whereNumber('run')->name('pay-runs.add');
    Route::post('{run}/add', [PayRunController::class, 'addStore'])->middleware('can:pay-runs.create')->whereNumber('run')->name('pay-runs.add.store');

    Route::get('{run}/entry', [PayRunController::class, 'entry'])->middleware('can:pay-runs.manual')->whereNumber('run')->name('pay-runs.entry');
    Route::post('{run}/entry', [PayRunController::class, 'entrySave'])->middleware('can:pay-runs.manual')->whereNumber('run')->name('pay-runs.entry.save');

    Route::get('{run}/employees/{runEmployee}', [PayRunController::class, 'employee'])->middleware('can:pay-runs.view')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee');
    Route::delete('{run}/employees/{runEmployee}', [PayRunController::class, 'destroyEmployee'])->middleware('can:pay-runs.create')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee.destroy');
    Route::put('{run}/employees/{runEmployee}/basis', [PayRunController::class, 'basis'])->middleware('can:pay-runs.manual')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee.basis');
    Route::put('{run}/employees/{runEmployee}/variables', [PayRunController::class, 'variables'])->middleware('can:pay-runs.manual')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee.variables');
    Route::post('{run}/employees/{runEmployee}/lines', [PayRunController::class, 'addLine'])->middleware('can:pay-runs.manual')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee.lines.store');
    Route::delete('{run}/employees/{runEmployee}/lines/{line}', [PayRunController::class, 'removeLine'])->middleware('can:pay-runs.manual')->whereNumber(['run', 'runEmployee', 'line'])->name('pay-runs.employee.lines.destroy');
    Route::post('{run}/employees/{runEmployee}/hold', [PayRunController::class, 'hold'])->middleware('can:pay-runs.hold')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee.hold');
    Route::post('{run}/employees/{runEmployee}/release', [PayRunController::class, 'release'])->middleware('can:pay-runs.hold')->whereNumber(['run', 'runEmployee'])->name('pay-runs.employee.release');
});
