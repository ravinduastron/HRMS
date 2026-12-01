<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pay_runs', function (Blueprint $table) {
            // Totals, grouped problems and the rates / tax table versions used by the last calculation. Holds amounts, so it is hidden from the audit log.
            $table->json('calc_summary')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('pay_runs', function (Blueprint $table) {
            $table->dropColumn('calc_summary');
        });
    }
};
