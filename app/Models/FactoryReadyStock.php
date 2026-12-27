<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FactoryReadyStock extends Model
{
    protected $table = 'factory_ready_stock';

    protected $fillable = [
        'product_id',
        'ready_qty',
        'wood_type',
        'polish_color',
        'notes',
        'updated_by_id',
    ];

    protected function casts(): array
    {
        return [
            'ready_qty' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductCatalog::class, 'product_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }
}
