<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayRunVarianceBreakdown as B;
use PHPUnit\Framework\TestCase;

class PayRunVarianceBreakdownTest extends TestCase
{
    private function line(string $code, string $type, string $amount, array $more = []): array
    {
        return $more + ['code' => $code, 'name' => $code.' name', 'type' => $type, 'amount' => $amount, 'applies' => true, 'paid' => true, 'group' => null, 'order' => 1];
    }

    private function results(array $lines, string $epf, string $net): array
    {
        return ['lines' => $lines, 'net' => $net, 'statutory' => ['fund' => 'epf', 'employee_fund' => $epf, 'apit' => '0.00', 'dividend_tax' => '0.00'], 'employer' => ['fund' => '0.00', 'etf' => '0.00', 'components' => '0.00']];
    }

    public function test_components_are_compared_and_totals_add_up(): void
    {
        $prev = $this->results([$this->line('BASIC', 'earning', '100000.00'), $this->line('OLD', 'earning', '5000.00'), $this->line('ADV', 'deduction', '1000.00')], '8000.00', '96000.00');
        $now = $this->results([$this->line('BASIC', 'earning', '110000.00'), $this->line('BON', 'earning', '2000.00'), $this->line('BON', 'earning', '500.00'), $this->line('ADV', 'deduction', '1000.00')], '8800.00', '102700.00');
        $b = B::build($prev, $now);

        [$earn, $ded] = $b['sections'];
        $rows = array_column($earn['rows'], null, 'code');
        $this->assertSame(['10000.00', '10.0'], [$rows['BASIC']['delta'], $rows['BASIC']['pct']]);
        $this->assertSame(['0.00', '2500.00', null], [$rows['BON']['previous'], $rows['BON']['now'], $rows['BON']['pct']]); // two lines, one row
        $this->assertSame(['0.00', '-100.0'], [$rows['OLD']['now'], $rows['OLD']['pct']]);
        $this->assertSame(['105000.00', '112500.00'], [$earn['total']['previous'], $earn['total']['now']]);
        $this->assertSame('EPF employee', $ded['rows'][1]['name']);
        $this->assertSame(['9000.00', '9800.00'], [$ded['total']['previous'], $ded['total']['now']]);
        $this->assertSame(['6700.00', '7.0'], [$b['net']['delta'], $b['net']['pct']]);
    }

    public function test_not_paid_items_and_other_cycles_stay_out_of_totals(): void
    {
        $now = $this->results([$this->line('CAR', 'earning', '900.00', ['paid' => false]), $this->line('LATER', 'earning', '50.00', ['applies' => false])], '0.00', '0.00');
        $b = B::build($now, $now);
        $this->assertCount(1, $b['sections']);
        $this->assertSame('CAR', $b['sections'][0]['rows'][0]['code']);
        $this->assertNull($b['sections'][0]['total']);
    }

    public function test_no_previous_run(): void
    {
        $b = B::build(null, $this->results([$this->line('BASIC', 'earning', '100.00')], '0.00', '100.00'));
        $row = $b['sections'][0]['rows'][0];
        $this->assertSame([null, '100.00', null, null], [$row['previous'], $row['now'], $row['delta'], $row['pct']]);
        $this->assertNull($b['net']['previous']);
    }
}
