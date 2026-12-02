<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cost center: one row per real cost center, with a unique code (e.g. "Detailmen & Salesmen").
 * It is placed under one or more group nodes of the tree (see CostCenterPlacement). Never deleted, only deactivated. The code cannot change.
 */
class CostCenter extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function auditLabel(): string
    {
        return "{$this->code} {$this->name}";
    }

    public function placements(): HasMany
    {
        return $this->hasMany(CostCenterPlacement::class);
    }
}
