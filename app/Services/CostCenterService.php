<?php

namespace App\Services;

use App\Models\CostCenter;
use App\Models\CostCenterNode;
use App\Models\CostCenterPlacement;
use App\Models\Employee;
use App\Models\EmployeeCostCenter;
use App\Models\Scopes\SchemeScope;
use App\Models\User;
use App\Payroll\CostCenterTree;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * All cost center rules live here.
 *  - COST CENTERS are a flat list with a unique code.
 *  - The TREE is made of group nodes (global). A cost center is PLACED under a node; the same cost center can be placed under many nodes.
 *  - An employee has ONE placement (the full path) from an effective date, kept as immutable rows.
 * A pay run uses missing() / assertAllAssigned() to refuse employees without one, and snapshots() to store the path in the run.
 */
class CostCenterService
{
    /** Levels of a full path: the group levels plus the cost center on the end. */
    public static function maxLevel(): int
    {
        return (int) config('costcenters.max_level', 3);
    }

    public static function sep(): string
    {
        return (string) config('costcenters.separator', ' > ');
    }

    public static function levelName(int $level): string
    {
        return (string) config("costcenters.levels.{$level}", "Level {$level}");
    }

    /* ------------------------------ loading ------------------------------ */

    /** @return array<int, array> every cost center keyed by id (see CostCenterTree) */
    public function costCenters(): array
    {
        return CostCenter::query()->get(['id', 'code', 'name', 'is_active'])->mapWithKeys(fn ($c) => [$c->id => [
            'id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'is_active' => (bool) $c->is_active,
        ]])->all();
    }

    /** @return array<int, array> every group node keyed by id */
    public function nodes(): array
    {
        return CostCenterNode::query()->get(['id', 'parent_id', 'level', 'name', 'is_active'])->mapWithKeys(fn ($n) => [$n->id => [
            'id' => (int) $n->id, 'parent_id' => $n->parent_id === null ? null : (int) $n->parent_id, 'level' => (int) $n->level,
            'name' => $n->name, 'is_active' => (bool) $n->is_active,
        ]])->all();
    }

    /** @return array<int, array> every placement keyed by id */
    public function placements(): array
    {
        return CostCenterPlacement::query()->get(['id', 'node_id', 'cost_center_id', 'is_active'])->mapWithKeys(fn ($p) => [$p->id => [
            'id' => (int) $p->id, 'node_id' => (int) $p->node_id, 'cost_center_id' => (int) $p->cost_center_id, 'is_active' => (bool) $p->is_active,
        ]])->all();
    }

    /** Full path of a placement id, e.g. "1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen". */
    public function label(int $placementId, ?array $nodes = null, ?array $costCenters = null, ?array $placements = null): string
    {
        $placements ??= $this->placements();
        $p = $placements[$placementId] ?? throw ValidationException::withMessages(['placement_id' => 'Cost center not found.']);

        return CostCenterTree::placementLabel($nodes ?? $this->nodes(), $costCenters ?? $this->costCenters(), $p, self::sep());
    }

