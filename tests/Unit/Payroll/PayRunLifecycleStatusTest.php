<?php

namespace Tests\Unit\Payroll;

use App\Payroll\PayRunStatus;
use PHPUnit\Framework\TestCase;

class PayRunLifecycleStatusTest extends TestCase
{
    public function test_each_step_needs_the_right_status(): void
    {
        $this->assertTrue(PayRunStatus::canReview('calculated'));
        $this->assertFalse(PayRunStatus::canReview('draft'));
        $this->assertTrue(PayRunStatus::canApprove('reviewed'));
        $this->assertFalse(PayRunStatus::canApprove('calculated'));
        $this->assertTrue(PayRunStatus::canLock('approved'));
        $this->assertFalse(PayRunStatus::canLock('reviewed'));
    }

    public function test_required_status_per_step(): void
    {
        $this->assertSame('calculated', PayRunStatus::requiredFor('review'));
        $this->assertSame('reviewed', PayRunStatus::requiredFor('approve'));
        $this->assertSame('approved', PayRunStatus::requiredFor('lock'));
        $this->assertNull(PayRunStatus::requiredFor('nonsense'));
    }

    public function test_approved_and_locked_runs_are_not_editable_or_cancellable(): void
    {
        foreach (['approved', 'locked'] as $s) {
            $this->assertFalse(PayRunStatus::canEdit($s));
            $this->assertFalse(PayRunStatus::canCancel($s));
            $this->assertFalse(PayRunStatus::canCalculate($s));
            $this->assertTrue(PayRunStatus::canHold($s));
        }
        $this->assertTrue(PayRunStatus::canChangeAccount('approved'));
        $this->assertFalse(PayRunStatus::canChangeAccount('locked'));
    }
}
