<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Package 2 stored the run totals as plain JSON. They are payroll amounts, so the column becomes text holding an ENCRYPTED value.
 * Existing summaries are plain and cannot be read as encrypted, so they are cleared: recalculate the runs (results of employees were already encrypted).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pay_runs')->update(['calc_summary' => null]);
        Schema::table('pay_runs', function (Blueprint $table) {
            $table->longText('calc_summary')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('pay_runs')->update(['calc_summary' => null]);
        Schema::table('pay_runs', function (Blueprint $table) {
            $table->json('calc_summary')->nullable()->change();
        });
    }
};
