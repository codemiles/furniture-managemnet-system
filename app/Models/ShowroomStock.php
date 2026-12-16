<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShowroomStock extends Model
{
    protected $table = 'showroom_stock';

    public const CREATED_AT = null;

    protected $fillable = [
        'product_id',
        'available_qty',
        'display_qty',
    ];

    protected function casts(): array
    {
        return [
            'available_qty' => 'integer',
            'display_qty' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductCatalog::class, 'product_id');
    }
}
