<?php

namespace App\Models;

use App\Models\Scopes\PayRunChildScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One hold or release of an employee's payment in a run. Immutable. */
class PayRunHold extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope(new PayRunChildScope);
        static::updating(fn () => throw new LogicException('Hold history is immutable.'));
        static::deleting(fn () => throw new LogicException('Hold history cannot be deleted.'));
    }
}
