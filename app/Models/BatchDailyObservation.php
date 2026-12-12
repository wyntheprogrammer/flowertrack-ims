<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'batch_id',
    'flower_id',
    'observation_date',
    'received_date',
    'storage_condition',
    'base_unit',
    'stems_per_bouquet',
    'stem_equivalent_opening_quantity',
    'stem_equivalent_spoiled_quantity',
    'opening_quantity',
    'spoiled_quantity',
    'released_quantity',
    'closing_quantity',
    'is_complete',
    'exclusion_reason',
    'source',
    'collected_by',
    'verified_at',
])]
class BatchDailyObservation extends Model
{
    protected $table = 'batch_daily_observations';

    // Convert database values into the appropriate PHP types.
    protected function casts(): array
    {
        return [
            'observation_date' => 'date',
            'received_date' => 'date',
            'opening_quantity' => 'integer',
            'stems_per_bouquet' => 'integer',
            'stem_equivalent_opening_quantity' => 'integer',
            'stem_equivalent_spoiled_quantity' => 'integer',
            'spoiled_quantity' => 'integer',
            'released_quantity' => 'integer',
            'closing_quantity' => 'integer',
            'is_complete' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    // The inventory batch this daily record belongs to.
    public function batch(): BelongsTo
    {
        return $this->belongsTo(InventoryBatch::class, 'batch_id');
    }

    // The flower associated with this daily record.
    public function flower(): BelongsTo
    {
        return $this->belongsTo(Flower::class);
    }
}
