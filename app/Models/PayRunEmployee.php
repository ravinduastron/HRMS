<?php

namespace App\Models;

use App\Models\Scopes\PayRunChildScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** An employee in a pay run. Results and net pay are encrypted. Once the run is approved only the payment hold can change. */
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

        static::updating(function (self $m) {
            if (! array_diff(array_keys($m->getDirty()), ['on_hold', 'updated_at'])) {
                return;
            }
            $status = PayRun::withoutGlobalScopes()->whereKey($m->pay_run_id)->value('status');
            if (in_array($status, ['approved', 'locked'], true)) {
                throw new LogicException('The results of an approved or locked pay run cannot change. Only the payment hold can.');
            }
        });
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
