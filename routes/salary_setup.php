<?php

use App\Http\Controllers\SalarySetupController;
use Illuminate\Support\Facades\Route;

/*
 | Loaded by AppServiceProvider inside the same middleware as routes/web.php (web, auth, EnforceAccountPolicy).
 | Bulk initial salary set-up (assign a structure and starting amounts to employees who have no salary yet). Literal paths come before /{batch}.
 | The scheme scope limits what each user sees (out-of-scope = 404). Apply and discard check the permission in the controller:
 | Excel set-ups need import, screen ones need manage.
 */
Route::prefix('compensation/setup')->group(function () {
    Route::get('/', [SalarySetupController::class, 'index'])->middleware('can:salary-setup.view')->name('salary-setup.index');
    Route::get('new', [SalarySetupController::class, 'create'])->middleware('can:salary-setup.manage')->name('salary-setup.create');
    Route::post('new', [SalarySetupController::class, 'store'])->middleware('can:salary-setup.manage')->name('salary-setup.store');

    Route::get('import', [SalarySetupController::class, 'importIndex'])->middleware('can:salary-setup.import')->name('salary-setup.import.index');
    Route::get('import/template', [SalarySetupController::class, 'template'])->middleware('can:salary-setup.import')->name('salary-setup.import.template');
    Route::post('import', [SalarySetupController::class, 'upload'])->middleware('can:salary-setup.import')->name('salary-setup.import.upload');

    Route::get('{batch}', [SalarySetupController::class, 'show'])->middleware('can:salary-setup.view')->whereNumber('batch')->name('salary-setup.show');
    Route::get('{batch}/reveal', [SalarySetupController::class, 'reveal'])->middleware(['can:salary-setup.view', 'can:employee-salary.reveal'])->whereNumber('batch')->name('salary-setup.reveal');
    Route::post('{batch}/apply', [SalarySetupController::class, 'apply'])->whereNumber('batch')->name('salary-setup.apply');
    Route::post('{batch}/discard', [SalarySetupController::class, 'discard'])->whereNumber('batch')->name('salary-setup.discard');
});
