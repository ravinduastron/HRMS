<?php

namespace App\Services;

use App\Models\Bank;
use App\Models\BankAccountImportBatch;
use App\Models\BankAccountImportRow;
use App\Models\Employee;
use App\Models\Scheme;
use App\Models\User;
use App\Support\Audit;
use App\Support\Xlsx\XlsxReader;
use App\Support\Xlsx\XlsxWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Excel upload of employee bank accounts, one scheme at a time. The upload is staged and checked row by row; nothing is
 * added until the user confirms. The account rules live in BankAccountService and are applied again when confirming.
 */
class BankAccountImportService
{
    private const SHEET = 'Bank accounts';

    /** field => [column title, what a title must start with once lower-cased and stripped of symbols] */
    public const COLUMNS = [
        'employee_no' => ['Employee No', 'employeeno'],
        'employee_name' => ['Employee Name', 'employeename'],
        'bank_code' => ['Bank Code', 'bankcode'],
        'branch_code' => ['Branch Code', 'branchcode'],
        'account_number' => ['Account Number', 'accountnumber'],
        'account_holder_name' => ['Account Holder Name', 'accountholdername'],
    ];

    /** A row with all of these empty is left alone. */
    private const BANK_FIELDS = ['bank_code', 'branch_code', 'account_number', 'account_holder_name'];

    public function __construct(private BankAccountService $accounts) {}

    /* ------------------------------ template ------------------------------ */

    public function template(Scheme $scheme): string
    {
        $header = array_map(fn ($c) => [$c[0], XlsxWriter::STYLE_HEADER], array_values(self::COLUMNS));

        $rows = [$header];
        Employee::query()->where('scheme_id', $scheme->id)->where('is_active', true)->orderBy('employee_no')
            ->get(['employee_no', 'full_name', 'display_name'])
            ->each(function ($e) use (&$rows) {
                $rows[] = [(string) $e->employee_no, $this->nameOf($e)];
            });

        $banks = [[['Bank Code', XlsxWriter::STYLE_HEADER], ['Bank', XlsxWriter::STYLE_HEADER], ['Branch Code', XlsxWriter::STYLE_HEADER], ['Branch', XlsxWriter::STYLE_HEADER]]];
        foreach (Bank::with('branches')->orderBy('code')->get() as $bank) {
            foreach ($bank->branches as $branch) {
                $banks[] = [(string) $bank->code, $bank->name, (string) $branch->code, $branch->name];
            }
        }

        $max = config('bank.max_accounts_per_employee');
        $help = [
            [['Employee bank accounts: '.$scheme->name, XlsxWriter::STYLE_BOLD]],
            ['Fill Bank Code, Branch Code, Account Number and Account Holder Name on the "'.self::SHEET.'" sheet. Do not change the column titles.'],
            ['Rows where all four of those columns are empty are skipped.'],
            ['Bank and branch codes are listed on the "Banks" sheet.'],
            ['Account Number: 6 to 40 letters or digits. Keep the columns formatted as Text so that leading zeros are not lost (paste values only).'],
            ["An employee can have at most {$max} accounts. To give an employee two, copy the employee's row."],
            ['The same account number cannot be used twice.'],
        ];

        return (new XlsxWriter)
            ->addSheet(self::SHEET, $rows, ['widths' => [1 => 16, 2 => 36, 3 => 14, 4 => 14, 5 => 24, 6 => 36], 'textColumns' => [1, 3, 4, 5, 6], 'freezeHeader' => true])
            ->addSheet('Banks', $banks, ['widths' => [1 => 12, 2 => 36, 3 => 14, 4 => 36], 'textColumns' => [1, 3], 'freezeHeader' => true])
            ->addSheet('Instructions', $help, ['widths' => [1 => 120]])
            ->toBinary();
    }

    /* ------------------------------ staging ------------------------------ */

