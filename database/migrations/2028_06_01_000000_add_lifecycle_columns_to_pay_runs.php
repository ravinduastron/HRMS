<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pay_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('reviewed_by')->nullable()->after('reviewed_at');
            $table->json('account_snapshot')->nullable()->after('company_bank_account_id'); // paying account as it was when the run was locked (no account number)
            $table->unsignedInteger('recorded_loan_installments')->default(0);
            $table->unsignedInteger('recorded_hp_installments')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('pay_runs', function (Blueprint $table) {
            $table->dropColumn(['reviewed_by', 'account_snapshot', 'recorded_loan_installments', 'recorded_hp_installments']);
        });
    }
};
