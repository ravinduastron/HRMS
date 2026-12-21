<?php

namespace Tests\Unit\Payroll;

use App\Payroll\SalaryAdjustment;
use App\Payroll\SalarySetupSheet;
use PHPUnit\Framework\TestCase;

class SalarySetupSheetTest extends TestCase
{
    private function rows(array $header, array ...$data): array
    {
        $out = [1 => array_combine(range(1, count($header)), $header)];
        foreach ($data as $i => $r) {
            $out[$i + 2] = array_combine(range(1, count($r)), $r);
        }

        return $out;
    }

    public function test_reads_structure_and_component_columns(): void
    {
        $p = SalarySetupSheet::parse($this->rows(
            ['Employee No', 'Name', 'Structure', 'BASIC', 'allowance'],
            ['00123', 'A Perera', 'Staff', '75,000', ''],
            ['00124', 'B Silva', 'Staff', '', '5000'],
        ));

        $this->assertSame([], $p['missing']);
        $this->assertSame(['BASIC', 'ALLOWANCE'], $p['components']);
        $this->assertCount(2, $p['entries']);
        $this->assertSame(['row' => 2, 'employee_no' => '00123', 'structure' => 'Staff', 'amounts' => ['BASIC' => '75,000'], 'taxables' => []], $p['entries'][0]);
        $this->assertSame(['ALLOWANCE' => '5000'], $p['entries'][1]['amounts']);
    }

    public function test_taxable_columns_are_read(): void
    {
        $p = SalarySetupSheet::parse($this->rows(
            ['Employee No', 'Name', 'Structure', 'BASIC', 'TRAVEL_1', 'TRAVEL_1 taxable'],
            ['1', 'A', 'Staff', '', '20000', '15000'],
            ['2', 'B', 'Staff', '', '', '8000'],   // only a taxable amount
        ));

        $this->assertSame(['BASIC', 'TRAVEL_1'], $p['components']);
        $this->assertSame(['TRAVEL_1' => '20000'], $p['entries'][0]['amounts']);
        $this->assertSame(['TRAVEL_1' => '15000'], $p['entries'][0]['taxables']);
        $this->assertSame([], $p['entries'][1]['amounts']);
        $this->assertSame(['TRAVEL_1' => '8000'], $p['entries'][1]['taxables']);
    }

    public function test_untouched_rows_are_ignored_but_half_filled_rows_are_kept(): void
    {
        $p = SalarySetupSheet::parse($this->rows(
            ['Employee No', 'Name', 'Structure', 'BASIC'],
            ['1', 'A', '', ''],      // not being set up
            ['', '', '', ''],        // empty line
            ['2', 'B', '', '5000'],  // amount without a structure: an error row later
            ['3', 'C', 'Staff', ''], // structure defaults
        ));

        $this->assertSame([4, 5], array_column($p['entries'], 'row'));
        $this->assertSame('', $p['entries'][0]['structure']);
    }

    public function test_missing_columns_are_reported(): void
    {
        $this->assertSame(['Structure'], SalarySetupSheet::parse($this->rows(['Employee No', 'Name', 'BASIC']))['missing']);
        $this->assertSame(['Employee No', 'Structure'], SalarySetupSheet::parse([])['missing']);
    }

    public function test_starting_amounts_use_the_new_salary_rules(): void
    {
        $this->assertSame('75000', SalaryAdjustment::value('new', '75,000'));
        $this->assertSame('0', SalaryAdjustment::value('new', '0'));
        $this->assertNull(SalaryAdjustment::value('new', '-5'));
        $this->assertNull(SalaryAdjustment::value('new', '10.123'));
        $this->assertNull(SalaryAdjustment::value('new', 'abc'));
    }
}