    public function stage(Scheme $scheme, string $path, string $fileName, User $by): BankAccountImportBatch
    {
        $raw = $this->readRows($path);
        $skipped = 0;
        foreach ($raw as $rowNo => $r) {
            if (implode('', array_intersect_key($r, array_flip(self::BANK_FIELDS))) === '') {
                unset($raw[$rowNo]);
                $skipped++;
            }
        }
        if (! $raw) {
            throw ValidationException::withMessages(['file' => 'No row has bank details filled in.']);
        }
        $limit = (int) config('bank.import_max_rows');
        if (count($raw) > $limit) {
            throw ValidationException::withMessages(['file' => "The file has more than {$limit} rows. Split it into smaller files."]);
        }

        $employees = Employee::query()->where('scheme_id', $scheme->id)->get();
        $banks = Bank::with('branches')->get();
        $pending = $seen = [];

        return DB::transaction(function () use ($scheme, $raw, $skipped, $fileName, $by, $employees, $banks, &$pending, &$seen) {
            $batch = BankAccountImportBatch::create(['scheme_id' => $scheme->id, 'file_name' => mb_substr($fileName, 0, 255), 'status' => 'staged',
                'uploaded_by' => $by->id, 'uploaded_by_name' => $by->name]);
            $valid = $errors = 0;
            foreach ($raw as $rowNo => $r) {
                [$data, $errs, $warns] = $this->validateRow($r, $employees, $banks, $pending, $seen);
                $errs ? $errors++ : $valid++;
                BankAccountImportRow::create(['bank_account_import_batch_id' => $batch->id, 'row_no' => $rowNo, 'data' => $data,
                    'errors' => $errs ?: null, 'warnings' => $warns ?: null, 'status' => $errs ? 'error' : 'valid']);
            }
            $batch->update(['total_rows' => count($raw), 'valid_rows' => $valid, 'error_rows' => $errors, 'skipped_rows' => $skipped]);
            Audit::log('bank_account.import_staged', $batch, "Bank account file {$batch->file_name} uploaded: {$valid} valid, {$errors} with errors", context: ['batch_id' => $batch->id]);

            return $batch;
        });
    }

