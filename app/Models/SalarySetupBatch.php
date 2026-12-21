<?php

namespace App\Models;

use App\Models\Scopes\SalaryStructureScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bulk initial salary set-up (structure + starting amounts) for one scheme: staged, reviewed, then applied. Visible for the schemes the user may see. */
class SalarySetupBatch extends Model
{
    public const STATUSES = ['staged' => 'Awaiting confirmation', 'applied' => 'Applied', 'discarded' => 'Discarded'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'applied_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new SalaryStructureScope); // filters on scheme_id
    }

    public function auditLabel(): string
    {
        return "Salary set-up #{$this->id}";
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(SalarySetupRow::class, 'salary_setup_batch_id')->orderBy('row_no')->orderBy('id');
    }
}
