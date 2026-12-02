<?php

namespace Tests\Unit\Payroll;

use App\Payroll\CostCenterTree;
use App\Payroll\FormulaException;
use PHPUnit\Framework\TestCase;

/**
 * Fixture taken from the real example:
 *   1-Field Force > PHARMA - CAT1 / PHARMA - CAT2 > Detailmen & Salesmen
 *   2-Field Force > NUTRITION > Detailmen & Salesmen
 *   Distribution > FGS > Accting,Clerical,Sec / Oth Plant Labor & Wh
 *   General Admin > FINANCE > Accting,Clerical,Sec / Other Payroll
 *   Engineering > Engineering - Admin            (a cost center placed directly under a level-1 group)
 */
class CostCenterTreeTest extends TestCase
{
    private function nodes(): array
    {
        $n = fn ($id, $p, $l, $name, $active = true) => [$id => ['id' => $id, 'parent_id' => $p, 'level' => $l, 'name' => $name, 'is_active' => $active]];

        return $n(1, null, 1, '1-Field Force') + $n(2, 1, 2, 'PHARMA - CAT1') + $n(3, 1, 2, 'PHARMA - CAT2')
            + $n(4, null, 1, '2-Field Force') + $n(5, 4, 2, 'NUTRITION')
            + $n(6, null, 1, 'Distribution') + $n(7, 6, 2, 'FGS')
            + $n(8, null, 1, 'General Admin') + $n(9, 8, 2, 'FINANCE')
            + $n(10, null, 1, 'Engineering');
    }

    private function costCenters(): array
    {
        $c = fn ($id, $code, $name, $active = true) => [$id => ['id' => $id, 'code' => $code, 'name' => $name, 'is_active' => $active]];

        return $c(1, 'DET-SAL', 'Detailmen & Salesmen') + $c(2, 'ACC-CLE', 'Accting,Clerical,Sec') + $c(3, 'OPL-WH', 'Oth Plant Labor & Wh')
            + $c(4, 'OTH-PAY', 'Other Payroll') + $c(5, 'ENG-ADM', 'Engineering - Admin');
    }

    /** id, node, cost center */
    private function placements(): array
    {
        $p = fn ($id, $node, $cc, $active = true) => [$id => ['id' => $id, 'node_id' => $node, 'cost_center_id' => $cc, 'is_active' => $active]];

        return $p(1, 2, 1) + $p(2, 3, 1) + $p(3, 5, 1)            // Detailmen & Salesmen under CAT1, CAT2, NUTRITION
            + $p(4, 7, 2) + $p(5, 7, 3)                           // FGS: Accting, Oth Plant Labor
            + $p(6, 9, 2) + $p(7, 9, 4)                           // FINANCE: Accting, Other Payroll
            + $p(8, 10, 5);                                       // Engineering > Engineering - Admin
    }

    public function test_labels(): void
    {
        $this->assertSame('1-Field Force > PHARMA - CAT1', CostCenterTree::label($this->nodes(), 2));
        $this->assertSame('1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen', CostCenterTree::placementLabel($this->nodes(), $this->costCenters(), $this->placements()[1]));
        $this->assertSame('Engineering > Engineering - Admin', CostCenterTree::placementLabel($this->nodes(), $this->costCenters(), $this->placements()[8]));
    }

    public function test_same_cost_center_has_different_paths(): void
    {
        $labels = array_map(fn ($p) => CostCenterTree::placementLabel($this->nodes(), $this->costCenters(), $p), array_filter($this->placements(), fn ($p) => $p['cost_center_id'] === 1));
        $this->assertSame([
            '1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen', '1-Field Force > PHARMA - CAT2 > Detailmen & Salesmen', '2-Field Force > NUTRITION > Detailmen & Salesmen',
        ], array_values($labels));
    }

