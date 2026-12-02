<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use App\Payroll\CostCenterTree;
use App\Services\CostCenterService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The flat list of cost centers (unique code). Viewing needs cost-centers.view; changing also needs schemes.all (the list is global). */
class CostCenterController extends Controller
{
    public function __construct(private CostCenterService $service) {}

    public function index(): View
    {
        $nodes = $this->service->nodes();
        $costCenters = $this->service->costCenters();
        $placements = $this->service->placements();
        $counts = $this->service->currentCounts(true);

        // Where each cost center is placed, with the employees on each path.
        $paths = [];
        foreach ($placements as $p) {
            $paths[$p['cost_center_id']][] = [
                'label' => CostCenterTree::label($nodes, $p['node_id'], CostCenterService::sep()), 'count' => $counts[$p['id']] ?? 0, 'active' => $p['is_active'],
            ];
        }
        foreach ($paths as &$list) {
            usort($list, fn ($a, $b) => strnatcasecmp($a['label'], $b['label']));
        }
        unset($list);

        $sorted = collect($costCenters)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return view('payroll.cost-centers.index', [
            'costCenters' => $sorted, 'totals' => $this->service->costCenterTotals($placements, $counts), 'paths' => $paths,
            'unassigned' => $this->service->unassignedCount(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{0,29}$/', 'unique:cost_centers,code'],
            'name' => ['required', 'string', 'max:100'],
        ], ['code.regex' => 'Use letters, digits, dash and underscore (up to 30).']);

        $cc = $this->service->createCostCenter($d['code'], $d['name'], $request->user());

        return back()->with('status', "Cost center {$cc->code} added. Place it under a group in the Cost center tree.");
    }

    public function update(Request $request, CostCenter $costCenter): RedirectResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:100']]);

        return $this->attempt(function () use ($costCenter, $d) {
            $this->service->renameCostCenter($costCenter, $d['name']);

            return 'Cost center renamed. Finished pay runs keep the names they were calculated with.';
        });
    }

    public function toggle(CostCenter $costCenter): RedirectResponse
    {
        return $this->attempt(function () use ($costCenter) {
            $this->service->toggleCostCenter($costCenter);

            return $costCenter->fresh()->is_active ? 'Cost center activated.' : 'Cost center deactivated.';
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
