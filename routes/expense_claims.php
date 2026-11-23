<?php

use App\Http\Controllers\ExpenseClaimController;
use Illuminate\Support\Facades\Route;

/*
 | Loaded by AppServiceProvider inside the same middleware as routes/web.php (web, auth, EnforceAccountPolicy).
 | Expense claims. The scheme scope limits what each user sees (out-of-scope periods are 404).
 */
Route::prefix('payroll/expense-claims')->group(function () {
    Route::get('/', [ExpenseClaimController::class, 'index'])->middleware('can:expense-claims.view')->name('expense-claims.index');
    Route::post('pay', [ExpenseClaimController::class, 'pay'])->middleware('can:expense-claims.pay')->name('expense-claims.pay');
});