    /** Placements an employee can be given, as combobox options: value = placement id, label = full path. */
    public function placementOptions(?array $nodes = null, ?array $costCenters = null, ?array $placements = null): Collection
    {
        $nodes ??= $this->nodes();
        $costCenters ??= $this->costCenters();

        return collect($placements ?? $this->placements())->filter(fn ($p) => CostCenterTree::isUsable($nodes, $costCenters, $p))
            ->map(fn ($p) => ['value' => $p['id'], 'label' => CostCenterTree::placementLabel($nodes, $costCenters, $p, self::sep())])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /* ------------------------------ counts ------------------------------ */

    /**
     * Employees whose LATEST assignment is each placement (future-dated ones included), per placement id.
     * $visibleOnly limits the count to employees the signed-in user may see; integrity checks use the global count.
     *
     * @return array<int, int>
     */
    public function currentCounts(bool $visibleOnly = false): array
    {
        $q = DB::table('employee_cost_centers as e')->selectRaw('e.placement_id, count(*) as total')
            ->whereRaw('e.id = (select x.id from employee_cost_centers x where x.employee_id = e.employee_id order by x.effective_from desc, x.id desc limit 1)');
        if ($visibleOnly && SchemeScope::restricts()) {
            $q->whereIn('e.employee_id', Employee::query()->select('id'));
        }

        return $q->groupBy('e.placement_id')->pluck('total', 'placement_id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<int, array{direct: int, total: int}> per group: employees directly on it, and on it plus everything below it */
    public function nodeTotals(array $nodes, array $placements, array $counts): array
    {
        return CostCenterTree::rollup($nodes, $placements, $counts);
    }

    /** @return array<int, array{total: int, places: int}> per cost center, wherever it is placed */
    public function costCenterTotals(array $placements, array $counts): array
    {
        return CostCenterTree::byCostCenter($placements, $counts);
    }

    /** The assignment in force on $date for each employee id (employees without one are absent). Callers pass only ids the user may see. */
    public function inForce(array $employeeIds, ?Carbon $date = null): Collection
    {
        $d = ($date ?? today())->toDateString();
        $out = collect();
        foreach (array_chunk(array_values(array_unique($employeeIds)), 1000) as $ids) {
            EmployeeCostCenter::withoutGlobalScopes()->whereIn('employee_id', $ids)->whereDate('effective_from', '<=', $d)
                ->orderByDesc('effective_from')->orderByDesc('id')->get()->unique('employee_id')
                ->each(fn ($r) => $out->put($r->employee_id, $r));
        }

        return $out;
    }

    /** Payroll-active employees (that the user may see) with no cost center in force on $date. */
    public function unassignedCount(?Carbon $date = null): int
    {
        $assigned = EmployeeCostCenter::withoutGlobalScopes()->whereDate('effective_from', '<=', ($date ?? today())->toDateString())->distinct()->pluck('employee_id');

        return Employee::query()->payrollEligible()->whereNotIn('id', $assigned)->count();
    }

    /* ------------------------------ the cost centers (flat list) ------------------------------ */

    public function createCostCenter(string $code, string $name, User $by): CostCenter
    {
        $code = strtoupper(trim($code));
        $name = trim($name);

        return DB::transaction(function () use ($code, $name) {
            $this->assertCostCenterNameFree($name, null);
            if (CostCenter::where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'This code is already used.']);
            }

            $cc = new CostCenter;
            $cc->forceFill(['code' => $code, 'name' => $name, 'is_active' => true])->save(); // Auditable logs it

            return $cc;
        });
    }

    public function renameCostCenter(CostCenter $cc, string $name): void
    {
        $name = trim($name);
        $this->assertCostCenterNameFree($name, $cc->id);
        $cc->update(['name' => $name]); // Auditable records old and new
    }

    public function toggleCostCenter(CostCenter $cc): void
    {
        DB::transaction(function () use ($cc) {
            $cc = CostCenter::whereKey($cc->id)->lockForUpdate()->firstOrFail();

            if ($cc->is_active && $cc->placements()->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['status' => "{$cc->name} is still placed in the tree. Remove its placements first (Cost center tree)."]);
            }
            $cc->update(['is_active' => ! $cc->is_active]);
        });
    }

