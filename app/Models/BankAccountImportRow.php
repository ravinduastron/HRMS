<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One staged row of an upload. `data` holds the account number until the upload is closed, so it is encrypted. */
class BankAccountImportRow extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array', 'errors' => 'array', 'warnings' => 'array'];
    }
}
