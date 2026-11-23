<?php

namespace Tests\Unit\Payroll;

use App\Payroll\ExpenseClaim;
use PHPUnit\Framework\TestCase;

class ExpenseClaimTest extends TestCase
{
    public function test_full_period_is_not_prorated(): void
    {
        $r = ExpenseClaim::prorate('30000', '2026-11-01', '2026-11-30', '2020-01-01', null);
        $this->assertSame('30000.00', $r['amount']);
        $this->assertSame(30, $r['days']);
    }

    public function test_joiner_is_prorated(): void
    {
        $r = ExpenseClaim::prorate('30000', '2026-11-01', '2026-11-30', '2026-11-16', null);
        $this->assertSame(15, $r['days']);
        $this->assertSame('15000.00', $r['amount']);
    }

    public function test_leaver_is_prorated(): void
    {
        $r = ExpenseClaim::prorate('30000', '2026-11-01', '2026-11-30', null, '2026-11-10');
        $this->assertSame(10, $r['days']);
        $this->assertSame('10000.00', $r['amount']);
    }

    public function test_left_before_the_period_gets_nothing(): void
    {
        $r = ExpenseClaim::prorate('30000', '2026-11-01', '2026-11-30', null, '2026-10-20');
        $this->assertSame(0, $r['days']);
        $this->assertSame('0.00', $r['amount']);
    }
}
