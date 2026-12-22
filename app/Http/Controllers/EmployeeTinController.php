<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The employee's Tax Identification Number. MiHCM does not send it, so it is kept by hand and the sync never overwrites it. */
class EmployeeTinController extends Controller
{
    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $data = $request->validate([
            'tin_no' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-]+$/'],
        ], ['tin_no.regex' => 'The TIN may contain only letters, numbers and hyphens.']);

        $new = ($t = trim((string) ($data['tin_no'] ?? ''))) === '' ? null : strtoupper($t);
        $old = $employee->tin_no;

        if ($old === $new) {
            return back()->with('status', 'The TIN was not changed.');
        }

        $employee->forceFill(['tin_no' => $new])->save();

        // Same pattern as status / fund changes: a readable entry for the audit log and the employee's Change history.
        // The TIN value itself is masked (Employee::$auditHidden), the entry only records that it changed.
        $what = $new === null ? 'TIN removed' : ($old === null ? 'TIN added' : 'TIN changed');
        Audit::log('employee.tin_changed', $employee, $what, ['tin_no' => $old], ['tin_no' => $new]);

        return back()->with('status', $new === null ? 'TIN removed.' : ($old === null ? 'TIN added.' : 'TIN updated.'));
    }
}
