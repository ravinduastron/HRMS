<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayRunVariance as V;
use PHPUnit\Framework\TestCase;

class PayRunVarianceTest extends TestCase
{
    public function test_increase_above_threshold_is_flagged(): void
    {
        $r = V::compare('100000', '125400', '20', '1000');
        $this->assertSame('25400.00', $r['delta']);
        $this->assertSame('25.4', $r['pct']);
        $this->assertTrue($r['flagged']);
    }

    public function test_decrease_above_threshold_is_flagged(): void
    {
        $r = V::compare('100000', '75000', '20', '1000');
        $this->assertSame('-25000.00', $r['delta']);
        $this->assertSame('-25.0', $r['pct']);
        $this->assertTrue($r['flagged']);
    }

    public function test_change_inside_threshold_is_not_flagged(): void
    {
        $r = V::compare('100000', '110000', '20', '1000');
        $this->assertSame('10.0', $r['pct']);
        $this->assertFalse($r['flagged']);
        $this->assertFalse(V::compare('100000', '120000', '20', '1000')['flagged']); // exactly 20% is not above 20%
    }

    public function test_small_amounts_do_not_flag_on_percentage_alone(): void
    {
        $r = V::compare('1000', '1500', '20', '1000');
        $this->assertSame('50.0', $r['pct']);
        $this->assertFalse($r['flagged']); // 500 is below the 1000 minimum
        $this->assertTrue(V::compare('10000', '13000', '20', '1000')['flagged']);
    }

    public function test_previous_net_of_zero(): void
    {
        $r = V::compare('0', '50000', '20', '1000');
        $this->assertNull($r['pct']);
        $this->assertTrue($r['flagged']);
        $this->assertFalse(V::compare('0', '0', '20', '1000')['flagged']);
        $this->assertFalse(V::compare('0', '500', '20', '1000')['flagged']);
    }

    public function test_unchanged_and_rounding(): void
    {
        $r = V::compare('97000', '97000', '20', '1000');
        $this->assertSame('0.00', $r['delta']);
        $this->assertSame('0.0', $r['pct']);
        $this->assertFalse($r['flagged']);
        $this->assertSame('33.3', V::compare('3', '4', '20', '0')['pct']);
    }

    public function test_message_has_no_amounts(): void
    {
        $this->assertSame('Net pay is 25.4% higher than in PR-000012 (Oct 2026 · cycle 1).', V::message('25.4', 'PR-000012', 'Oct 2026 · cycle 1'));
        $this->assertSame('Net pay is 25.0% lower than in PR-000012 (Oct 2026 · cycle 1).', V::message('-25.0', 'PR-000012', 'Oct 2026 · cycle 1'));
        $this->assertSame('Net pay was zero in PR-000012 (Oct 2026 · cycle 1) and is not now.', V::message(null, 'PR-000012', 'Oct 2026 · cycle 1'));
    }
}