    public function test_totals_per_placement_per_cost_center_and_rolled_up(): void
    {
        // employees per placement: D&S under CAT1 = 40, CAT2 = 10, NUTRITION = 5; FGS Accting = 3; FINANCE Accting = 4, Other Payroll = 2; Eng Admin = 7
        $counts = [1 => 40, 2 => 10, 3 => 5, 4 => 3, 6 => 4, 7 => 2, 8 => 7];

        $byCc = CostCenterTree::byCostCenter($this->placements(), $counts);
        $this->assertSame(55, $byCc[1]['total']);   // Detailmen & Salesmen, wherever it sits
        $this->assertSame(3, $byCc[1]['places']);
        $this->assertSame(7, $byCc[2]['total']);    // Accting,Clerical,Sec: FGS 3 + FINANCE 4
        $this->assertSame(2, $byCc[2]['places']);

        $roll = CostCenterTree::rollup($this->nodes(), $this->placements(), $counts);
        $this->assertSame(['direct' => 40, 'total' => 40], $roll[2]);   // 1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen
        $this->assertSame(['direct' => 0, 'total' => 50], $roll[1]);    // 1-Field Force and everything below
        $this->assertSame(['direct' => 7, 'total' => 7], $roll[10]);    // Engineering (cost center directly under a level-1 group)
        $this->assertSame(['direct' => 0, 'total' => 3], $roll[6]);     // Distribution
        $this->assertSame(['direct' => 6, 'total' => 6], $roll[9]);     // FINANCE

        // nobody counted twice: the top-level totals add up to everybody
        $top = array_sum(array_map(fn ($id) => $roll[$id]['total'], [1, 4, 6, 8, 10]));
        $this->assertSame(array_sum($counts), $top);
    }

    public function test_a_group_can_have_cost_centers_and_sub_groups(): void
    {
        $nodes = $this->nodes();
        $placements = $this->placements() + [9 => ['id' => 9, 'node_id' => 1, 'cost_center_id' => 5, 'is_active' => true]]; // a cost center directly under 1-Field Force too
        $roll = CostCenterTree::rollup($nodes, $placements, [9 => 2, 1 => 40]);
        $this->assertSame(['direct' => 2, 'total' => 42], $roll[1]);
    }

    public function test_group_depth_is_one_less_than_the_path_depth(): void
    {
        $this->assertSame(2, CostCenterTree::groupMaxLevel(3));
        $this->assertNull(CostCenterTree::groupProblem(null, 3));
        $this->assertNull(CostCenterTree::groupProblem(['level' => 1, 'is_active' => true], 3));
        $this->assertNotNull(CostCenterTree::groupProblem(['level' => 2, 'is_active' => true], 3));   // a level-3 group would leave no room for the cost center
        $this->assertNotNull(CostCenterTree::groupProblem(['level' => 1, 'is_active' => false], 3));
    }

    public function test_placement_rules(): void
    {
        $active = ['level' => 2, 'is_active' => true];
        $this->assertNull(CostCenterTree::placementProblem($active, ['is_active' => true], 3));
        $this->assertNotNull(CostCenterTree::placementProblem(['level' => 2, 'is_active' => false], ['is_active' => true], 3));
        $this->assertNotNull(CostCenterTree::placementProblem($active, ['is_active' => false], 3));
    }

    public function test_usable_needs_active_placement_cost_center_and_every_group_above(): void
    {
        $n = $this->nodes();
        $c = $this->costCenters();
        $p = $this->placements();
        $this->assertTrue(CostCenterTree::isUsable($n, $c, $p[1]));

        $n[1]['is_active'] = false;                                   // a group above
        $this->assertFalse(CostCenterTree::isUsable($n, $c, $p[1]));
        $this->assertTrue(CostCenterTree::isUsable($n, $c, $p[3]));   // under another top group

        $c[5]['is_active'] = false;
        $this->assertFalse(CostCenterTree::isUsable($n, $c, $p[8]));

        $p[4]['is_active'] = false;
        $this->assertFalse(CostCenterTree::isUsable($this->nodes(), $this->costCenters(), $p[4]));
    }

