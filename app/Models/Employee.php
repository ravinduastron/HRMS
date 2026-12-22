<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Scopes\SchemeScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Master record synced from MiHCM. Future modules (bank accounts, salary...) should hold `employee_id`
 * (FK to employees.id) and be exposed here as relationships, e.g. bankAccounts(), salaries().
 */
class Employee extends Model
{
    use Auditable;

    protected $guarded = [];

    protected array $auditHidden  = ['nic_no', 'tin_no'];
    protected array $auditExclude = ['last_synced_at'];

    protected static function booted(): void
    {
        static::addGlobalScope(new SchemeScope);

        // Provident fund follows the scheme's default when an employee is created or moves to another scheme,
        // unless the fund was set by hand (provident_fund_override). Changes to a scheme's default are applied by ProvidentFundService.
        static::saving(function (self $e) {
            if ($e->provident_fund_override || ! $e->scheme_id) {
                return;
            }
            if ($e->exists && ! $e->isDirty('scheme_id')) {
                return;
            }
            $fund = Scheme::whereKey($e->scheme_id)->value('default_fund');
            if ($fund) {
                $e->provident_fund = $fund;
            }
        });
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    protected function casts(): array
    {
        return [
            'birthday' => 'date', 'date_joined' => 'date', 'contract_expiry_date' => 'date',
            'resigned_date' => 'date', 'resignation_effect_date' => 'date', 'last_working_date' => 'date',
            'mihcm_active' => 'boolean', 'mihcm_deleted' => 'boolean',
            'is_active' => 'boolean', 'is_payroll_active' => 'boolean', 'provident_fund_override' => 'boolean',
            'mihcm_org_structure' => 'array',
            'first_synced_at' => 'datetime', 'last_synced_at' => 'datetime',
        ];
    }

    public function auditLabel(): string
    {
        return trim(($this->employee_no ?? '').' '.($this->full_name ?? $this->display_name ?? ''));
    }

    public function syncChanges(): HasMany
    {
        return $this->hasMany(EmployeeSyncChange::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }

    public function salaryVersions(): HasMany
    {
        return $this->hasMany(EmployeeSalaryVersion::class);
    }

    public function activeBankAccount(): HasOne
    {
        return $this->hasOne(BankAccount::class)->payable();
    }

    /** Employees that should be included when payroll runs. */
    public function scopePayrollEligible(Builder $q): Builder
    {
        return $q->where('is_active', true)->where('is_payroll_active', true);
    }

    public function scopeFilter(Builder $q, array $f): Builder
    {
        return $q
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('employee_no', 'like', "%{$s}%")->orWhere('full_name', 'like', "%{$s}%")
                ->orWhere('display_name', 'like', "%{$s}%")->orWhere('nic_no', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")))
            ->when(($f['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($f['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when(($f['payroll'] ?? null) === 'active', fn ($q) => $q->where('is_payroll_active', true))
            ->when(($f['payroll'] ?? null) === 'inactive', fn ($q) => $q->where('is_payroll_active', false))
            ->when($f['scheme'] ?? null, fn ($q, $s) => $q->where('scheme_id', $s))
            ->when($f['department'] ?? null, fn ($q, $d) => $q->where('department', $d));
    }

    /**
     * Every way the same NIC can be written: upper-cased, and both the old (9 digits + V/X) and the new (12 digits) format,
     * so a person who rejoined with the other format is still found.
     */
    public static function nicVariants(?string $nic): array
    {
        $nic = strtoupper(preg_replace('/[\s\-]/', '', (string) $nic));
        if ($nic === '') {
            return [];
        }
        $variants = [$nic];
        if (preg_match('/^(\d{2})(\d{3})(\d{4})[VX]$/', $nic, $m)) {
            $variants[] = '19'.$m[1].$m[2].'0'.$m[3];            // 912345678V -> 199123456780
        } elseif (preg_match('/^19(\d{2})(\d{3})0(\d{4})$/', $nic, $m)) {
            $variants[] = $m[1].$m[2].$m[3].'V';                  // 199123456780 -> 912345678V
            $variants[] = $m[1].$m[2].$m[3].'X';
        }

        return $variants;
    }

    /**
     * Other employee records with the same NIC (someone who left and rejoined gets a new record), oldest first.
     * Goes through the scheme scope, so records of schemes the user cannot see are not listed.
     */
    public function sameNicEmployments(): Collection
    {
        $variants = self::nicVariants($this->nic_no);
        if (! $variants) {
            return new Collection;
        }

        return static::query()->whereKeyNot($this->getKey())->whereIn('nic_no', $variants)
            ->orderBy('date_joined')->orderBy('id')->get();
    }

    /** True once the employment has ended: removed or inactive in MiHCM, or the last working day has passed. */
    public function getEmploymentEndedAttribute(): bool
    {
        return $this->mihcm_deleted || ! $this->mihcm_active
            || ($this->last_working_date !== null && $this->last_working_date->lt(today()));
    }

    public function getFullAddressAttribute(): string
    {
        return collect([$this->permanent_address_1, $this->permanent_address_2, $this->permanent_address_3,
            $this->permanent_district, $this->permanent_postal_code, $this->permanent_country])->filter()->implode(', ');
    }

    public function getMihcmStatusAttribute(): string
    {
        return $this->mihcm_deleted ? 'Removed' : ($this->mihcm_active ? 'Active' : 'Inactive');
    }
}
