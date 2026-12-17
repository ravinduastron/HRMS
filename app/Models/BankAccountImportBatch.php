<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccountImportBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['applied_at' => 'datetime'];
    }

    public function auditLabel(): string
    {
        return "Bank account upload #{$this->id} ({$this->file_name})";
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(Scheme::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(BankAccountImportRow::class)->orderBy('row_no');
    }
}
