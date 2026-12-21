<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeSalaryVersion;
use App\Models\PayComponent;
use App\Models\SalarySetupBatch;
use App\Models\SalarySetupRow;
use App\Models\SalaryStructure;
use App\Models\Scheme;
use App\Models\User;
use App\Payroll\Decimal;
use App\Payroll\SalaryAdjustment;
use App\Payroll\SalarySetupSheet;
use App\Support\Audit;
use App\Support\Xlsx\XlsxReader;
use App\Support\Xlsx\XlsxWriter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Bulk initial salary set-up for the employees of ONE scheme: assigns a salary structure and the starting amounts of its components.
 * Rows are staged and checked first; nothing changes until the batch is applied. Applying creates ONE immutable salary version per employee
 * through EmployeeSalaryService::assign(), so history, encryption, scheme scope and audit stay as they are.
 * Only employees who have NO salary yet are set up here (changes to an existing salary belong to Salary adjustments or the employee's Salary tab).
 * No amounts are written to the audit log (they are in the encrypted rows).
 */
class SalarySetupService
{
    public const MAX_ROWS = 5000;

    public function __construct(private EmployeeSalaryService $salary) {}

    /** Employees of the scheme who may be set up: active, in payroll and without any approved salary version yet. */
    public function eligibleEmployees(Scheme $scheme): Collection
    {
        $has = EmployeeSalaryVersion::withoutGlobalScopes()->where('approval_status', 'approved')->select('employee_id');

        return Employee::query()->payrollEligible()->where('scheme_id', $scheme->id)->whereNotIn('id', $has)->orderBy('employee_no')->get();
    }

    /** Active structures of the scheme (the scheme scope applies). */
    public function structures(Scheme $scheme): Collection
    {
        return SalaryStructure::with('lines.component.versions')->where('scheme_id', $scheme->id)->where('is_active', true)->orderBy('name')->get();
    }

    /* ------------------------------ staging ------------------------------ */

    /**
     * @param  array<int, array{row?: ?int, employee_no: string, structure: string, amounts?: array<string, string>, taxables?: array<string, string>}>  $entries  amounts / taxables: component code => raw text (blank = structure default)
     * @param  bool  $allowBlank  screen entry: a fixed component with no amount anywhere may stay blank (a warning) instead of being an error
     */
    public function stage(Scheme $scheme, Carbon $date, string $reason, string $source, ?string $fileName, array $entries, User $by, bool $allowBlank = false, array $notes = []): SalarySetupBatch
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the set-up.']);
        }
        if (! $entries) {
            throw ValidationException::withMessages(['rows' => 'There is nothing to set up.']);
        }
        if (count($entries) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['rows' => 'More than '.self::MAX_ROWS.' rows. Split it into smaller set-ups.']);
        }
        $date = $date->copy()->startOfDay();
        $ctx = $this->context($scheme, $entries);

        $seen = [];
        $rows = [];
        foreach (array_values($entries) as $i => $e) {
            [$data, $errors, $warnings] = $this->validateEntry($e, $ctx, $scheme, $allowBlank, $seen);
            $rows[] = [$e['row'] ?? ($i + 1), $data, $errors, $warnings];
        }
        if ($date->lt(today())) {
            $notes[] = 'The effective date is in the past (back-dated). Arrears are not worked out here: they belong to the pay run.';
        }

        return DB::transaction(function () use ($scheme, $date, $reason, $source, $fileName, $rows, $notes, $by) {
            $valid = $errors = 0;
            $batch = SalarySetupBatch::create([
                'scheme_id' => $scheme->id, 'effective_from' => $date->toDateString(), 'reason' => mb_substr($reason, 0, 500), 'source' => $source,
                'file_name' => $fileName ? mb_substr($fileName, 0, 255) : null, 'status' => 'staged',
                'notes' => $notes ? implode("\n", $notes) : null, 'created_by' => $by->id, 'created_by_name' => $by->name,
            ]);
            foreach ($rows as [$no, $data, $errs, $warns]) {
                $status = $errs ? 'error' : 'valid';
                $status === 'valid' ? $valid++ : $errors++;
                SalarySetupRow::create(['salary_setup_batch_id' => $batch->id, 'row_no' => $no, 'data' => $data, 'errors' => $errs ?: null, 'warnings' => $warns ?: null, 'status' => $status]);
            }
            $batch->update(['total_rows' => $valid + $errors, 'valid_rows' => $valid, 'error_rows' => $errors]);
            Audit::log('salary_setup.staged', $batch, "Salary set-up #{$batch->id} prepared for {$scheme->name}: {$valid} valid, {$errors} with errors",
                context: ['batch_id' => $batch->id, 'scheme_id' => $scheme->id, 'effective_from' => $date->toDateString(), 'source' => $source, 'reason' => $reason]);

            return $batch;
        });
    }

    /** Reads an uploaded sheet and stages it. The sheet belongs to ONE scheme (an "Info" sheet inside says which). */
    public function stageFile(string $path, string $fileName, Scheme $scheme, Carbon $date, string $reason, User $by): SalarySetupBatch
    {
        try {
            $names = XlsxReader::sheetNames($path);
            $info = collect($names)->first(fn ($n) => strcasecmp($n, 'Info') === 0);
            $sheet = collect($names)->first(fn ($n) => strcasecmp($n, 'Salary setup') === 0);
            if (! $info || ! $sheet) {
                throw ValidationException::withMessages(['file' => 'This is not a salary set-up template (the "Salary setup" and "Info" sheets are missing). Download the template again.']);
            }
            $infoRows = XlsxReader::read($path, $info);
            $rows = XlsxReader::read($path, $sheet);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $fileScheme = null;
        foreach ($infoRows as $r) {
            if (strtolower(trim($r[1] ?? '')) === 'scheme_id') {
                $fileScheme = trim($r[2] ?? '');
            }
        }
        if ($fileScheme === null || (string) $fileScheme !== (string) $scheme->id) {
            throw ValidationException::withMessages(['file' => "This file was made for another scheme. Download the template for {$scheme->name} and use that."]);
        }

        $parsed = SalarySetupSheet::parse($rows);
        if ($parsed['missing']) {
            throw ValidationException::withMessages(['file' => 'These columns are missing: '.implode(', ', $parsed['missing']).'. Download the template again.']);
        }
        $known = PayComponent::pluck('code')->map(fn ($c) => strtoupper($c))->all();
        $unknown = array_values(array_diff($parsed['components'], $known));
        if ($unknown) {
            throw ValidationException::withMessages(['file' => 'These columns are not pay components: '.implode(', ', array_slice($unknown, 0, 8)).'. Do not rename or add columns; download the template again.']);
        }
        if (! $parsed['entries']) {
            throw ValidationException::withMessages(['file' => 'No row has a Structure. Fill in at least one row.']);
        }

        return $this->stage($scheme, $date, $reason, 'import', $fileName, $parsed['entries'], $by);
    }

    private function context(Scheme $scheme, array $entries): array
    {
        $numbers = collect($entries)->pluck('employee_no')->filter()->map(fn ($n) => mb_strtolower($n))->unique()->all();
        // Excel drops leading zeros from a number typed into a General cell (00123 becomes 123): those are matched too, if only one employee fits
        $digits = collect($numbers)->filter(fn ($n) => ctype_digit($n))->map(fn ($n) => ltrim($n, '0'))->filter()->unique()->all();

        $found = Employee::query()->where(fn ($q) => $q->whereIn(DB::raw('lower(employee_no)'), $numbers)
            ->when($digits, fn ($q) => $q->orWhereIn(DB::raw("trim(leading '0' from employee_no)"), $digits)))->get();
        $byDigits = $found->filter(fn ($e) => ctype_digit($e->employee_no))->groupBy(fn ($e) => ltrim($e->employee_no, '0'))->filter(fn ($g) => $g->count() === 1)->map->first();

        $hasSalary = EmployeeSalaryVersion::withoutGlobalScopes()->where('approval_status', 'approved')->whereIn('employee_id', $found->pluck('id')->all())->pluck('employee_id')->flip();

        $structures = $this->structures($scheme)->keyBy(fn ($s) => mb_strtolower($s->name));

        return [
            'employees' => $found->keyBy(fn ($e) => mb_strtolower($e->employee_no)), 'byDigits' => $byDigits, 'hasSalary' => $hasSalary,
            'structures' => $structures, 'plans' => $structures->map(fn ($s) => $this->plan($s)),
            'components' => PayComponent::with('versions')->get()->keyBy(fn ($c) => strtoupper($c->code)),
        ];
    }

    /**
     * What a structure gives an employee: per component the default amount (null = none) and whether an amount is needed.
     * Mirrors EmployeeSalaryService::assign(). 'problem' is set when the structure cannot be assigned as it stands.
     *
     * @return array{problem: ?string, lines: array<int, array{id: int, code: string, name: string, carries: bool, variable: bool, default: ?string, taxable_ok: bool, default_taxable: ?string}>}
     */
    public function plan(SalaryStructure $structure): array
    {
        $out = ['problem' => null, 'lines' => []];
        if ($structure->lines->isEmpty()) {
            $out['problem'] = "The structure {$structure->name} has no components.";

            return $out;
        }
        foreach ($structure->lines as $l) {
            $c = $l->component;
            if (! $c->is_active || ! $c->latestVersion()) {
                $out['problem'] = "{$c->code} is inactive or has no calculation. Update the structure {$structure->name} first.";

                return $out;
            }
            $carries = $this->salary->isFixed($c);
            $variable = $this->salary->isVariable($c);
            $default = null;
            if ($carries && ! $variable) {
                $d = $l->default_amount ?? $c->latestVersion()->default_amount;
                $default = $d !== null ? Decimal::round(Decimal::make((string) $d), 2) : null;
            }
            // The fixed taxable amount: only components that take one (the same rule as EmployeeSalaryService::assign())
            $taxableOk = $carries && ! $variable && $c->allowsTaxableAmount();
            $defaultTaxable = null;
            if ($taxableOk) {
                $t = $l->default_taxable_amount ?? $c->latestVersion()->default_taxable_amount;
                $defaultTaxable = $t !== null ? Decimal::round(Decimal::make((string) $t), 2) : null;
            }
            $out['lines'][$c->id] = ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'carries' => $carries, 'variable' => $variable, 'default' => $default,
                'taxable_ok' => $taxableOk, 'default_taxable' => $defaultTaxable];
        }

        return $out;
    }

    /** @return array{0: array, 1: string[], 2: string[]} data, errors, warnings. Messages never contain amounts. */
    private function validateEntry(array $e, array $ctx, Scheme $scheme, bool $allowBlank, array &$seen): array
    {
        $errors = $warnings = [];
        $no = (string) ($e['employee_no'] ?? '');

        $employee = $no !== '' ? $ctx['employees']->get(mb_strtolower($no)) : null;
        if (! $employee && ctype_digit($no) && ltrim($no, '0') !== '') {
            $employee = $ctx['byDigits']->get(ltrim($no, '0'));
            if ($employee) {
                $warnings[] = "Employee No was matched to {$employee->employee_no} (Excel had removed the leading zeros). Format the column as Text.";
            }
        }

        if ($no === '') {
            $errors[] = 'Employee No is empty.';
        } elseif (! $employee) {
            $errors[] = 'No employee has this number, or the employee is not in your schemes.';
        } else {
            if ((int) $employee->scheme_id !== (int) $scheme->id) {
                $errors[] = 'The employee is not in the scheme of this set-up.';
            }
            if (! $employee->is_active || ! $employee->is_payroll_active) {
                $errors[] = 'The employee is inactive or excluded from payroll.';
            }
            if ($ctx['hasSalary']->has($employee->id)) {
                $errors[] = 'The employee already has a salary. Use Salary adjustments or the employee\'s Salary tab to change it.';
            }
            if (isset($seen[$employee->id])) {
                $errors[] = 'The same employee appears earlier in this set-up.';
            }
            $seen[$employee->id] = true;
        }

        $structureName = trim((string) ($e['structure'] ?? ''));
        $structure = $structureName !== '' ? $ctx['structures']->get(mb_strtolower($structureName)) : null;
        $plan = $structure ? $ctx['plans'][mb_strtolower($structureName)] : null;
        if ($structureName === '') {
            $errors[] = 'Structure is empty.';
        } elseif (! $structure) {
            $errors[] = "There is no active structure named {$structureName} in this scheme.";
        } elseif ($plan['problem']) {
            $errors[] = $plan['problem'];
        }

        // Amounts typed for the row; the rest come from the structure's defaults
        $given = [];
        foreach (($e['amounts'] ?? []) as $code => $raw) {
            $code = strtoupper((string) $code);
            $component = $ctx['components'][$code] ?? null;
            if (! $component) {
                $errors[] = "{$code} is not a pay component.";
            } elseif ($plan && ! $plan['problem'] && ! isset($plan['lines'][$component->id])) {
                $errors[] = "{$code} is not in the structure {$structure->name}.";
            } elseif ($plan && ! $plan['problem'] && ! $plan['lines'][$component->id]['carries']) {
                $errors[] = "{$code} does not carry an amount (it is calculated).";
            } elseif (($v = SalaryAdjustment::value('new', (string) $raw)) === null) {
                $errors[] = "{$code}: ".SalaryAdjustment::valueHelp('new');
            } else {
                $given[$component->id] = Decimal::round($v, 2);
            }
        }

        // Fixed taxable amounts typed for the row; the rest come from the structure / component defaults
        $givenTaxable = [];
        foreach (($e['taxables'] ?? []) as $code => $raw) {
            $code = strtoupper((string) $code);
            $component = $ctx['components'][$code] ?? null;
            if (! $component) {
                $errors[] = "{$code} is not a pay component.";
            } elseif ($plan && ! $plan['problem'] && ! isset($plan['lines'][$component->id])) {
                $errors[] = "{$code} is not in the structure {$structure->name}.";
            } elseif ($plan && ! $plan['problem'] && ! $plan['lines'][$component->id]['taxable_ok']) {
                $errors[] = "{$code} does not take a fixed taxable amount (it must be taxable, carry a fixed amount and not be variable).";
            } elseif (($v = SalaryAdjustment::value('new', (string) $raw)) === null) {
                $errors[] = "{$code} taxable: ".SalaryAdjustment::valueHelp('new');
            } else {
                $givenTaxable[$component->id] = Decimal::round($v, 2);
            }
        }

        $lines = [];
        if ($plan && ! $plan['problem']) {
            foreach ($plan['lines'] as $cid => $l) {
                if (! $l['carries']) {
                    continue;
                }
                $amount = $given[$cid] ?? $l['default'];
                if ($amount === null && ! $l['variable']) {
                    if ($allowBlank) {
                        $warnings[] = "{$l['code']} has no amount (the structure has no default for it). Set it later on the employee's Salary tab.";
                    } else {
                        $errors[] = "{$l['code']} needs an amount: the structure has no default for it, so enter one.";
                    }
                }
                $lines[$cid] = ['code' => $l['code'], 'amount' => $amount, 'entered' => isset($given[$cid]),
                    'taxable' => $l['taxable_ok'] ? ($givenTaxable[$cid] ?? $l['default_taxable']) : null, 'taxable_entered' => isset($givenTaxable[$cid])];
            }
        }

        $data = [
            'employee_id' => $employee?->id, 'employee_no' => $no, 'employee_name' => $employee ? ($employee->display_name ?? $employee->full_name) : null,
            'structure_id' => $structure?->id, 'structure_name' => $structure?->name ?? $structureName, 'lines' => $errors ? [] : $lines,
        ];

        return [$data, array_values(array_unique($errors)), $warnings];
    }

    /* ------------------------------ apply / discard ------------------------------ */

    /** Applies every valid row, all together: if anything fails, nothing changes. @return array{employees: int} */
    public function apply(SalarySetupBatch $batch, User $by): array
    {
        return DB::transaction(function () use ($batch, $by) {
            $batch = SalarySetupBatch::withoutGlobalScopes()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status !== 'staged') {
                throw ValidationException::withMessages(['batch' => 'This set-up was already applied or discarded.']);
            }
            $rows = $batch->rows()->where('status', 'valid')->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['batch' => 'There are no valid rows to apply. Fix the errors and prepare it again.']);
            }
            $date = $batch->effective_from->copy();

            $employees = Employee::query()->whereIn('id', $rows->pluck('data.employee_id'))->get()->keyBy('id'); // the scheme scope applies
            $structures = SalaryStructure::with('lines.component.versions')->whereIn('id', $rows->pluck('data.structure_id')->unique())->get()->keyBy('id');
            $has = EmployeeSalaryVersion::withoutGlobalScopes()->where('approval_status', 'approved')->whereIn('employee_id', $employees->keys())->pluck('employee_id')->flip();

            // Check everything first: a salary created since the preview, or a structure that changed, would make the preview wrong
            $stale = [];
            foreach ($rows as $row) {
                $d = $row->data;
                $e = $employees->get((int) $d['employee_id']);
                $s = $structures->get((int) $d['structure_id']);
                if (! $e || ! $e->is_active || ! $e->is_payroll_active || $has->has($e->id) || ! $s || ! $s->is_active || $this->changedSince($s, $d)) {
                    $stale[] = $d['employee_no'];
                }
            }
            if ($stale) {
                throw ValidationException::withMessages(['batch' => count($stale).' employee(s) already have a salary, are no longer in payroll, or their structure changed since this was prepared ('.implode(', ', array_slice($stale, 0, 5)).'). Nothing was applied. Discard it and prepare it again.']);
            }

            foreach ($rows as $row) {
                $d = $row->data;
                $amounts = collect($d['lines'])->filter(fn ($l) => $l['amount'] !== null)->mapWithKeys(fn ($l, $cid) => [(int) $cid => (string) $l['amount']])->all();
                $taxables = collect($d['lines'])->filter(fn ($l) => ($l['taxable'] ?? null) !== null)->mapWithKeys(fn ($l, $cid) => [(int) $cid => (string) $l['taxable']])->all();
                $version = $this->salary->assign($employees[(int) $d['employee_id']], $structures[(int) $d['structure_id']], $date, "Salary set-up #{$batch->id}: {$batch->reason}", $by, $amounts, $taxables);
                $row->forceFill(['status' => 'applied', 'applied_version_id' => $version->id])->save();
            }

            $n = $rows->count();
            $batch->update(['status' => 'applied', 'employees_set_up' => $n, 'applied_at' => now(), 'applied_by_name' => $by->name]);
            Audit::log('salary_setup.applied', $batch, "Salary set-up #{$batch->id} applied for {$n} employee(s)",
                context: ['batch_id' => $batch->id, 'scheme_id' => $batch->scheme_id, 'effective_from' => $date->toDateString(), 'employees' => $n]);

            return ['employees' => $n];
        });
    }

    /** True when the structure no longer gives the amounts that were previewed (a default changed, a component was added or removed). */
    private function changedSince(SalaryStructure $structure, array $data): bool
    {
        $plan = $this->plan($structure);
        if ($plan['problem']) {
            return true;
        }
        $now = collect($plan['lines'])->filter(fn ($l) => $l['carries'])->map(fn ($l) => $l['id'])->sort()->values()->all();
        $then = collect(array_keys($data['lines']))->map(fn ($i) => (int) $i)->sort()->values()->all();
        if ($now !== $then) {
            return true;
        }
        foreach ($data['lines'] as $cid => $l) {
            if (! $l['entered'] && ($plan['lines'][(int) $cid]['default'] ?? null) !== $l['amount']) {
                return true;
            }
            if (array_key_exists('taxable', $l) && ! ($l['taxable_entered'] ?? false) && ($plan['lines'][(int) $cid]['default_taxable'] ?? null) !== $l['taxable']) {
                return true;
            }
        }

        return false;
    }

    public function discard(SalarySetupBatch $batch): void
    {
        if ($batch->status !== 'staged') {
            throw ValidationException::withMessages(['batch' => 'Only a set-up awaiting confirmation can be discarded.']);
        }
        $batch->update(['status' => 'discarded']);
        Audit::log('salary_setup.discarded', $batch, "Salary set-up #{$batch->id} discarded");
    }

    /* ------------------------------ Excel template ------------------------------ */

    /**
     * One row per employee of the scheme who has no salary yet. The Structure column is filled with $structure (change it per row from the
     * drop-down); there is one column per pay component that carries an amount in any active structure of the scheme. Blank = the structure's default.
     */
    public function template(Scheme $scheme, ?SalaryStructure $structure): string
    {
        $structures = $this->structures($scheme)->filter(fn ($s) => $this->plan($s)['problem'] === null)->values();
        if ($structures->isEmpty()) {
            throw ValidationException::withMessages(['structure' => 'This scheme has no usable active salary structure. Create one under Compensation > Salary structures first.']);
        }
        $employees = $this->eligibleEmployees($scheme);
        if ($employees->isEmpty()) {
            throw ValidationException::withMessages(['structure' => 'Every active employee of this scheme already has a salary.']);
        }
        if ($employees->count() > self::MAX_ROWS) {
            throw ValidationException::withMessages(['structure' => 'More than '.self::MAX_ROWS.' employees need a salary. Set them up in smaller groups.']);
        }

        $codes = [];
        $taxCodes = [];
        $perStructure = [];
        foreach ($structures as $s) {
            $lines = collect($this->plan($s)['lines'])->filter(fn ($l) => $l['carries']);
            $perStructure[$s->name] = $lines->map(fn ($l) => $l['code'].($l['taxable_ok'] ? ' (+ taxable)' : ''))->values()->all();
            foreach ($lines as $l) {
                $codes[$l['code']] = true;
                if ($l['taxable_ok']) {
                    $taxCodes[$l['code']] = true;
                }
            }
        }
        $codes = array_keys($codes);
        sort($codes);

        // One amount column per component, followed by a "CODE taxable" column for the components that take a fixed taxable amount
        $columns = [];
        foreach ($codes as $c) {
            $columns[] = $c;
            if (isset($taxCodes[$c])) {
                $columns[] = $c.' taxable';
            }
        }
        $header = [['Employee No', XlsxWriter::STYLE_HEADER], ['Name', XlsxWriter::STYLE_HEADER], ['Structure', XlsxWriter::STYLE_HEADER]];
        foreach ($columns as $c) {
            $header[] = [$c, XlsxWriter::STYLE_HEADER];
        }
        $rows = [$header];
        foreach ($employees as $e) {
            $rows[] = array_merge([$e->employee_no, $e->display_name ?? $e->full_name, $structure?->name], array_fill(0, count($columns), null));
        }
        $n = count($rows) - 1;

        $help = [
            [['Salary set-up for '.$scheme->name, XlsxWriter::STYLE_BOLD]],
            ['One row per employee who has no salary yet. Choose the Structure (drop-down) and fill the starting amounts on the "Salary setup" sheet, then upload the file under Compensation > Salary setup > Import from Excel. The file is checked first; nothing changes until you confirm.'],
            [''],
            ['A "CODE taxable" column sets the fixed taxable amount of that component (only for components that take one). Left blank it uses the structure\'s default taxable amount, or none.'],
            ['An amount column left blank uses the structure\'s default amount. If the structure has no default for a fixed component, the row is an error until you enter an amount. A variable component may stay blank (its amount is entered later).'],
            ['Fill only the columns that belong to the row\'s structure (listed below); a value in another column is an error. Delete the rows of employees you do not want to set up now, or clear their Structure cell: rows with no Structure and no amounts are ignored.'],
            ['Amounts are the monthly equivalent unless the structure sets a daily or hourly rate basis. Up to 2 decimals. Do not rename or add columns, do not change Employee No. Keep the "Info" sheet: the file only works for this scheme.'],
            [''],
            [['Columns of each structure', XlsxWriter::STYLE_BOLD]],
        ];
        foreach ($perStructure as $name => $carry) {
            $help[] = [$name.': '.($carry ? implode(', ', $carry) : '(no amount columns)')];
        }

        $names = $structures->pluck('name')->all();
        $validations = [];
        $list = implode(',', $names);
        if (strlen($list) <= 250 && ! collect($names)->contains(fn ($x) => str_contains($x, ',') || str_contains($x, '"'))) {
            $validations[] = ['sqref' => 'C2:C'.($n + 1), 'list' => $list, 'message' => 'Choose one of the structures of this scheme.'];
        }
        $widths = [1 => 14, 2 => 32, 3 => 26];
        foreach ($columns as $i => $c) {
            $widths[4 + $i] = max(12, strlen($c) + 4);
        }

        return (new XlsxWriter)
            ->addSheet('Instructions', $help, ['widths' => [1 => 150]])
            ->addSheet('Salary setup', $rows, ['widths' => $widths, 'textColumns' => [1], 'freezeHeader' => true, 'validations' => $validations])
            ->addSheet('Info', [['scheme_id', $scheme->id], ['Scheme', $scheme->name]], ['widths' => [1 => 16, 2 => 30]])
            ->toBinary();
    }
}
