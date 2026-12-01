<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayRunCalculator as C;
use PHPUnit\Framework\TestCase;

/**
 * Hand-worked figures (no real payslips were available). They prove the engine does what it is built to do;
 * they do NOT prove it matches the company's current payroll: compare line by line in the parallel run.
 */
class PayRunCalculatorTest extends TestCase
{
    private const RATES = ['epf_employee' => '8', 'epf_employer' => '12', 'msps_employee' => '8', 'msps_employer' => '12', 'etf_employer' => '3'];

    /** IRD Table 1, 2025/26 */
    private function slabs(): array
    {
        return [
            ['over' => '0', 'up_to' => '150000', 'rate' => '0', 'fixed' => '0'], ['over' => '150000', 'up_to' => '233333', 'rate' => '6', 'fixed' => '9000'],
            ['over' => '233333', 'up_to' => '275000', 'rate' => '18', 'fixed' => '37000'], ['over' => '275000', 'up_to' => '316667', 'rate' => '24', 'fixed' => '53500'],
            ['over' => '316667', 'up_to' => '358333', 'rate' => '30', 'fixed' => '72500'], ['over' => '358333', 'up_to' => null, 'rate' => '36', 'fixed' => '94000'],
        ];
    }

    private function comp(string $code, string $type, string $method, array $v = [], array $def = []): array
    {
        return [
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'type' => $type, 'active' => true, 'group' => ['id' => 1, 'name' => 'G', 'combine' => false, 'order' => 10], 'order' => 10,
            'def' => $def + ['name' => $code, 'type' => $type, 'active' => true, 'method' => $method, 'formula' => null, 'amount' => '0', 'percentage_rate' => null, 'percentage_of' => [], 'rounding_mode' => 'half_up', 'rounding_dp' => 2],
            'v' => $v + ['payment_timing' => 'regular', 'pay_cycle_rule' => 'every_period', 'proration' => 'none', 'tax_treatment' => 'regular', 'taxable_percentage' => '100', 'epf' => false, 'msps' => false, 'etf' => false, 'tax' => false],
        ];
    }

    private function components(): array
    {
        return [
            1 => $this->comp('BASIC', 'earning', 'fixed', ['epf' => true, 'msps' => true, 'etf' => true, 'tax' => true]),
            2 => $this->comp('TRANSPORT', 'earning', 'fixed', ['tax' => true]),
            3 => $this->comp('NO_PAY', 'deduction', 'formula', ['epf' => true, 'msps' => true, 'etf' => true, 'tax' => true], ['formula' => 'IF(LWP_DAYS > 0, BASIC / DAYS_IN_MONTH * LWP_DAYS, 0)']),
            4 => $this->comp('LOAN_CAP', 'deduction', 'system'),
            5 => $this->comp('INCENTIVE', 'earning', 'input', ['payment_timing' => 'separate', 'tax_treatment' => 'lump_sum', 'tax' => true]),
            6 => $this->comp('DAILY', 'earning', 'fixed', ['tax' => true]),
            7 => $this->comp('HOURLY', 'earning', 'fixed', ['tax' => true]),
            8 => $this->comp('CUT', 'deduction', 'fixed'),
            9 => $this->comp('ADJ', 'earning', 'fixed', ['epf' => true, 'tax' => true]),
            10 => $this->comp('ALLOW', 'earning', 'variable', ['tax' => true]),
            11 => $this->comp('BONUSPAY', 'earning', 'input', ['tax' => true]),
        ];
    }

    private function in(array $lines, array $over = []): array
    {
        return array_replace_recursive([
            'period' => ['from' => '2026-11-01', 'to' => '2026-11-30', 'days' => 30, 'month_days' => 30, 'cycle_no' => 1, 'cycles' => 1, 'statutory_applies' => true, 'tax_year_start' => '2026-04-01'],
            'employee' => ['no' => 'E1', 'name' => 'Test', 'fund' => 'epf', 'joined' => '2020-01-01', 'last' => null, 'exempt' => false, 'max_hours' => null],
            'employed_days' => 30, 'days_to_pay' => null, 'hours_to_pay' => null,
            'lines' => [], 'additions' => [], 'inputs' => [], 'system_amounts' => [], 'manual_vars' => [], 'manual_lines' => [],
            'components' => $this->components(), 'rates' => self::RATES, 'tax_slabs' => $this->slabs(), 'dividend_slabs' => null, 'own_rate' => null, 'rounding' => [2, 'half_up'],
        ], $over, ['lines' => $lines]);
    }

