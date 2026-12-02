<?php

use App\Payroll\CostCenterTree;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cost centers become a FLAT list (unique code) that is placed under the nodes of a separate GROUP tree.
 *   cost_centers            flat: code, name
 *   cost_center_nodes       the tree (level 1-2): name
 *   cost_center_placements  a cost center under a node (many per cost center)
 *   employee_cost_centers   now points at a placement (= the full path)
 *
 * Refuses to run when employees already have cost centers (the old ids mean something else). Rows of the old single tree are converted:
 * rows with sub-levels become groups, lowest-level rows become cost centers (same name = one cost center placed under each parent).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cost_center_nodes')) {
            return; // already restructured
        }
        if (Schema::hasTable('employee_cost_centers') && DB::table('employee_cost_centers')->exists()) {
            throw new RuntimeException('Employees already have cost centers assigned with the old structure. Clear them (or ask for a data conversion) before running this migration.');
        }

        $old = Schema::hasTable('cost_centers') && Schema::hasColumn('cost_centers', 'parent_id')
            ? DB::table('cost_centers')->get(['id', 'parent_id', 'level', 'code', 'name', 'is_active'])->map(fn ($r) => (array) $r)->all()
            : [];
        $split = CostCenterTree::splitLegacy($old, (int) config('costcenters.max_level', 3));

        Schema::dropIfExists('employee_cost_centers');
        Schema::dropIfExists('cost_centers');

        Schema::create('cost_centers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();                 // cannot change
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);          // never deleted, only deactivated
            $table->timestamps();
            $table->index('name', 'cc_name_idx');
        });

        Schema::create('cost_center_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('cost_center_nodes')->restrictOnDelete();
            $table->unsignedTinyInteger('level');                 // 1 or 2 (config/costcenters.php max_level - 1)
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['parent_id', 'name'], 'ccn_parent_name_idx');
        });

        Schema::create('cost_center_placements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('node_id')->constrained('cost_center_nodes')->restrictOnDelete();
            $table->foreignId('cost_center_id')->constrained('cost_centers')->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['node_id', 'cost_center_id'], 'ccp_node_cc_unique'); // a cost center sits once under a node
            $table->index('cost_center_id', 'ccp_cc_idx');
        });

        // Effective-dated, immutable: every change adds a row. The last saved row on or before a date is the one in force.
        Schema::create('employee_cost_centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('placement_id')->constrained('cost_center_placements')->restrictOnDelete();
            $table->foreignId('cost_center_id')->constrained('cost_centers')->restrictOnDelete();     // copied from the placement: totals per cost center
            $table->foreignId('node_id')->constrained('cost_center_nodes')->restrictOnDelete();       // copied from the placement: totals per group
            $table->date('effective_from');
            $table->string('path_label', 255);                    // snapshot of the full path when it was assigned
            $table->string('change_note', 500);

            $table->string('approval_status', 20)->default('approved')->index();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'effective_from'], 'ecc_emp_eff_idx');
            $table->index('placement_id', 'ecc_placement_idx');
            $table->index('cost_center_id', 'ecc_cc_idx');
            $table->index('node_id', 'ecc_node_idx');
        });

        $now = now();
        foreach ($split['groups'] as $g) { // ordered by level, so a parent always comes first
            DB::table('cost_center_nodes')->insert($g + ['created_at' => $now, 'updated_at' => $now]);
        }
        $ccIds = [];
        foreach ($split['cost_centers'] as $key => $c) {
            $ccIds[$key] = DB::table('cost_centers')->insertGetId($c + ['created_at' => $now, 'updated_at' => $now]);
        }
        foreach ($split['placements'] as $p) {
            DB::table('cost_center_placements')->insert([
                'node_id' => $p['group_id'], 'cost_center_id' => $ccIds[$p['cost_center_key']], 'is_active' => $p['is_active'], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Back to the old single tree (empty: the data is not converted back).
        Schema::dropIfExists('employee_cost_centers');
        Schema::dropIfExists('cost_center_placements');
        Schema::dropIfExists('cost_center_nodes');
        Schema::dropIfExists('cost_centers');

        Schema::create('cost_centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('cost_centers')->restrictOnDelete();
            $table->unsignedTinyInteger('level');
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['parent_id', 'name'], 'cc_parent_name_idx');
        });
        Schema::create('employee_cost_centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('cost_center_id')->constrained('cost_centers')->restrictOnDelete();
            $table->date('effective_from');
            $table->string('path_label', 255);
            $table->string('change_note', 500);
            $table->string('approval_status', 20)->default('approved')->index();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'effective_from'], 'ecc_emp_eff_idx');
            $table->index('cost_center_id', 'ecc_cc_idx');
        });
    }
};
