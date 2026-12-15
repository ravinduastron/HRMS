<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Scopes\SalaryStructureScope;
use App\Payroll\PayRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One pay run: a scheme, a stored pay period and a set of employees. Visible only for the schemes the user may see. Holds no amounts itself. */
class PayRun extends Model
{
    use Auditable;

    protected $guarded = [];

    /** The summary holds totals: encrypted at rest, and never in the audit log. */
    protected array $auditHidden = ['calc_summary'];

    protected function casts(): array
    {
        return [
            'calculated_at' => 'datetime', 'reviewed_at' => 'datetime', 'approved_at' => 'datetime',
            'locked_at' => 'datetime', 'cancelled_at' => 'datetime', 'calc_summary' => 'encrypted:array',
            'account_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new SalaryStructureScope); // filters on scheme_id
    }

    public function label(): string
    {
        return 'PR-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function auditLabel(): string
    {
        return $this->label();
    }

    public function isEditable(): bool
    {
        return PayRunStatus::canEdit($this->status);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayPeriod::class, 'pay_period_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(PayRunEmployee::class);
    }
}
