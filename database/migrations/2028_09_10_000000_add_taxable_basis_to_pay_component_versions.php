<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How the taxable part of a taxable component is worked out: 'percentage' (the taxable percentage) or 'amount' (a fixed taxable amount:
 * a default one for fixed components, one typed with each employee's amount for variable and entered-each-period components).
 * It is what the "Percentage / Fixed taxable amount" radio on the component form stores. The pay run itself still uses a typed taxable amount
 * when there is one and the percentage otherwise. Existing versions with a default taxable amount become 'amount'; everything else 'percentage'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pay_component_versions', function (Blueprint $table) {
            $table->string('taxable_basis', 10)->default('percentage')->after('taxable_percentage'); // percentage | amount
        });

        DB::table('pay_component_versions')->whereNotNull('default_taxable_amount')->update(['taxable_basis' => 'amount']);
    }

    public function down(): void
    {
        Schema::table('pay_component_versions', fn (Blueprint $table) => $table->dropColumn('taxable_basis'));
    }
};