    private function m(string $amount, string $basis = 'monthly'): array
    {
        return ['amount' => $amount, 'basis' => $basis];
    }

    public function test_monthly_salary_with_epf_etf_and_no_tax(): void
    {
        $r = C::employee($this->in([1 => $this->m('100000'), 2 => $this->m('5000')]));
        $this->assertSame([], $r['errors']);
        $this->assertSame([], $r['warnings']);
        $x = $r['results'];
        $this->assertSame('105000.00', $x['gross']);
        $this->assertSame('8000.00', $x['statutory']['employee_fund']);
        $this->assertSame('12000.00', $x['employer']['fund']);
        $this->assertSame('3000.00', $x['employer']['etf']);
        $this->assertSame('0.00', $x['statutory']['apit']);
        $this->assertSame('105000.00', $x['bases']['tax_regular']);
        $this->assertSame('97000.00', $r['net']);
    }

    public function test_apit_second_band(): void
    {
        $r = C::employee($this->in([1 => $this->m('200000')]));
        $this->assertSame('3000.00', $r['results']['statutory']['apit']); // 200000 x 6% - 9000
        $this->assertSame('16000.00', $r['results']['statutory']['employee_fund']);
        $this->assertSame('181000.00', $r['net']);
    }

    public function test_calendar_day_proration_manual_and_joiner(): void
    {
        $c = $this->components();
        $c[1] = $this->comp('BASIC', 'earning', 'fixed', ['proration' => 'calendar_days', 'epf' => true, 'tax' => true]);
        $manual = C::employee($this->in([1 => $this->m('90000')], ['components' => $c, 'days_to_pay' => '15']));
        $this->assertSame('45000.00', $manual['results']['gross']);
        $full = C::employee($this->in([1 => $this->m('90000')], ['components' => $c]));
        $this->assertSame('90000.00', $full['results']['gross']);
        $joiner = C::employee($this->in([1 => $this->m('90000')], ['components' => $c, 'employed_days' => 19, 'employee' => ['joined' => '2026-11-12']]));
        $this->assertSame('57000.00', $joiner['results']['gross']); // 90000 x 19 / 30
        $this->assertTrue(str_contains(implode(' ', $joiner['warnings']), 'Table 5'));
    }

    public function test_daily_wage_needs_days(): void
    {
        $ok = C::employee($this->in([6 => $this->m('3000', 'daily'), 1 => $this->m('0')], ['days_to_pay' => '20']));
        $this->assertSame([], $ok['errors']);
        $this->assertSame('60000.00', $ok['results']['gross']);

        $missing = C::employee($this->in([6 => $this->m('3000', 'daily')]));
        $this->assertTrue(str_contains($missing['errors'][0], 'Days to pay are needed'));
        $this->assertNull($missing['net']);
    }

    public function test_hourly_with_hours_limit(): void
    {
        $r = C::employee($this->in([7 => $this->m('500', 'hourly')], ['hours_to_pay' => '250', 'employee' => ['max_hours' => '200']]));
        $this->assertSame('100000.00', $r['results']['gross']); // 200 x 500
        $this->assertTrue(str_contains($r['warnings'][0], 'hours limit'));
        $missing = C::employee($this->in([7 => $this->m('500', 'hourly')]));
        $this->assertTrue(str_contains($missing['errors'][0], 'Hours to pay are needed'));
    }

    public function test_formula_no_pay_reduces_epf_base(): void
    {
        $r = C::employee($this->in([1 => $this->m('90000'), 3 => ['amount' => null, 'basis' => 'monthly']], ['manual_vars' => ['LWP_DAYS' => '3']]));
        $this->assertSame([], $r['errors']);
        $this->assertSame('9000.00', $r['results']['deductions']); // 90000 / 30 x 3
        $this->assertSame('81000.00', $r['results']['bases']['fund']);
        $this->assertSame('6480.00', $r['results']['statutory']['employee_fund']);
        $this->assertSame('74520.00', $r['net']); // 90000 - 9000 - 6480
    }

