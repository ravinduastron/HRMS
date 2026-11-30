<?php

namespace App\Models;

use App\Models\Scopes\PayRunChildScope;
use Illuminate\Database\Eloquent\Model;

/** A value typed by hand for one employee in a run (LWP_DAYS, OT_HOURS...) in place of attendance. */
class PayRunManualVar extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope(new PayRunChildScope);
    }
}
