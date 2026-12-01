<?php

namespace App\Payroll;

/** Pay run lifecycle rules. Plain strings in, plain values out: no database, no framework. */
final class PayRunStatus
{
    public const ALL = ['draft' => 'Draft', 'calculated' => 'Calculated', 'reviewed' => 'Reviewed', 'approved' => 'Approved', 'locked' => 'Locked', 'cancelled' => 'Cancelled'];

    /** Employees, days, hours, variables and manual lines can change only before approval. */
    public const EDITABLE = ['draft', 'calculated', 'reviewed'];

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