    public function test_manual_lines(): void
    {
        $cut = C::employee($this->in([1 => $this->m('100000'), 2 => $this->m('5000')], ['manual_lines' => [['component_id' => 8, 'amount' => '1000', 'reason' => 'Pay cut']]]));
        $this->assertSame('1000.00', $cut['results']['deductions']);
        $this->assertSame('96000.00', $cut['net']);

        $adj = C::employee($this->in([1 => $this->m('100000')], ['manual_lines' => [['component_id' => 9, 'amount' => '5000', 'reason' => 'Adjustment']]]));
        $this->assertSame('105000.00', $adj['results']['bases']['fund']); // the manual earning counts for EPF like its component
        $this->assertSame('8400.00', $adj['results']['statutory']['employee_fund']);
        $this->assertSame('96600.00', $adj['net']);
    }

    public function test_loan_installments_are_deducted(): void
    {
        $r = C::employee($this->in([1 => $this->m('100000')], ['system_amounts' => [4 => '2500.50']]));
        $this->assertSame([], $r['errors']);
        $this->assertSame('2500.50', $r['results']['deductions']);
        $this->assertSame('89499.50', $r['net']); // 100000 - 8000 - 2500.50
    }

    public function test_installment_with_unusable_component_is_an_error(): void
    {
        $c = $this->components();
        $c[4]['v']['payment_timing'] = 'expense_claim';
        $r = C::employee($this->in([1 => $this->m('100000')], ['components' => $c, 'system_amounts' => [4 => '2500']]));
        $this->assertTrue(str_contains($r['errors'][0], 'cannot be deducted'));
    }

    public function test_lump_sum_and_expense_claim_are_left_out(): void
    {
        $c = $this->components();
        $c[2]['v']['payment_timing'] = 'expense_claim';
        $r = C::employee($this->in([1 => $this->m('100000'), 5 => ['amount' => null, 'basis' => 'monthly'], 2 => $this->m('5000')], ['components' => $c, 'inputs' => [5 => '50000']]));
        $this->assertSame('100000.00', $r['results']['gross']);
        $this->assertTrue(str_contains(implode(' ', $r['warnings']), 'lump sum'));
        $this->assertSame(1, count($r['results']['lines']));
    }

    public function test_cycle_rule_and_multi_cycle_warning(): void
    {
        $c = $this->components();
        $c[2]['v']['pay_cycle_rule'] = 'first_period';
        $r = C::employee($this->in([1 => $this->m('50000'), 2 => $this->m('5000')], ['components' => $c, 'period' => ['cycle_no' => 2, 'cycles' => 2]]));
        $this->assertSame('50000.00', $r['results']['gross']);
        $lines = array_column($r['results']['lines'], 'applies', 'code');
        $this->assertSame(false, $lines['TRANSPORT']);
        $this->assertSame(true, $lines['BASIC']);
        $this->assertTrue(str_contains(implode(' ', $r['warnings']), '2 times a month'));
        $this->assertTrue(C::cycleApplies('every_period', 2, 2));
        $this->assertFalse(C::cycleApplies('every_period', 2, 2, true));
        $this->assertTrue(C::cycleApplies('every_period', 1, 2, true));
        $this->assertTrue(C::cycleApplies('last_period', 2, 2));
        $this->assertFalse(C::cycleApplies('first_period', 2, 2));
    }

    public function test_negative_net_is_an_error(): void
    {
        $r = C::employee($this->in([1 => $this->m('1000')], ['manual_lines' => [['component_id' => 8, 'amount' => '5000', 'reason' => 'x']]]));
        $this->assertTrue(str_contains(implode(' ', $r['errors']), 'Net pay is negative'));
        $this->assertNull($r['net']);
    }

    public function test_exempt_employee_pays_no_epf_or_etf(): void
    {
        $r = C::employee($this->in([1 => $this->m('100000')], ['employee' => ['exempt' => true]]));
        $this->assertSame('0.00', $r['results']['statutory']['employee_fund']);
        $this->assertSame('0.00', $r['results']['employer']['etf']);
        $this->assertSame('100000.00', $r['net']);
    }

    public function test_cycle_without_statutory_deductions(): void
    {
        $r = C::employee($this->in([1 => $this->m('200000')], ['period' => ['statutory_applies' => false]]));
        $this->assertSame('0.00', $r['results']['statutory']['employee_fund']);
        $this->assertSame('0.00', $r['results']['statutory']['apit']);
        $this->assertSame('200000.00', $r['net']);
    }

