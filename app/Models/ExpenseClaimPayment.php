<?php

namespace App\Models;

use App\Models\Scopes\EmployeeSalaryScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One employee's expense claim of one pay period, marked as paid. Total and lines (a snapshot) are encrypted. Immutable. Visible only for employees the user can see. */
class ExpenseClaimPayment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['total' => 'encrypted', 'lines' => 'encrypted:array', 'paid_on' => 'date', 'approved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new EmployeeSalaryScope);
        static::updating(fn () => throw new LogicException('An expense claim payment cannot be edited.'));
        static::deleting(fn () => throw new LogicException('An expense claim payment cannot be deleted.'));
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayPeriod::class, 'pay_period_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
