<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayRunDays;
use App\Payroll\PayRunInput;
use App\Payroll\PayRunStatus;
use PHPUnit\Framework\TestCase;

class PayRunRulesTest extends TestCase
{
    public function test_employed_days_full_period(): void
    {
        $this->assertSame(30, PayRunDays::employed('2026-11-01', '2026-11-30', '2020-01-01', null));
        $this->assertSame(30, PayRunDays::employed('2026-11-01', '2026-11-30', null, '2027-01-31'));
    }

    public function test_employed_days_joiner_and_leaver(): void
    {
        $this->assertSame(19, PayRunDays::employed('2026-11-01', '2026-11-30', '2026-11-12', null));
        $this->assertSame(20, PayRunDays::employed('2026-11-01', '2026-11-30', null, '2026-11-20'));
        $this->assertSame(1, PayRunDays::employed('2026-11-01', '2026-11-30', '2026-11-30', null));
    }

    public function test_employed_days_outside_period(): void
    {
        $this->assertSame(0, PayRunDays::employed('2026-11-01', '2026-11-30', '2026-12-01', null));
        $this->assertSame(0, PayRunDays::employed('2026-11-01', '2026-11-30', null, '2026-10-31'));
        $this->assertSame(0, PayRunDays::employed('2026-11-01', '2026-11-30', '2026-11-20', '2026-11-10'));
    }

    public function test_period_days_and_note(): void
    {
        $this->assertSame(15, PayRunDays::periodDays('2026-11-01', '2026-11-15'));
        $this->assertSame('Joined 12 Nov', PayRunDays::note('2026-11-01', '2026-11-30', '2026-11-12', null));
        $this->assertSame('Last day 20 Nov', PayRunDays::note('2026-11-01', '2026-11-30', null, '2026-11-20'));
        $this->assertNull(PayRunDays::note('2026-11-01', '2026-11-30', '2020-01-01', null));
    }

    public function test_days_and_hours_input(): void
    {
        $this->assertSame('12.00', PayRunInput::days('12', 30));
        $this->assertSame('12.50', PayRunInput::days(' 12.5 ', 30));
        $this->assertSame('0.00', PayRunInput::days('0', 30));
        $this->assertNull(PayRunInput::days('', 30));
        $this->assertFalse(PayRunInput::days('31', 30));
        $this->assertFalse(PayRunInput::days('-1', 30));
        $this->assertFalse(PayRunInput::days('1.234', 30));
        $this->assertFalse(PayRunInput::days('abc', 30));
        $this->assertSame('87.25', PayRunInput::hours('87.25'));
        $this->assertFalse(PayRunInput::hours('745'));
    }

    public function test_variable_input(): void
    {
        $this->assertSame('2', PayRunInput::variable('2'));
        $this->assertSame('2.5', PayRunInput::variable('02.5'));
        $this->assertSame('0', PayRunInput::variable('0'));
        $this->assertNull(PayRunInput::variable('  '));
        $this->assertFalse(PayRunInput::variable('-2'));
        $this->assertFalse(PayRunInput::variable('1.23456'));
    }

    public function test_status_rules(): void
    {
        foreach (['draft', 'calculated', 'reviewed'] as $s) {
            $this->assertTrue(PayRunStatus::canEdit($s));
            $this->assertTrue(PayRunStatus::canCancel($s));
        }
        foreach (['approved', 'locked', 'cancelled'] as $s) {
            $this->assertFalse(PayRunStatus::canEdit($s));
            $this->assertFalse(PayRunStatus::canCancel($s));
        }
        $this->assertTrue(PayRunStatus::canCalculate('reviewed'));
        $this->assertFalse(PayRunStatus::canCalculate('approved'));
        $this->assertTrue(PayRunStatus::canChangeAccount('approved'));
        $this->assertFalse(PayRunStatus::canChangeAccount('locked'));
        $this->assertTrue(PayRunStatus::canHold('locked'));
        $this->assertFalse(PayRunStatus::canHold('cancelled'));
        $this->assertSame('draft', PayRunStatus::afterEdit('calculated'));
        $this->assertSame('draft', PayRunStatus::afterEdit('reviewed'));
        $this->assertSame('draft', PayRunStatus::afterEdit('draft'));
        $this->assertSame('approved', PayRunStatus::afterEdit('approved'));
    }
}
