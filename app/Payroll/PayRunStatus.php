<?php

namespace App\Payroll;

/** Pay run lifecycle rules. Plain strings in, plain values out: no database, no framework. */
final class PayRunStatus
{
    public const ALL = ['draft' => 'Draft', 'calculated' => 'Calculated', 'reviewed' => 'Reviewed', 'approved' => 'Approved', 'locked' => 'Locked', 'cancelled' => 'Cancelled'];

    /** Employees, days, hours, variables and manual lines can change only before approval. */
    public const EDITABLE = ['draft', 'calculated', 'reviewed'];

    /** The step that moves a run on from each status. */
    public const STEP_FROM = ['calculated' => 'review', 'reviewed' => 'approve', 'approved' => 'lock'];

    public static function canEdit(string $status): bool
    {
        return in_array($status, self::EDITABLE, true);
    }

    /** Calculating (and recalculating) is possible until approval. Manual entries are kept. */
    public static function canCalculate(string $status): bool
    {
        return self::canEdit($status);
    }

    public static function canCancel(string $status): bool
    {
        return self::canEdit($status);
    }

    public static function canReview(string $status): bool
    {
        return $status === 'calculated';
    }

    public static function canApprove(string $status): bool
    {
        return $status === 'reviewed';
    }

    public static function canLock(string $status): bool
    {
        return $status === 'approved';
    }

    /** The status a step needs the run to be in: review, approve or lock. */
    public static function requiredFor(string $step): ?string
    {
        return array_search($step, self::STEP_FROM, true) ?: null;
    }

    /** The paying account can change until the run is locked. */
    public static function canChangeAccount(string $status): bool
    {
        return self::canEdit($status) || $status === 'approved';
    }

    /** A hold only affects payment, so it is possible at any time except on a cancelled run (also after lock). */
    public static function canHold(string $status): bool
    {
        return $status !== 'cancelled' && isset(self::ALL[$status]);
    }

    /** A change to a calculated or reviewed run makes the calculation out of date: it goes back to draft. */
    public static function afterEdit(string $status): string
    {
        return in_array($status, ['calculated', 'reviewed'], true) ? 'draft' : $status;
    }
}
