<?php

namespace App\Models;

use App\Models\Scopes\PayRunChildScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A one-off earning or deduction added by hand to one employee's pay in a run. The amount is encrypted and positive. */
class PayRunManualLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'encrypted', 'taxable_amount' => 'encrypted'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new PayRunChildScope);
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayComponent::class, 'pay_component_id');
    }
}
