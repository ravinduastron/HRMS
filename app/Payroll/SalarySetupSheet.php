<?php

namespace App\Payroll;

/**
 * Reads the salary set-up Excel layout: ONE row per employee.
 * Columns (by title): Employee No, Name (ignored), Structure, then one column per pay component (the title is the component code) and,
 * for components that take a fixed taxable amount, a "CODE taxable" column. A blank cell means "use the structure's default".
 * Plain arrays in, plain arrays out.
 */
final class SalarySetupSheet
{
    private const FIXED = ['employeeno' => 'employee_no', 'name' => null, 'structure' => 'structure'];

    /**
     * @param  array<int, array<int, string>>  $rows  row number => [column number => text] (XlsxReader::read)
     * @return array{missing: string[], components: string[], entries: array<int, array{row: int, employee_no: string, structure: string, amounts: array<string, string>, taxables: array<string, string>}>}
     */
    public static function parse(array $rows): array
    {
        $out = ['missing' => [], 'components' => [], 'entries' => []];
        if (! $rows) {
            $out['missing'] = ['Employee No', 'Structure'];

            return $out;
        }

        $map = [];
        $amountCols = $taxableCols = []; // column => CODE
        foreach ($rows[array_key_first($rows)] as $col => $title) {
            $title = trim($title);
            $n = preg_replace('/[^a-z]/', '', mb_strtolower($title));
            if (preg_match('/^(.+?)\s+taxable(?:\s+amount)?$/i', $title, $m)) {
                $taxableCols[$col] = strtoupper(trim($m[1]));
            } elseif (array_key_exists($n, self::FIXED)) {
                if (self::FIXED[$n] !== null) {
                    $map[self::FIXED[$n]] ??= $col;
                }
            } elseif ($title !== '') {
                $amountCols[$col] = strtoupper($title);
            }
        }
        foreach (['employee_no' => 'Employee No', 'structure' => 'Structure'] as $k => $label) {
            if (! isset($map[$k])) {
                $out['missing'][] = $label;
            }
        }
        $out['components'] = array_values(array_unique(array_merge($amountCols, $taxableCols)));
        if ($out['missing']) {
            return $out;
        }

        foreach (array_slice($rows, 1, null, true) as $rowNo => $cells) {
            $no = trim($cells[$map['employee_no']] ?? '');
            $structure = trim($cells[$map['structure']] ?? '');
            $amounts = $taxables = [];
            foreach ($amountCols as $col => $code) {
                if (($v = trim($cells[$col] ?? '')) !== '') {
                    $amounts[$code] = $v;
                }
            }
            foreach ($taxableCols as $col => $code) {
                if (($v = trim($cells[$col] ?? '')) !== '') {
                    $taxables[$code] = $v;
                }
            }
            // A row with no Structure and no values is left alone: the employee is not being set up in this file
            if ($structure === '' && ! $amounts && ! $taxables) {
                continue;
            }
            $out['entries'][] = ['row' => (int) $rowNo, 'employee_no' => $no, 'structure' => $structure, 'amounts' => $amounts, 'taxables' => $taxables];
        }

        return $out;
    }
}
