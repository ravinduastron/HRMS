<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayInputSheet;
use App\Payroll\PayRunCalculator as C;
use App\Payroll\PayRunRegister;
use App\Payroll\SalaryAdjustmentSheet;
use App\Payroll\Statutory\TaxBase;
use PHPUnit\Framework\TestCase;

/** Type "Non Cash", Paid "Not Paid" and fixed taxable amounts. Hand-worked figures. */
class NonCashNotPaidTaxableTest extends TestCase
{
    private function comp(string $code, string $type, string $method = 'fixed', array $v = []): array
    {
        return [
            'code' => $code, 'name' => $code, 'type' => $type, 'active' => true, 'group' => null, 'order' => 10,
            'def' => ['name' => $code, 'type' => $type, 'active' => true, 'method' => $method, 'formula' => null, 'amount' => '0', 'percentage_rate' => null, 'percentage_of' => [], 'rounding_mode' => 'half_up', 'rounding_dp' => 2],
            'v' => $v + ['payment_timing' => 'regular', 'pay_cycle_rule' => 'every_period', 'proration' => 'none', 'tax_treatment' => 'regular', 'taxable_percentage' => '100', 'epf' => true, 'msps' => true, 'etf' => true, 'tax' => true],
        ];
    }

    /** Components: 1 BASIC, 2 MEAL (Non Cash), 3 VEHICLE (earning, Not Paid), 4 PHONE (Non Cash, Not Paid). */
    private function run_(array $lines, array $over = [], array $components = []): array
    {
        $components += [
            1 => $this->comp('BASIC', 'earning'), 2 => $this->comp('MEAL', 'non_cash'),
            3 => $this->comp('VEHICLE', 'earning', 'fixed', ['payment_timing' => 'not_paid']),
            4 => $this->comp('PHONE', 'non_cash', 'fixed', ['payment_timing' => 'not_paid']),
        ];
        $r = C::employee(array_replace([
            'period' => ['from' => '2026-11-01', 'to' => '2026-11-30', 'days' => 30, 'month_days' => 30, 'cycle_no' => 1, 'cycles' => 1, 'statutory_applies' => true, 'tax_year_start' => '2026-04-01'],
            'employee' => ['no' => 'E1', 'name' => 'Test', 'fund' => 'epf', 'joined' => '2020-01-01', 'last' => null, 'exempt' => false, 'max_hours' => null],
            'employed_days' => 30, 'days_to_pay' => null, 'hours_to_pay' => null, 'additions' => [], 'inputs' => [], 'system_amounts' => [], 'manual_vars' => [], 'manual_lines' => [],
            'components' => $components, 'rates' => ['epf_employee' => '8', 'epf_employer' => '12', 'msps_employee' => '8', 'msps_employer' => '12', 'etf_employer' => '3'],
            // a flat 10% makes the tax base easy to read
            'tax_slabs' => [['over' => '0', 'up_to' => null, 'rate' => '10', 'fixed' => '0']], 'dividend_slabs' => null, 'own_rate' => null, 'rounding' => [2, 'half_up'],
        ], $over, ['lines' => $lines]));
        $this->assertSame([], $r['errors']);

        return $r;
    }

    private function line(string $amount, ?string $taxable = null, string $basis = 'monthly'): array
    {
        return ['amount' => $amount, 'basis' => $basis, 'taxable' => $taxable];
    }

    public function test_non_cash_is_calculated_like_an_earning_and_totalled_on_its_own(): void
    {
        $r = $this->run_([1 => $this->line('100000'), 2 => $this->line('5000')])['results'];

        $this->assertSame('105000.00', $r['gross']);
        $this->assertSame('5000.00', $r['non_cash']);
        $this->assertSame('105000.00', $r['bases']['fund']);
        $this->assertSame('105000.00', $r['bases']['tax_regular']);
        $this->assertSame('8400.00', $r['statutory']['employee_fund']);
        $this->assertSame('86100.00', $r['net']); // 105000 - 8400 - 10500
    }

    public function test_not_paid_counts_only_for_tax(): void
    {
        $r = $this->run_([1 => $this->line('100000'), 3 => $this->line('50000'), 4 => $this->line('2000')])['results'];

        $this->assertSame('100000.00', $r['gross']);
        $this->assertSame('0.00', $r['non_cash']);
        $this->assertSame('52000.00', $r['not_paid']);
        $this->assertSame('100000.00', $r['bases']['fund']); // the EPF flags of a Not Paid item are ignored
        $this->assertSame('100000.00', $r['bases']['etf']);
        $this->assertSame('152000.00', $r['bases']['tax_regular']);
        $this->assertSame('15200.00', $r['statutory']['apit']);
        $this->assertSame('76800.00', $r['net']); // 100000 - 8000 - 15200
    }

