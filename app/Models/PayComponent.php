<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayComponent extends Model
{
    use Auditable;

    public const TYPES = [
        'earning' => 'Earning', 'non_cash' => 'Non Cash', 'deduction' => 'Deduction',
        'employer_contribution' => 'Employer contribution', 'info' => 'Information only',
    ];

    /** Types that add to pay. Non Cash is calculated exactly like an earning; it is only shown separately. */
    public const EARNING_TYPES = ['earning', 'non_cash'];

    /** Types that move money or tax in a pay run. */
    public const PAY_TYPES = ['earning', 'non_cash', 'deduction'];

    /** Calculation methods whose amount somebody types in, so a fixed taxable amount can be typed with it. */
    public const TAXABLE_AMOUNT_METHODS = ['fixed', 'variable', 'input'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'show_on_payslip' => 'boolean'];
    }

    public function auditLabel(): string
    {
        return "{$this->code} {$this->name}";
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(PayComponentGroup::class, 'pay_component_group_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(PayComponentVersion::class)->orderByDesc('effective_from');
    }

    /** The version in force on $date (default today). */
    public function current(?Carbon $date = null): ?PayComponentVersion
    {
        $date = ($date ?? today())->copy()->startOfDay();

        return $this->loadMissing('versions')->versions
            ->first(fn ($v) => $v->approval_status === 'approved' && $v->effective_from->lte($date));
    }

    /**
     * Can a fixed taxable amount be entered (on screens, in the Excel sheets, in salary set-up)? Only when the component is taxable, carries an amount
     * AND its taxable part is set to "Fixed taxable amount". A component whose taxable part is a percentage gets no taxable input: the percentage is used.
     * Looks at the version in force on $date (else the newest).
     */
    public function allowsTaxableAmount(?Carbon $date = null): bool
    {
        $v = ($date ? $this->current($date) : null) ?? $this->latestVersion();

        return $v !== null && $v->tax_applicable && in_array($v->calc_method, self::TAXABLE_AMOUNT_METHODS, true)
            && ($v->taxable_basis ?? 'percentage') === 'amount';
    }

    /** The newest approved version, even if it starts in the future. */
    public function latestVersion(): ?PayComponentVersion
    {
        return $this->loadMissing('versions')->versions->first(fn ($v) => $v->approval_status === 'approved');
    }
}
