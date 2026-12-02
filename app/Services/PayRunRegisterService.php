<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PayRun;
use App\Models\PayRunEmployee;

/** Loads the calculated results of a run for the register and the variance screen. Employees with errors have no net pay and are left out (and counted). */
class PayRunRegisterService
{
    /** @return array{items: array, excluded: int} items in the shape PayRunRegister expects */
    public function items(PayRun $run): array
    {
        [$rows, $employees] = $this->load($run);
        $items = [];
        $excluded = 0;
        foreach ($rows as $row) {
            if ($row->results === null || $row->errors) {
                $excluded++;
                continue;
            }
            $e = $employees[$row->employee_id];
            $items[] = ['no' => $e->employee_no, 'name' => $e->display_name ?? $e->full_name ?? $e->employee_no, 'dept' => $e->department ?? '', 'hold' => (bool) $row->on_hold, 'results' => $row->results];
        }
        usort($items, fn ($a, $b) => strcmp($a['no'], $b['no']));

        return ['items' => $items, 'excluded' => $excluded];
    }

    /**
     * Net pay against the previous run, one entry per employee. $filter: all | flagged | new. Flagged first, then by size of the change.
     *
     * @return array{entries: array, excluded: int}
     */
    public function variance(PayRun $run, string $filter = 'all', string $q = ''): array
    {
        [$rows, $employees] = $this->load($run);
        $entries = [];
        $excluded = 0;
        $q = mb_strtolower(trim($q));
        foreach ($rows as $row) {
            if ($row->results === null || $row->errors) {
                $excluded++;
                continue;
            }
            $e = $employees[$row->employee_id];
            $name = $e->display_name ?? $e->full_name ?? $e->employee_no;
            if ($q !== '' && ! str_contains(mb_strtolower($e->employee_no.' '.$name), $q)) {
                continue;
            }
            $v = $row->results['variance'] ?? null;
            $kind = $v === null ? 'new' : ($v['flagged'] ? 'flagged' : 'ok');
            if (($filter === 'flagged' && $kind !== 'flagged') || ($filter === 'new' && $kind !== 'new')) {
                continue;
            }
            $entries[] = ['row_id' => $row->id, 'no' => $e->employee_no, 'name' => $name, 'dept' => $e->department ?? '', 'kind' => $kind, 'v' => $v, 'net' => $row->results['net'], 'hold' => (bool) $row->on_hold];
        }
        usort($entries, fn ($a, $b) => [$a['kind'] === 'flagged' ? 0 : 1, -abs((float) ($a['v']['pct'] ?? 1e9)), $a['no']] <=> [$b['kind'] === 'flagged' ? 0 : 1, -abs((float) ($b['v']['pct'] ?? 1e9)), $b['no']]);

        return ['entries' => $entries, 'excluded' => $excluded];
    }

    private function load(PayRun $run): array
    {
        $rows = PayRunEmployee::where('pay_run_id', $run->id)->get(); // the scheme scope applies
        $employees = Employee::withoutGlobalScopes()->whereIn('id', $rows->pluck('employee_id'))->get(['id', 'employee_no', 'display_name', 'full_name', 'department'])->keyBy('id');

        return [$rows, $employees];
    }
}