    public function test_snapshot_keeps_group_levels_and_the_cost_center(): void
    {
        $s = CostCenterTree::snapshot($this->nodes(), $this->costCenters(), $this->placements()[2]);
        $this->assertSame(2, $s['placement_id']);
        $this->assertSame(1, $s['cost_center_id']);
        $this->assertSame('DET-SAL', $s['cost_center_code']);
        $this->assertSame('1-Field Force > PHARMA - CAT2 > Detailmen & Salesmen', $s['path']);
        $this->assertSame('1-Field Force', $s['groups'][1]['name']);
        $this->assertSame('PHARMA - CAT2', $s['groups'][2]['name']);

        $e = CostCenterTree::snapshot($this->nodes(), $this->costCenters(), $this->placements()[8]);   // cost center directly under a level-1 group
        $this->assertSame('Engineering', $e['groups'][1]['name']);
        $this->assertNull($e['groups'][2]);
        $this->assertSame('Engineering > Engineering - Admin', $e['path']);
    }

    public function test_descendants_include_self(): void
    {
        $this->assertEqualsCanonicalizing([1, 2, 3], CostCenterTree::descendantIds($this->nodes(), 1));
        $this->assertSame([10], CostCenterTree::descendantIds($this->nodes(), 10));
    }

    public function test_flatten_is_depth_first_in_natural_name_order(): void
    {
        $names = array_map(fn ($f) => str_repeat('-', $f['depth']).$f['node']['name'], CostCenterTree::flatten($this->nodes()));
        $this->assertSame(['1-Field Force', '-PHARMA - CAT1', '-PHARMA - CAT2', '2-Field Force', '-NUTRITION', 'Distribution', '-FGS', 'Engineering', 'General Admin', '-FINANCE'], $names);
    }

    public function test_loop_is_detected(): void
    {
        $this->expectException(FormulaException::class);
        $nodes = [1 => ['id' => 1, 'parent_id' => 2, 'level' => 1, 'name' => 'A', 'is_active' => true], 2 => ['id' => 2, 'parent_id' => 1, 'level' => 2, 'name' => 'B', 'is_active' => true]];
        CostCenterTree::path($nodes, 1);
    }

    /** The migration converts the OLD single tree: parents with sub-levels become groups, lowest rows become cost centers (same name = one cost center). */
    public function test_legacy_tree_is_split_into_groups_cost_centers_and_placements(): void
    {
        $r = fn ($id, $p, $l, $code, $name, $active = true) => ['id' => $id, 'parent_id' => $p, 'level' => $l, 'code' => $code, 'name' => $name, 'is_active' => $active];
        $old = [
            $r(1, null, 1, 'MFG', 'Manufacturing'), $r(2, 1, 2, 'MFG-PACK', 'Packing'), $r(3, 2, 3, 'PACK-OFF', 'Office'), $r(4, 2, 3, 'PACK-FLR', 'Floor'),
            $r(5, 1, 2, 'MFG-PROD', 'Production'), $r(6, 5, 3, 'PROD-OFF', 'Office'), $r(7, 5, 3, 'PROD-FLR', 'Floor'),
            $r(8, null, 1, 'FIN', 'Finance'), $r(9, 8, 2, 'FIN-ACC', 'Accounting'), $r(10, null, 1, 'ENG', 'Engineering'),
        ];
        $s = CostCenterTree::splitLegacy($old);

        $this->assertEqualsCanonicalizing([1, 2, 5, 8, 10], array_keys($s['groups']));   // Engineering is a lone level-1 row: a group
        $this->assertSame(1, $s['groups'][2]['parent_id']);
        $this->assertEqualsCanonicalizing(['office', 'floor', 'accounting'], array_keys($s['cost_centers']));
        $this->assertSame('PACK-OFF', $s['cost_centers']['office']['code']);       // the first code wins
        $this->assertCount(5, $s['placements']);                                   // Office/Floor under Packing and Production, Accounting under Finance
        $this->assertSame([], $s['skipped']);
    }
}
