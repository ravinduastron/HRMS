<?php

namespace App\Providers;

use App\Http\Middleware\EnforceAccountPolicy;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Scheme pay settings and employee pay rules; statutory; loans; hire purchases; pay periods; pay inputs; company; salary adjustments (same middleware as routes/web.php)
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/pay_settings.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/statutory.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/loans.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/hire_purchases.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/pay_periods.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/pay_inputs.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/company.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/salary_adjustments.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/salary_setup.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/cost_centers.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/expense_claims.php'));
        Route::middleware(['web', 'auth', EnforceAccountPolicy::class])->group(base_path('routes/pay_runs.php'));
    }
}
