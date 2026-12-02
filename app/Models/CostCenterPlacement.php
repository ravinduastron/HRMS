<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cost center allocated to a group node. Node path + cost center = the full path an employee is assigned to. Never deleted, only deactivated. */
class CostCenterPlacement extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function auditLabel(): string
    {
        return "placement #{$this->id}";
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(CostCenterNode::class, 'node_id');
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }
}
