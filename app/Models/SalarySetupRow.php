<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One staged employee of a salary set-up. `data` holds amounts, so it is encrypted. */
class SalarySetupRow extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array', 'errors' => 'array', 'warnings' => 'array'];
    }
}