    private function assertCostCenterNameFree(string $name, ?int $ignoreId): void
    {
        $exists = CostCenter::whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => 'A cost center with that name already exists.']);
        }
    }

    /* ------------------------------ the tree (group nodes) ------------------------------ */

    public function createNode(?int $parentId, string $name, User $by): CostCenterNode
    {
        $name = trim($name);

        return DB::transaction(function () use ($parentId, $name) {
            $parent = $parentId ? CostCenterNode::whereKey($parentId)->lockForUpdate()->firstOrFail() : null;

            $problem = CostCenterTree::groupProblem($parent ? ['level' => (int) $parent->level, 'is_active' => (bool) $parent->is_active] : null, self::maxLevel());
            if ($problem) {
                throw ValidationException::withMessages(['parent_id' => $problem]);
            }
            $this->assertNodeNameFree($parent?->id, $name, null);

            $node = new CostCenterNode;
            $node->forceFill(['parent_id' => $parent?->id, 'level' => $parent ? $parent->level + 1 : 1, 'name' => $name, 'is_active' => true])->save();

            return $node;
        });
    }

    public function renameNode(CostCenterNode $node, string $name): void
    {
        $name = trim($name);
        $this->assertNodeNameFree($node->parent_id, $name, $node->id);
        $node->update(['name' => $name]);
    }

    public function toggleNode(CostCenterNode $node): void
    {
        DB::transaction(function () use ($node) {
            $node = CostCenterNode::whereKey($node->id)->lockForUpdate()->firstOrFail();

            if ($node->is_active) {
                if ($node->children()->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['status' => "{$node->name} still has active sub-groups. Deactivate those first."]);
                }
                if ($node->placements()->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['status' => "{$node->name} still has cost centers placed under it. Remove those first."]);
                }
            } elseif ($node->parent_id && ! CostCenterNode::whereKey($node->parent_id)->value('is_active')) {
                throw ValidationException::withMessages(['status' => 'The parent group is inactive. Activate it first.']);
            }
            $node->update(['is_active' => ! $node->is_active]);
        });
    }

    private function assertNodeNameFree(?int $parentId, string $name, ?int $ignoreId): void
    {
        $exists = CostCenterNode::where('parent_id', $parentId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => 'This level already has a group with that name.']);
        }
    }

    /* ------------------------------ placing a cost center under a node ------------------------------ */

    /** Puts the cost center under the node (a removed placement is switched back on). Same cost center under many nodes is fine; twice under one node is not. */
    public function place(CostCenterNode $node, CostCenter $cc, User $by): CostCenterPlacement
    {
        return DB::transaction(function () use ($node, $cc) {
            $node = CostCenterNode::whereKey($node->id)->lockForUpdate()->firstOrFail();
            $cc = CostCenter::whereKey($cc->id)->lockForUpdate()->firstOrFail();

            $problem = CostCenterTree::placementProblem(
                ['level' => (int) $node->level, 'is_active' => (bool) $node->is_active],
                ['is_active' => (bool) $cc->is_active],
                self::maxLevel(),
            );
            if ($problem) {
                throw ValidationException::withMessages(['cost_center_id' => $problem]);
            }

            $existing = CostCenterPlacement::where('node_id', $node->id)->where('cost_center_id', $cc->id)->first();
            if ($existing?->is_active) {
                throw ValidationException::withMessages(['cost_center_id' => "{$cc->name} is already placed under {$node->name}."]);
            }
            if ($existing) {
                $existing->update(['is_active' => true]);

                return $existing;
            }

            $p = new CostCenterPlacement;
            $p->forceFill(['node_id' => $node->id, 'cost_center_id' => $cc->id, 'is_active' => true])->save();

            return $p;
        });
    }

    /** Remove (deactivate) or bring back a placement. Refused while employees are on it. History and finished pay runs keep the path. */
    public function togglePlacement(CostCenterPlacement $placement): void
    {
        DB::transaction(function () use ($placement) {
            $p = CostCenterPlacement::whereKey($placement->id)->lockForUpdate()->firstOrFail();
            $label = $this->label($p->id);

            if ($p->is_active) {
                if (($this->currentCounts()[$p->id] ?? 0) > 0) {
                    throw ValidationException::withMessages(['status' => "Employees are assigned to {$label}. Move them to another cost center first."]);
                }
            } else {
                if (! $p->node()->value('is_active') || ! $p->costCenter()->value('is_active')) {
                    throw ValidationException::withMessages(['status' => 'The group or the cost center is inactive. Activate it first.']);
                }
            }
            $p->update(['is_active' => ! $p->is_active]);
        });
    }

    /* ------------------------------ assigning ------------------------------ */

    private function assertAssignable(CostCenterPlacement $p): void
    {
        if (! CostCenterTree::isUsable($this->nodes(), $this->costCenters(), ['id' => $p->id, 'node_id' => $p->node_id, 'cost_center_id' => $p->cost_center_id, 'is_active' => (bool) $p->is_active])) {
            throw ValidationException::withMessages(['placement_id' => 'This cost center is inactive.']);
        }
    }

    public function assign(Employee $employee, CostCenterPlacement $placement, Carbon $date, string $note, User $by): EmployeeCostCenter
    {
        $r = $this->assignMany([$employee->id], $placement, $date, $note, $by, single: true);

        return $r['rows'][0] ?? throw ValidationException::withMessages(['placement_id' => 'The employee is already on that cost center on that date.']);
    }

    /**
     * Gives the employees ONE new assignment each (the placement = the full path). Employees already on that placement on that date are left alone
     * (counted as unchanged), inactive employees are skipped. All or nothing. One audit entry for the batch (one per employee when $single).
     *
     * @return array{assigned: int, unchanged: int, skipped: int, rows: EmployeeCostCenter[]}
     */
    public function assignMany(array $employeeIds, CostCenterPlacement $placement, Carbon $date, string $note, User $by, bool $single = false): array
    {
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['change_note' => 'Give a reason for the change.']);
        }
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        if (! $ids) {
            throw ValidationException::withMessages(['employee_ids' => 'Choose at least one employee.']);
        }
        $date = $date->copy()->startOfDay();

        return DB::transaction(function () use ($ids, $placement, $date, $note, $by, $single) {
            $p = CostCenterPlacement::whereKey($placement->id)->lockForUpdate()->firstOrFail();
            $this->assertAssignable($p);
            $label = $this->label($p->id);

            $employees = Employee::query()->whereIn('id', $ids)->get(); // the scheme scope applies
            if ($employees->count() !== count($ids)) {
                throw ValidationException::withMessages(['employee_ids' => 'An employee was not found, or is not in your schemes.']);
            }
            Employee::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');

            $now = $this->inForce($ids, $date);
            $assigned = $unchanged = $skipped = 0;
            $rows = [];
            foreach ($employees as $e) {
                if (! $e->is_active) {
                    $skipped++;
                    continue;
                }
                if ((int) (($now[$e->id] ?? null)?->placement_id) === (int) $p->id) {
                    $unchanged++;
                    continue;
                }
                $row = new EmployeeCostCenter;
                $row->forceFill([
                    'employee_id' => $e->id, 'placement_id' => $p->id, 'cost_center_id' => $p->cost_center_id, 'node_id' => $p->node_id,
                    'effective_from' => $date->toDateString(), 'path_label' => mb_substr($label, 0, 255),
                    'change_note' => mb_substr($note, 0, 500), 'approval_status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), // approval engine hooks in here later
                    'created_by' => $by->id, 'created_by_name' => $by->name,
                ])->save();
                $rows[] = $row;
                $assigned++;

                if ($single) {
                    Audit::log('employee.cost_center_assigned', $e, "Cost center {$label} from ".$date->format('d M Y'),
                        old: ['cost_center' => ($now[$e->id] ?? null)?->path_label], new: ['cost_center' => $label], context: ['effective_from' => $date->toDateString(), 'reason' => $note]);
                }
            }
            if (! $single && $assigned > 0) {
                Audit::log('cost_center.bulk_assigned', $p, "{$assigned} employee(s) assigned to {$label} from ".$date->format('d M Y'),
                    context: ['assigned' => $assigned, 'unchanged' => $unchanged, 'skipped_inactive' => $skipped, 'effective_from' => $date->toDateString(), 'reason' => $note, 'employee_ids' => array_slice(array_map(fn ($r) => $r->employee_id, $rows), 0, 200)]);
            }

            return ['assigned' => $assigned, 'unchanged' => $unchanged, 'skipped' => $skipped, 'rows' => $rows];
        });
    }

    /* ------------------------------ for the pay run ------------------------------ */

    /** Employees (of the given ids) with no cost center in force on $date. Use the PERIOD END date, like the salary lookup. */
    public function missing(array $employeeIds, Carbon $date): Collection
    {
        $have = $this->inForce($employeeIds, $date);

        return Employee::withoutGlobalScopes()->whereIn('id', $employeeIds)->orderBy('employee_no')->get()->reject(fn ($e) => $have->has($e->id))->values();
    }

    /** employee id => snapshot (CostCenterTree::snapshot) or null when none is in force. The run stores this, so later changes never rewrite it. */
    public function snapshots(array $employeeIds, Carbon $date): array
    {
        $nodes = $this->nodes();
        $costCenters = $this->costCenters();
        $placements = $this->placements();
        $have = $this->inForce($employeeIds, $date);
        $out = [];
        foreach ($employeeIds as $id) {
            $row = $have->get($id);
            $out[$id] = $row ? CostCenterTree::snapshot($nodes, $costCenters, $placements[(int) $row->placement_id], self::maxLevel(), self::sep()) : null;
        }

        return $out;
    }

    /** Pay run rule: refuses to go on while any employee has no cost center. Returns the snapshots to store. */
    public function assertAllAssigned(array $employeeIds, Carbon $date): array
    {
        $missing = $this->missing($employeeIds, $date);
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['cost_center' => $missing->count().' employee(s) have no cost center on '.$date->format('d M Y').' ('
                .$missing->take(10)->pluck('employee_no')->implode(', ').($missing->count() > 10 ? ', ...' : '').'). Assign one under Payroll > Cost centers.']);
        }

        return $this->snapshots($employeeIds, $date);
    }
}