    /** @return array<int, array<string, string>> Excel row number => field => text */
    private function readRows(string $path): array
    {
        try {
            $names = XlsxReader::sheetNames($path);
            $sheet = collect($names)->first(fn ($n) => strcasecmp($n, self::SHEET) === 0) ?? $names[0] ?? null;
            $rows = XlsxReader::read($path, $sheet);
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'The file has no rows.']);
        }

        $map = [];
        foreach ($rows[array_key_first($rows)] as $col => $title) {
            $norm = preg_replace('/[^a-z0-9]/', '', mb_strtolower($title));
            foreach (self::COLUMNS as $field => [, $prefix]) {
                if (! isset($map[$field]) && str_starts_with($norm, $prefix)) {
                    $map[$field] = $col;
                }
            }
        }
        if ($missing = array_diff_key(self::COLUMNS, $map)) {
            throw ValidationException::withMessages(['file' => 'These columns are missing: '.implode(', ', array_column($missing, 0)).'. Download the sheet again.']);
        }

        $out = [];
        foreach (array_slice($rows, 1, null, true) as $rowNo => $cells) {
            foreach ($map as $field => $col) {
                $out[$rowNo][$field] = trim((string) ($cells[$col] ?? ''));
            }
        }

        return $out;
    }

    /** @return array{0: array, 1: string[], 2: string[]} the cleaned data, errors, warnings. Messages never contain account numbers. */
    private function validateRow(array $r, $employees, $banks, array &$pending, array &$seen): array
    {
        $errors = $warnings = [];

        foreach (['employee_no', ...self::BANK_FIELDS] as $f) {
            if ($r[$f] === '') {
                $errors[] = self::COLUMNS[$f][0].' is empty.';
            }
        }

        $employee = $this->byCode($employees, 'employee_no', $r['employee_no']);
        if ($r['employee_no'] !== '' && ! $employee) {
            $errors[] = 'No employee with this number in the chosen scheme.';
        }
        if ($employee && ! $employee->is_active) {
            $errors[] = 'The employee is inactive.';
        }
        if ($employee && $r['employee_name'] !== '' && mb_strtolower($r['employee_name']) !== mb_strtolower($this->nameOf($employee))) {
            $warnings[] = 'The name in the file differs from the employee record. Check that the row was not shifted.';
        }

        $bank = $this->byCode($banks, 'code', $r['bank_code']);
        if ($r['bank_code'] !== '' && ! $bank) {
            $errors[] = 'Unknown bank code.';
        }
        $branch = $bank ? $this->byCode($bank->branches, 'code', $r['branch_code']) : null;
        if ($bank && $r['branch_code'] !== '' && ! $branch) {
            $errors[] = 'This branch code does not belong to the bank.';
        }

        $number = $r['account_number'];
        $numberOk = $number !== '' && preg_match(BankAccountService::ACCOUNT_NUMBER_REGEX, $number);
        if ($number !== '' && ! $numberOk) {
            $errors[] = 'Account Number: '.BankAccountService::ACCOUNT_NUMBER_MESSAGE;
        }
        $number = BankAccountService::normalise($number);

        if (mb_strlen($r['account_holder_name']) > 150) {
            $errors[] = 'Account Holder Name is longer than 150 characters.';
        }

        if ($employee && $bank && $numberOk) {
            $key = $bank->id.'|'.$number;
            if (isset($seen[$key]) && ($seen[$key] === $employee->id || ! config('bank.allow_shared_accounts'))) {
                $errors[] = 'The same account number appears earlier in this file.';
            } elseif ($violation = $this->accounts->ruleViolation($employee->id, $bank->id, $number, $pending[$employee->id] ?? 0)) {
                $errors[] = $violation;
            }
        }

        if ($employee && $bank && $numberOk && ! $errors) {
            $seen[$bank->id.'|'.$number] = $employee->id;
            if (($pending[$employee->id] ?? 0) > 0 || $employee->bankAccounts()->exists()) {
                $warnings[] = 'This will be an additional account. It is not made active; change that on the employee if needed.';
            }
            $pending[$employee->id] = ($pending[$employee->id] ?? 0) + 1;
        }

        $data = [
            'employee_id' => $employee?->id, 'employee_no' => $r['employee_no'],
            'employee_name' => $employee ? $this->nameOf($employee) : $r['employee_name'],
            'bank_id' => $bank?->id, 'bank_code' => $r['bank_code'], 'bank_name' => $bank?->name,
            'bank_branch_id' => $branch?->id, 'branch_code' => $r['branch_code'], 'branch_name' => $branch?->name,
            // only valid rows keep the full number: it is needed to create the account
            'account_number' => $errors ? null : $number, 'account_last4' => substr($number, -4),
            'account_holder_name' => mb_substr($r['account_holder_name'], 0, 150),
        ];

        return [$data, $errors, $warnings];
    }

    /** Exact match first. Excel drops leading zeros (0012 becomes 12), so a number also matches if only one code fits. */
    private function byCode($items, string $column, string $value): mixed
    {
        if ($value === '') {
            return null;
        }
        $exact = $items->first(fn ($i) => strcasecmp((string) $i->$column, $value) === 0);
        if ($exact || ! ctype_digit($value)) {
            return $exact;
        }
        $loose = $items->filter(fn ($i) => ctype_digit((string) $i->$column) && ltrim((string) $i->$column, '0') === ltrim($value, '0'));

        return $loose->count() === 1 ? $loose->first() : null;
    }

    private function nameOf(Employee $e): string
    {
        return trim((string) ($e->display_name ?? $e->full_name));
    }

    /* ------------------------------ apply / discard ------------------------------ */

    /** Adds every valid row. A row that no longer passes the rules is marked as an error and the others carry on. */
    public function apply(BankAccountImportBatch $batch, User $by): int
    {
        return DB::transaction(function () use ($batch, $by) {
            $batch = BankAccountImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status !== 'staged') {
                throw ValidationException::withMessages(['batch' => 'This upload was already applied or discarded.']);
            }
            $rows = $batch->rows()->where('status', 'valid')->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['batch' => 'There are no valid rows to add. Fix the errors and upload the file again.']);
            }

            $added = 0;
            foreach ($rows as $row) {
                $d = $row->data;
                try {
                    $employee = Employee::query()->where('scheme_id', $batch->scheme_id)->where('is_active', true)->find($d['employee_id']);
                    if (! $employee) {
                        throw ValidationException::withMessages(['employee' => 'The employee is no longer active in this scheme.']);
                    }
                    if (! DB::table('bank_branches')->where('id', $d['bank_branch_id'])->where('bank_id', $d['bank_id'])->exists()) {
                        throw ValidationException::withMessages(['branch' => 'The bank or branch has been removed.']);
                    }
                    $account = $this->accounts->add($employee, $d, $by);
                    $row->status = 'applied';
                    $row->bank_account_id = $account->id;
                    $added++;
                } catch (ValidationException $e) {
                    $row->status = 'error';
                    $row->errors = collect($e->errors())->flatten()->values()->all();
                }
                $row->save();
            }

            $this->forgetNumbers($batch);
            $batch->update(['status' => 'applied', 'applied_rows' => $added, 'valid_rows' => $added,
                'error_rows' => $batch->total_rows - $added, 'applied_at' => now()]);
            Audit::log('bank_account.import_applied', $batch, "Bank account upload #{$batch->id}: {$added} accounts added", context: ['batch_id' => $batch->id]);

            return $added;
        });
    }

    public function discard(BankAccountImportBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $batch = BankAccountImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status !== 'staged') {
                throw ValidationException::withMessages(['batch' => 'Only a staged upload can be discarded.']);
            }
            $this->forgetNumbers($batch);
            $batch->update(['status' => 'discarded']);
            Audit::log('bank_account.import_discarded', $batch, "Bank account upload #{$batch->id} discarded", context: ['batch_id' => $batch->id]);
        });
    }

    /** Full account numbers are not kept once an upload is closed. */
    private function forgetNumbers(BankAccountImportBatch $batch): void
    {
        foreach ($batch->rows()->get() as $row) {
            $row->data = [...$row->data, 'account_number' => null];
            $row->save();
        }
    }
}
