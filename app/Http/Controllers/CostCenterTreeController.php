<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use App\Models\CostCenterNode;
use App\Models\CostCenterPlacement;
use App\Payroll\CostCenterTree;
use App\Services\CostCenterService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The tree of groups, and the cost centers placed under them. Viewing needs cost-centers.view; changing also needs schemes.all (the tree is global). */
class CostCenterTreeController extends Controller
{
    public function __construct(private CostCenterService $service) {}

    public function index(): View
    {
        $nodes = $this->service->nodes();
        $costCenters = $this->service->costCenters();
        $placements = $this->service->placements();
        $counts = $this->service->currentCounts(true);

        $byNode = [];
        foreach ($placements as $p) {
            $byNode[$p['node_id']][] = $p + ['name' => $costCenters[$p['cost_center_id']]['name'], 'code' => $costCenters[$p['cost_center_id']]['code'], 'count' => $counts[$p['id']] ?? 0];
        }
        foreach ($byNode as &$list) {
            usort($list, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        }
        unset($list);

        return view('payroll.cost-centers.tree', [
            'flat' => CostCenterTree::flatten($nodes), 'nodes' => $nodes, 'byNode' => $byNode,
            'totals' => $this->service->nodeTotals($nodes, $placements, $counts),
            'costCenters' => collect($costCenters)->where('is_active', true)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'unassigned' => $this->service->unassignedCount(),
        ]);
    }

    public function storeNode(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:cost_center_nodes,id'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        return $this->attempt(function () use ($d, $request) {
            $n = $this->service->createNode($d['parent_id'] ?? null, $d['name'], $request->user());

            return "Group {$n->name} added.";
        });
    }

    public function updateNode(Request $request, CostCenterNode $node): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:100']]);

        return $this->attempt(function () use ($node, $d) {
            $this->service->renameNode($node, $d['name']);

            return 'Group renamed. Finished pay runs keep the names they were calculated with.';
        });
    }

    public function toggleNode(CostCenterNode $node): RedirectResponse
    {
        return $this->attempt(function () use ($node) {
            $this->service->toggleNode($node);

            return $node->fresh()->is_active ? 'Group activated.' : 'Group deactivated.';
        });
    }

    /** Place a cost center under a group. */
    public function storePlacement(Request $request, CostCenterNode $node): RedirectResponse
    {
        $d = $request->validate(['cost_center_id' => ['required', 'integer', 'exists:cost_centers,id']], ['cost_center_id.required' => 'Choose a cost center.']);

        return $this->attempt(function () use ($node, $d, $request) {
            $p = $this->service->place($node, CostCenter::findOrFail($d['cost_center_id']), $request->user());

            return 'Placed: '.$this->service->label($p->id).'.';
        });
    }

    public function togglePlacement(CostCenterPlacement $placement): RedirectResponse
    {
        return $this->attempt(function () use ($placement) {
            $this->service->togglePlacement($placement);

            return $placement->fresh()->is_active ? 'Placement restored.' : 'Placement removed. Employees keep their history; it can no longer be chosen.';
        });
    }

    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return back()->with('status', $action());
        } catch (ValidationException $e) {
            return back()->with('error', (string) collect($e->errors())->flatten()->first());
        }
    }
}
