<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed taxable amounts (an alternative to the taxable percentage). Null = use the percentage.
 * Employee-level amounts are ENCRYPTED by the model casts (listed in config/reencrypt.php).
 * The "Non Cash" type and the "Not Paid" option need no schema change (pay_components.type, pay_component_versions.payment_timing).
 */
return new class extends Migration
{
    /** table => [new column => column it follows] */
    private const ENCRYPTED = [
        'employee_salary_lines' => ['taxable_amount' => 'amount'],
        'pay_inputs' => ['taxable_amount' => 'amount'],
        'pay_input_history' => ['old_taxable_amount' => 'new_amount', 'new_taxable_amount' => 'old_taxable_amount'],
        'salary_adjustment_lines' => ['old_taxable_amount' => 'new_amount', 'new_taxable_amount' => 'old_taxable_amount'],
        'pay_run_manual_lines' => ['taxable_amount' => 'amount'],
    ];

    public function up(): void
    {
        Schema::table('pay_component_versions', function (Blueprint $table) {
            $table->decimal('default_taxable_amount', 15, 2)->nullable()->after('default_amount');
        });
        Schema::table('salary_structure_lines', function (Blueprint $table) {
            $table->decimal('default_taxable_amount', 15, 2)->nullable()->after('default_amount');
        });
        foreach (self::ENCRYPTED as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns) {
                foreach ($columns as $column => $after) {
                    $table->text($column)->nullable()->after($after);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('pay_component_versions', fn (Blueprint $table) => $table->dropColumn('default_taxable_amount'));
        Schema::table('salary_structure_lines', fn (Blueprint $table) => $table->dropColumn('default_taxable_amount'));
        foreach (self::ENCRYPTED as $name => $columns) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(array_keys($columns)));
        }
    }
};
