<?php

namespace App\Models;

use App\Models\Scopes\PayRunChildScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An employee in a pay run. Results and net pay (calculation package) are encrypted. Changes are audited through PayRunService summaries. */
class PayRunEmployee extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_live' => 'boolean', 'on_hold' => 'boolean',
            'results' => 'encrypted:array', 'net_pay' => 'encrypted', 'errors' => 'array', 'warnings' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new PayRunChildScope);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayRun::class, 'pay_run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function manualVars(): HasMany
    {
        return $this->hasMany(PayRunManualVar::class);
    }

    public function manualLines(): HasMany
    {
        return $this->hasMany(PayRunManualLine::class)->orderBy('id');
    }
}
