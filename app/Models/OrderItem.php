<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'product_id',
        'model_code_snapshot',
        'model_name_snapshot',
        'quantity',
        'unit_price',
        'line_total',
        'wood_type',
        'polish_color',
        'size_type',
        'custom_size',
        'custom_notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductCatalog::class, 'product_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(OrderAttachment::class, 'order_item_id');
    }

    public function displaySize(): ?string
    {
        if ($this->size_type === 'Custom') {
            return filled($this->custom_size) ? (string) $this->custom_size : 'Custom';
        }

        if ($this->size_type === 'Regular') {
            return 'Regular';
        }

        return null;
    }
}
