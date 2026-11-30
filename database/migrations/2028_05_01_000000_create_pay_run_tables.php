<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pay_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheme_id')->constrained('schemes')->restrictOnDelete();
            $table->foreignId('pay_period_id')->constrained('pay_periods')->restrictOnDelete();
            $table->foreignId('company_bank_account_id')->nullable()->constrained('company_bank_accounts')->restrictOnDelete(); // paying account, changeable until lock
            $table->string('scope', 10);                              // all | selected (how the employees were chosen)
            $table->string('status', 12)->index();                    // draft | calculated | reviewed | approved | locked | cancelled
            $table->string('note', 500)->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->string('calculated_by_name')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reviewed_by_name')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->string('approved_by_name')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->string('locked_by_name')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by_name')->nullable();
            $table->string('cancelled_reason', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
            $table->index(['pay_period_id', 'status'], 'pay_run_period_status_idx');
        });

        Schema::create('pay_run_employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_run_id')->constrained('pay_runs')->restrictOnDelete();
            $table->foreignId('pay_period_id')->constrained('pay_periods')->restrictOnDelete(); // copied from the run so the database can enforce "one live run per employee and period"
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->boolean('is_live')->default(true);                // false once the run is cancelled
            $table->unsignedTinyInteger('live_key')->nullable()->virtualAs('IF(is_live = 1, 1, NULL)');
            $table->decimal('days_to_pay', 6, 2)->nullable();         // entered by hand; empty = default (employed days of the period) for monthly lines
            $table->decimal('hours_to_pay', 7, 2)->nullable();        // entered by hand; needed for hourly lines
            $table->boolean('on_hold')->default(false);               // payment hold only: the employee is still calculated
            $table->text('results')->nullable();                      // ENCRYPTED (calculation package)
            $table->text('net_pay')->nullable();                      // ENCRYPTED (calculation package)
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->timestamps();

            $table->unique(['pay_run_id', 'employee_id'], 'pay_run_emp_run_unique');
            $table->unique(['pay_period_id', 'employee_id', 'live_key'], 'pay_run_emp_live_unique');
        });

        Schema::create('pay_run_manual_vars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_run_id')->constrained('pay_runs')->restrictOnDelete();
            $table->foreignId('pay_run_employee_id')->constrained('pay_run_employees')->restrictOnDelete();
            $table->string('name', 30);                               // a system variable name, e.g. LWP_DAYS
            $table->decimal('value', 10, 4);
            $table->timestamps();
            $table->unique(['pay_run_employee_id', 'name'], 'pay_run_var_emp_name_unique');
        });

        Schema::create('pay_run_manual_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_run_id')->constrained('pay_runs')->restrictOnDelete();
            $table->foreignId('pay_run_employee_id')->constrained('pay_run_employees')->restrictOnDelete();
            $table->foreignId('pay_component_id')->constrained('pay_components')->restrictOnDelete();
            $table->text('amount');                                   // ENCRYPTED, always positive: the component's type decides add or subtract
            $table->string('reason', 255);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
        });

        // Payment hold history. Immutable. No foreign key to pay_run_employees, so removing an employee from a run never loses it.
        Schema::create('pay_run_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_run_id')->constrained('pay_runs')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('action', 8);                              // hold | release
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['pay_run_id', 'employee_id'], 'pay_run_hold_run_emp_idx');
        });
    }

    public function down(): void
    {
        foreach (['pay_run_holds', 'pay_run_manual_lines', 'pay_run_manual_vars', 'pay_run_employees', 'pay_runs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
