<?php

namespace App\Models\Scopes;

use App\Models\PayRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Everything that belongs to a pay run is visible only if the run is (PayRun's own scheme scope applies inside the sub-query). */
class PayRunChildScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (SchemeScope::restricts()) {
            $builder->whereIn($model->qualifyColumn('pay_run_id'), PayRun::query()->select('id'));
        }
    }
}
