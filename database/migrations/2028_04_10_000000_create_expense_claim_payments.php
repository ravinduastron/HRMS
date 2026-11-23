<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "expense_claim" (13 characters) does not fit the old string(10) column
        Schema::table('pay_component_versions', function (Blueprint $table) {
            $table->string('payment_timing', 20)->default('regular')->change();
        });

        // One row = one employee's expense claim of one pay period marked as paid. The amounts are a snapshot taken when it was marked.
        Schema::create('expense_claim_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_period_id')->constrained('pay_periods')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->text('total');                                       // ENCRYPTED
            $table->text('lines');                                       // ENCRYPTED json: [{id, code, name, amount}]
            $table->date('paid_on');
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->string('paid_by_name')->nullable();

            $table->string('approval_status', 20)->default('approved')->index(); // auto-approved until the approval engine is built
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['pay_period_id', 'employee_id'], 'exp_claim_period_emp_unique');
            $table->index('employee_id', 'exp_claim_emp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_claim_payments');
        // payment_timing stays wider: narrowing it could cut stored values
    }
};