    public function test_fixed_taxable_amount_replaces_the_percentage(): void
    {
        $r = $this->run_([1 => $this->line('100000'), 3 => $this->line('50000', '30000')])['results'];

        $this->assertSame('130000.00', $r['bases']['tax_regular']);
        $this->assertSame('100000.00', $r['gross']);
        $vehicle = collect_lines($r, 'VEHICLE');
        $this->assertSame(['50000.00', '30000.00', false], [$vehicle['amount'], $vehicle['taxable'], $vehicle['paid']]);
    }

    public function test_fixed_taxable_amount_follows_the_rate_basis_and_proration(): void
    {
        $daily = $this->run_([1 => $this->line('1000', '600', 'daily')], ['days_to_pay' => '10.00'])['results'];
        $this->assertSame(['10000.00', '6000.00'], [$daily['gross'], $daily['bases']['tax_regular']]);

        $prorated = $this->run_([1 => $this->line('30000', '15000')], ['days_to_pay' => '15.00'], [1 => $this->comp('BASIC', 'earning', 'fixed', ['proration' => 'calendar_days'])])['results'];
        $this->assertSame(['15000.00', '7500.00'], [$prorated['gross'], $prorated['bases']['tax_regular']]);
    }

    public function test_a_taxable_amount_entered_for_the_period_wins(): void
    {
        $comps = [1 => $this->comp('BASIC', 'earning'), 5 => $this->comp('ALLOW', 'earning', 'variable')];
        $lines = [1 => $this->line('100000'), 5 => $this->line('8000', '4000')];

        $both = $this->run_($lines, ['inputs' => [5 => '9000'], 'input_taxable' => [5 => '1000']], $comps)['results'];
        $this->assertSame('101000.00', $both['bases']['tax_regular']);

        $amountOnly = $this->run_($lines, ['inputs' => [5 => '9000']], $comps)['results']; // keeps the salary's taxable amount
        $this->assertSame(['109000.00', '104000.00'], [$amountOnly['gross'], $amountOnly['bases']['tax_regular']]);
    }

    public function test_manual_lines_follow_the_same_rules(): void
    {
        $r = $this->run_([1 => $this->line('100000')], ['manual_lines' => [
            ['component_id' => 3, 'amount' => '20000', 'reason' => 'x', 'taxable' => '12000'],
            ['component_id' => 2, 'amount' => '500', 'reason' => 'y'],
        ]])['results'];

        $this->assertSame(['100500.00', '500.00', '20000.00', '112500.00'], [$r['gross'], $r['non_cash'], $r['not_paid'], $r['bases']['tax_regular']]);
    }

    public function test_zero_taxable_amount_is_not_the_same_as_none(): void
    {
        $line = ['amount' => '1000', 'taxable' => true, 'percentage' => '50', 'sign' => 1];
        $this->assertSame('500.00', TaxBase::split([$line])['regular']);
        $this->assertSame('0.00', TaxBase::split([$line + ['taxable_amount' => '0']])['regular']);
    }

    public function test_register_keeps_not_paid_and_non_cash_in_labelled_columns(): void
    {
        $r = $this->run_([1 => $this->line('100000'), 2 => $this->line('5000'), 3 => $this->line('50000')])['results'];
        $t = PayRunRegister::build('item', [['no' => 'E1', 'name' => 'Test', 'hold' => false, 'results' => $r]]);

        $this->assertContains('MEAL (non cash)', $t['head']);
        $this->assertContains('VEHICLE (not paid)', $t['head']);
    }

    public function test_excel_sheets_read_the_taxable_columns(): void
    {
        $inputs = PayInputSheet::parse([1 => [1 => 'Employee No', 2 => 'ALLOW', 3 => 'ALLOW TAXABLE'], 2 => [1 => 'E1', 2 => '500', 3 => '200'], 3 => [1 => 'E2', 3 => '100']], ['ALLOW'], ['ALLOW']);
        $this->assertSame([], $inputs['unknown']);
        $this->assertSame([['row' => 2, 'employee_no' => 'E1', 'code' => 'ALLOW', 'raw' => '500', 'taxable' => '200'], ['row' => 3, 'employee_no' => 'E2', 'code' => 'ALLOW', 'raw' => '', 'taxable' => '100']], $inputs['entries']);

        $adj = SalaryAdjustmentSheet::parse([
            1 => [1 => 'Employee No', 2 => 'Name', 3 => 'Component', 4 => 'Current amount', 5 => 'Mode', 6 => 'Value', 7 => 'Current taxable amount', 8 => 'Taxable value'],
            2 => [1 => 'E1', 3 => 'ALLOW', 5 => 'New salary', 7 => '10', 8 => '900'],
        ]);
        $this->assertSame('900', $adj['entries'][0]['taxable_raw']);
        $this->assertSame('', $adj['entries'][0]['value_raw']);
    }
}

function collect_lines(array $results, string $code): array
{
    return array_values(array_filter($results['lines'], fn ($l) => $l['code'] === $code))[0];
}
