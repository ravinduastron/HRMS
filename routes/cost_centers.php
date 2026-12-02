<?php

use App\Http\Controllers\CostCenterAssignmentController;
use App\Http\Controllers\CostCenterController;
use App\Http\Controllers\CostCenterTreeController;
use Illuminate\Support\Facades\Route;

/*
 | Loaded by AppServiceProvider inside the same middleware as routes/web.php (web, auth, EnforceAccountPolicy).
 | Cost centers are a flat list; the tree (groups) and the placements are global, so changing them also needs schemes.all.
 | Assigning follows the scheme restrictions.
 */
Route::prefix('payroll/cost-centers')->group(function () {
    $manage = ['can:cost-centers.manage', 'can:schemes.all'];

    // The flat list of cost centers
    Route::get('/', [CostCenterController::class, 'index'])->middleware('can:cost-centers.view')->name('cost-centers.index');
    Route::post('/', [CostCenterController::class, 'store'])->middleware($manage)->name('cost-centers.store');

    // The tree of groups, and the cost centers placed under them
    Route::get('tree', [CostCenterTreeController::class, 'index'])->middleware('can:cost-centers.view')->name('cost-centers.tree');
    Route::post('nodes', [CostCenterTreeController::class, 'storeNode'])->middleware($manage)->name('cost-centers.nodes.store');
    Route::put('nodes/{node}', [CostCenterTreeController::class, 'updateNode'])->middleware($manage)->whereNumber('node')->name('cost-centers.nodes.update');
    Route::patch('nodes/{node}/status', [CostCenterTreeController::class, 'toggleNode'])->middleware($manage)->whereNumber('node')->name('cost-centers.nodes.toggle');
    Route::post('nodes/{node}/placements', [CostCenterTreeController::class, 'storePlacement'])->middleware($manage)->whereNumber('node')->name('cost-centers.placements.store');
    Route::patch('placements/{placement}/status', [CostCenterTreeController::class, 'togglePlacement'])->middleware($manage)->whereNumber('placement')->name('cost-centers.placements.toggle');

    // Assigning to employees (by full path)
    Route::get('assign', [CostCenterAssignmentController::class, 'index'])->middleware('can:cost-centers.assign')->name('cost-centers.assign');
    Route::post('assign', [CostCenterAssignmentController::class, 'store'])->middleware('can:cost-centers.assign')->name('cost-centers.assign.store');
    Route::post('employees/{employee}', [CostCenterAssignmentController::class, 'storeForEmployee'])->middleware('can:cost-centers.assign')->name('cost-centers.employee.store');

    Route::put('{costCenter}', [CostCenterController::class, 'update'])->middleware($manage)->whereNumber('costCenter')->name('cost-centers.update');
    Route::patch('{costCenter}/status', [CostCenterController::class, 'toggle'])->middleware($manage)->whereNumber('costCenter')->name('cost-centers.toggle');
});