    public function test_missing_rates_and_tax_table_block(): void
    {
        $r = C::employee($this->in([1 => $this->m('200000')], ['rates' => null, 'tax_slabs' => null]));
        $text = implode(' ', $r['errors']);
        $this->assertTrue(str_contains($text, 'rates are in force'));
        $this->assertTrue(str_contains($text, 'Table 1'));
        $this->assertNull($r['net']);
    }

    public function test_msps_member_uses_the_msps_base(): void
    {
        $c = $this->components();
        $c[1] = $this->comp('BASIC', 'earning', 'fixed', ['epf' => true, 'msps' => false, 'etf' => true, 'tax' => true]);
        $r = C::employee($this->in([1 => $this->m('100000')], ['components' => $c, 'employee' => ['fund' => 'msps']]));
        $this->assertSame('0.00', $r['results']['statutory']['employee_fund']);
        $this->assertSame('3000.00', $r['results']['employer']['etf']); // ETF applies to MSPS members too
    }

    public function test_own_contribution_rate(): void
    {
        $r = C::employee($this->in([1 => $this->m('100000')], ['own_rate' => '10']));
        $this->assertSame('10000.00', $r['results']['statutory']['employee_fund']);
        $this->assertSame('employee', $r['results']['statutory']['rate_source']);
    }

    public function test_variable_and_input_components(): void
    {
        $withInput = C::employee($this->in([10 => $this->m('4000'), 11 => ['amount' => null, 'basis' => 'monthly']], ['inputs' => [10 => '4500', 11 => '2000.25']]));
        $this->assertSame('6500.25', $withInput['results']['gross']);
        $noAmount = C::employee($this->in([10 => ['amount' => null, 'basis' => 'monthly']]));
        $this->assertSame('0.00', $noAmount['results']['gross']);
        $this->assertTrue(str_contains($noAmount['warnings'][0], 'No amount was entered'));
    }

    public function test_dividend_tax_and_missing_rate(): void
    {
        $c = $this->components();
        $c[11] = $this->comp('BONUSPAY', 'earning', 'input', ['tax' => true, 'tax_treatment' => 'dividend']);
        $slabs = [['over' => '0', 'up_to' => null, 'rate' => '15', 'fixed' => '0']];
        $r = C::employee($this->in([11 => ['amount' => null, 'basis' => 'monthly']], ['components' => $c, 'inputs' => [11 => '10000'], 'dividend_slabs' => $slabs]));
        $this->assertSame('1500.00', $r['results']['statutory']['dividend_tax']);
        $this->assertSame('8500.00', $r['net']);
        $this->assertSame('0.00', $r['results']['statutory']['apit']); // dividends never enter the APIT base
        $none = C::employee($this->in([11 => ['amount' => null, 'basis' => 'monthly']], ['components' => $c, 'inputs' => [11 => '10000']]));
        $this->assertTrue(str_contains(implode(' ', $none['errors']), 'dividend tax rate'));
    }

    public function test_no_salary_and_formula_errors(): void
    {
        $r = C::employee($this->in([]));
        $this->assertTrue(str_contains($r['errors'][0], 'No salary'));
        $bad = C::employee($this->in([1 => $this->m('90000'), 3 => ['amount' => null, 'basis' => 'monthly']], ['manual_vars' => ['LWP_DAYS' => '3'], 'period' => ['month_days' => 0]]));
        $this->assertTrue(str_contains(implode(' ', $bad['errors']), 'Division by zero'));
        $this->assertNull($bad['results']);
    }

    public function test_calculation_is_exact_with_rounding(): void
    {
        $c = $this->components();
        $c[1] = $this->comp('BASIC', 'earning', 'fixed', ['proration' => 'calendar_days', 'epf' => true, 'tax' => true]);
        $r = C::employee($this->in([1 => $this->m('10000')], ['components' => $c, 'days_to_pay' => '7']));
        $this->assertSame('2333.33', $r['results']['gross']); // 10000 x 7 / 30
        $this->assertSame('186.67', $r['results']['statutory']['employee_fund']); // 2333.33 x 8%
    }
}
