<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayRunRegister as R;
use PHPUnit\Framework\TestCase;

class PayRunRegisterTest extends TestCase
{
    private function item(string $no, string $gross, string $ded, string $fund, string $apit, string $net, array $cc, bool $hold = false, array $extra = []): array
    {
        $g = ['id' => 1, 'name' => 'Basic', 'combine' => false, 'order' => 10];
        $lines = [
            ['kind' => 'component', 'id' => 1, 'code' => 'BASIC', 'name' => 'Basic', 'type' => 'earning', 'group' => $g, 'order' => 10, 'amount' => $gross, 'applies' => true],
            ['kind' => 'component', 'id' => 2, 'code' => 'LOAN', 'name' => 'Loan', 'type' => 'deduction', 'group' => ['id' => 2, 'name' => 'Loans', 'combine' => true, 'order' => 60], 'order' => 66, 'amount' => $ded, 'applies' => true],
            ['kind' => 'component', 'id' => 3, 'code' => 'LATER', 'name' => 'Later', 'type' => 'earning', 'group' => $g, 'order' => 20, 'amount' => '999.00', 'applies' => false],
        ] + $extra;

        return ['no' => $no, 'name' => 'Name '.$no, 'dept' => 'Ops', 'hold' => $hold, 'results' => [
            'lines' => array_values($lines), 'gross' => $gross, 'deductions' => $ded, 'net' => $net,
            'statutory' => ['employee_fund' => $fund, 'apit' => $apit, 'dividend_tax' => '0.00'], 'employer' => ['fund' => '12000.00', 'etf' => '3000.00', 'components' => '0.00'],
            'cost_center' => ['path' => 'x', 'levels' => $cc],
        ]];
    }

    private function items(): array
    {
        $a = [1 => ['id' => 10, 'code' => 'MFG', 'name' => 'Manufacturing'], 2 => ['id' => 11, 'code' => 'PK', 'name' => 'Packing'], 3 => ['id' => 12, 'code' => 'FL', 'name' => 'Floor']];
        $b = [1 => ['id' => 10, 'code' => 'MFG', 'name' => 'Manufacturing'], 2 => ['id' => 13, 'code' => 'PR', 'name' => 'Production'], 3 => null];
        $c = [1 => ['id' => 20, 'code' => 'FIN', 'name' => 'Finance'], 2 => ['id' => 21, 'code' => 'AC', 'name' => 'Accounting'], 3 => null];

        return [
            $this->item('E1', '100000.00', '2500.50', '8000.00', '0.00', '89499.50', $a),
            $this->item('E2', '200000.00', '0.00', '16000.00', '3000.00', '181000.00', $b, true),
            $this->item('E3', '50000.00', '0.00', '4000.00', '0.00', '46000.00', $c),
        ];
    }

    public function test_summary_totals(): void
    {
        $t = R::build('summary', $this->items());
        $this->assertSame(5, $t['textCols']);
        $this->assertSame(3, count($t['rows']));
        $this->assertSame('On hold', $t['rows'][1]['cells'][4]);
        $this->assertSame(true, $t['rows'][1]['hold']);
        $this->assertSame('350000.00', $t['foot'][5]);   // gross
        $this->assertSame('2500.50', $t['foot'][6]);     // deductions
        $this->assertSame('31000.00', $t['foot'][7]);    // EPF + tax: 8000 + 16000 + 3000 + 4000
        $this->assertSame('316499.50', $t['foot'][8]);   // net
        $this->assertSame('45000.00', $t['foot'][9]);    // employer: 3 x 15000
        $this->assertSame(count($t['head']), count($t['foot']));
        $this->assertSame(count($t['head']), count($t['rows'][0]['cells']));
    }

    public function test_by_item_leaves_out_lines_not_in_this_cycle(): void
    {
        $t = R::build('item', $this->items());
        $this->assertSame(['Employee no', 'Name', 'BASIC', 'LOAN', 'Gross', 'Deductions', 'EPF / MSPS + tax', 'Net pay'], $t['head']);
        $this->assertSame(['E1', 'Name E1', '100000.00', '2500.50', '100000.00', '2500.50', '8000.00', '89499.50'], $t['rows'][0]['cells']);
        $this->assertSame('350000.00', $t['foot'][2]);
        $this->assertSame('2500.50', $t['foot'][3]);
        $this->assertSame(count($t['head']), count($t['foot']));
    }

    public function test_by_group_sums_items_of_a_group(): void
    {
        $t = R::build('group', $this->items());
        $this->assertSame(['Employee no', 'Name', 'Basic', 'Loans', 'Gross', 'Deductions', 'EPF / MSPS + tax', 'Net pay'], $t['head']);
        $this->assertSame('350000.00', $t['foot'][2]);
        $this->assertSame('2500.50', $t['foot'][3]);
    }

    public function test_manual_lines_count_under_their_component(): void
    {
        $manual = [['kind' => 'manual', 'id' => 1, 'code' => 'BASIC', 'name' => 'Basic', 'type' => 'earning', 'group' => ['id' => 1, 'name' => 'Basic', 'combine' => false, 'order' => 10], 'order' => 10, 'amount' => '500.00', 'applies' => true]];
        $items = [$this->item('E1', '100000.00', '0.00', '8000.00', '0.00', '92000.00', [1 => ['id' => 10, 'code' => 'M', 'name' => 'M'], 2 => null, 3 => null], false, [3 => $manual[0]])];
        $t = R::build('item', $items);
        $this->assertSame('100500.00', $t['rows'][0]['cells'][2]); // BASIC 100000 + manual 500
    }

    public function test_cost_center_rolls_up(): void
    {
        $t = R::build('cost', $this->items());
        $names = array_map(fn ($r) => $r['cells'][0], $t['rows']);
        $this->assertSame(['Finance', 'Accounting', 'Manufacturing', 'Packing', 'Floor', 'Production'], $names);
        $this->assertSame([0, 1, 0, 1, 2, 1], array_column($t['rows'], 'indent'));
        $mfg = $t['rows'][2]['cells'];
        $this->assertSame('Division', $mfg[1]);
        $this->assertSame('2', $mfg[2]);
        $this->assertSame('300000.00', $mfg[3]);   // gross of E1 + E2
        $this->assertSame('3', $t['foot'][2]);
        $this->assertSame('350000.00', $t['foot'][3]); // only the top level is added up
        $this->assertSame('316499.50', $t['foot'][6]);
    }
}
