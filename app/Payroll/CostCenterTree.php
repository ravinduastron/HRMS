<?php

namespace App\Payroll;

/**
 * Cost center rules. Plain arrays in, plain arrays out: no database, no framework.
 *
 * Three things:
 *  - COST CENTER   flat list, unique code: ['id', 'code', 'name', 'is_active']          e.g. "Detailmen & Salesmen"
 *  - GROUP NODE    the tree:               ['id', 'parent_id', 'level', 'name', 'is_active'], keyed by id   e.g. "1-Field Force" > "PHARMA - CAT1"
 *  - PLACEMENT     a cost center allocated to a group node: ['id', 'node_id', 'cost_center_id', 'is_active']
 *
 * A full path is the group nodes plus the cost center on the end: "1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen".
 * The whole path has at most $maxLevel levels, so the groups have at most $maxLevel - 1 levels. An employee is assigned to ONE placement
 * (the full path); the same cost center can be placed under many nodes, so totals can be taken per placement, per node or per cost center.
 */
final class CostCenterTree
{
    /** Deepest level of a group node: the cost center itself is the last level of the path. */
    public static function groupMaxLevel(int $maxLevel): int
    {
        return max(1, $maxLevel - 1);
    }

    /** @return array<int, array> the group nodes from the top level down to $id */
    public static function path(array $nodes, int $id): array
    {
        $out = [];
        $seen = [];
        $cur = $id;
        while ($cur !== null) {
            if (! isset($nodes[$cur])) {
                throw new FormulaException('Cost center group not found.');
            }
            if (isset($seen[$cur])) {
                throw new FormulaException('The cost center tree contains a loop.');
            }
            $seen[$cur] = true;
            array_unshift($out, $nodes[$cur]);
            $p = $nodes[$cur]['parent_id'];
            $cur = $p === null ? null : (int) $p;
        }

        return $out;
    }

    /** "1-Field Force > PHARMA - CAT1" (groups only). */
    public static function label(array $nodes, int $id, string $sep = ' > '): string
    {
        return implode($sep, array_map(fn ($n) => $n['name'], self::path($nodes, $id)));
    }

    /** "1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen" (the full path an employee is assigned to). */
    public static function placementLabel(array $nodes, array $costCenters, array $placement, string $sep = ' > '): string
    {
        $cc = $costCenters[(int) $placement['cost_center_id']] ?? throw new FormulaException('Cost center not found.');

        return self::label($nodes, (int) $placement['node_id'], $sep).$sep.$cc['name'];
    }

    /** @return array<int, array> */
    public static function children(array $nodes, int $id, bool $activeOnly = false): array
    {
        return array_values(array_filter($nodes, fn ($n) => $n['parent_id'] !== null && (int) $n['parent_id'] === $id && (! $activeOnly || $n['is_active'])));
    }

    /** @return int[] $id and the ids of every group below it */
    public static function descendantIds(array $nodes, int $id): array
    {
        $out = [$id];
        $seen = [$id => true];
        for ($i = 0; $i < count($out); $i++) {
            foreach ($nodes as $n) {
                if ($n['parent_id'] !== null && (int) $n['parent_id'] === $out[$i] && ! isset($seen[$n['id']])) {
                    $seen[$n['id']] = true;
                    $out[] = (int) $n['id'];
                }
            }
        }

        return $out;
    }

    /** Error text when a group cannot be added under $parent (null parent = a new top-level group). Null = allowed. */
    public static function groupProblem(?array $parent, int $maxLevel): ?string
    {
        if ($parent === null) {
            return null;
        }
        if (! $parent['is_active']) {
            return 'The parent group is inactive.';
        }
        $deepest = self::groupMaxLevel($maxLevel);

        return $parent['level'] + 1 > $deepest
            ? "Groups can have at most {$deepest} level(s): the cost center is the last of the {$maxLevel} levels of a path."
            : null;
    }

    /** Error text when $cc cannot be placed under $node. Null = allowed. */
    public static function placementProblem(array $node, array $cc, int $maxLevel): ?string
    {
        if (! $node['is_active']) {
            return 'That group is inactive.';
        }
        if (! $cc['is_active']) {
            return 'That cost center is inactive.';
        }

        return $node['level'] > self::groupMaxLevel($maxLevel) ? "A path can have at most {$maxLevel} levels." : null;
    }

    /** A placement can be chosen for an employee: it, its cost center and every group above it are active. */
    public static function isUsable(array $nodes, array $costCenters, array $placement): bool
    {
        $cc = $costCenters[(int) $placement['cost_center_id']] ?? null;
        if (! $placement['is_active'] || ! $cc || ! $cc['is_active']) {
            return false;
        }
        try {
            foreach (self::path($nodes, (int) $placement['node_id']) as $n) {
                if (! $n['is_active']) {
                    return false;
                }
            }
        } catch (FormulaException) {
            return false;
        }

        return true;
    }

    /**
     * What a pay run stores for an employee: the placement, the cost center, the full path and one entry per GROUP level
     * (levels not used are null). Group by groups[1], groups[2], then the cost center code for the roll-ups.
     *
     * @return array{placement_id: int, cost_center_id: int, cost_center_code: string, cost_center_name: string, node_id: int, path: string, groups: array<int, ?array{id: int, name: string}>}
     */
    public static function snapshot(array $nodes, array $costCenters, array $placement, int $maxLevel = 3, string $sep = ' > '): array
    {
        $cc = $costCenters[(int) $placement['cost_center_id']] ?? throw new FormulaException('Cost center not found.');
        $groups = array_fill(1, self::groupMaxLevel($maxLevel), null);
        foreach (self::path($nodes, (int) $placement['node_id']) as $i => $n) {
            if ($i + 1 <= count($groups)) {
                $groups[$i + 1] = ['id' => (int) $n['id'], 'name' => $n['name']];
            }
        }

        return [
            'placement_id' => (int) $placement['id'], 'cost_center_id' => (int) $cc['id'], 'cost_center_code' => $cc['code'], 'cost_center_name' => $cc['name'],
            'node_id' => (int) $placement['node_id'], 'path' => self::placementLabel($nodes, $costCenters, $placement, $sep), 'groups' => $groups,
        ];
    }

    /**
     * Employee counts. $counts = employees per placement id.
     * Per group: 'direct' = employees on cost centers placed exactly on this group, 'total' = this group and everything below it.
     * Nobody is counted twice: an employee sits on one placement, which sits on one group.
     *
     * @return array<int, array{direct: int, total: int}>
     */
    public static function rollup(array $nodes, array $placements, array $counts): array
    {
        $direct = [];
        foreach ($placements as $p) {
            $direct[(int) $p['node_id']] = ($direct[(int) $p['node_id']] ?? 0) + ($counts[(int) $p['id']] ?? 0);
        }
        $out = [];
        foreach ($nodes as $id => $n) {
            $total = 0;
            foreach (self::descendantIds($nodes, (int) $id) as $d) {
                $total += $direct[$d] ?? 0;
            }
            $out[(int) $id] = ['direct' => $direct[(int) $id] ?? 0, 'total' => $total];
        }

        return $out;
    }

    /**
     * Per cost center, wherever it is placed: 'total' employees and 'places' = how many active placements it has.
     *
     * @return array<int, array{total: int, places: int}>
     */
    public static function byCostCenter(array $placements, array $counts): array
    {
        $out = [];
        foreach ($placements as $p) {
            $id = (int) $p['cost_center_id'];
            $out[$id] ??= ['total' => 0, 'places' => 0];
            $out[$id]['total'] += $counts[(int) $p['id']] ?? 0;
            $out[$id]['places'] += $p['is_active'] ? 1 : 0;
        }

        return $out;
    }

    /** @return array<int, array{node: array, depth: int}> depth-first, siblings by name (natural order), ready to print as an indented tree */
    public static function flatten(array $nodes): array
    {
        $byParent = [];
        foreach ($nodes as $n) {
            $byParent[$n['parent_id'] === null ? 0 : (int) $n['parent_id']][] = $n;
        }
        foreach ($byParent as &$list) {
            usort($list, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        }
        unset($list);

        $out = [];
        $seen = [];
        $walk = function (int $parent, int $depth) use (&$walk, &$out, &$seen, $byParent) {
            foreach ($byParent[$parent] ?? [] as $n) {
                if (isset($seen[$n['id']])) {
                    continue;
                }
                $seen[$n['id']] = true;
                $out[] = ['node' => $n, 'depth' => $depth];
                $walk((int) $n['id'], $depth + 1);
            }
        };
        $walk(0, 0);

        return $out;
    }

    /**
     * Converts the OLD single tree (rows: id, parent_id, level, code, name, is_active) into the new shape, for the migration:
     *  - a row with sub-levels becomes a group (keeps its id),
     *  - a lowest-level row (with a parent) becomes a cost center keeping its code, placed under its parent. Rows with the same name
     *    (e.g. "Office" under Packing and under Production) become ONE cost center placed twice (the first code wins),
     *  - a lowest-level row at the top level has no parent to be placed under, so it becomes a group.
     * Rows that cannot be represented within $maxLevel are returned in 'skipped'.
     *
     * @return array{groups: array<int, array>, cost_centers: array<string, array>, placements: array<int, array>, skipped: int[]}
     */
    public static function splitLegacy(array $rows, int $maxLevel = 3): array
    {
        $deepest = self::groupMaxLevel($maxLevel);
        usort($rows, fn ($a, $b) => [(int) $a['level'], (int) $a['id']] <=> [(int) $b['level'], (int) $b['id']]);

        $byId = [];
        $hasChild = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
            if ($r['parent_id'] !== null) {
                $hasChild[(int) $r['parent_id']] = true;
            }
        }

        $groups = [];
        $costCenters = [];
        $placements = [];
        $skipped = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $parent = $r['parent_id'] === null ? null : (int) $r['parent_id'];
            $isLeaf = ! isset($hasChild[$id]);
            $active = (bool) $r['is_active'];

            if ($isLeaf && $parent !== null) {
                if (! isset($groups[$parent])) {
                    $skipped[] = $id;
                    continue;
                }
                $key = mb_strtolower(trim($r['name']));
                $costCenters[$key] ??= ['code' => $r['code'], 'name' => $r['name'], 'is_active' => false];
                $costCenters[$key]['is_active'] = $costCenters[$key]['is_active'] || $active;
                $placements[$parent.'|'.$key] ??= ['group_id' => $parent, 'cost_center_key' => $key, 'is_active' => $active];
                continue;
            }
            if ((int) $r['level'] > $deepest || ($parent !== null && ! isset($groups[$parent]))) {
                $skipped[] = $id;
                continue;
            }
            $groups[$id] = ['id' => $id, 'parent_id' => $parent, 'level' => (int) $r['level'], 'name' => $r['name'], 'is_active' => $active];
        }

        return ['groups' => $groups, 'cost_centers' => $costCenters, 'placements' => array_values($placements), 'skipped' => $skipped];
    }
}
