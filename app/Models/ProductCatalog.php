<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProductCatalog extends Model
{
    protected $table = 'products_catalog';

    protected $fillable = [
        'model_code',
        'model_name',
        'category',
        'standard_price',
        'default_wood_type',
        'default_polish_color',
        'thumbnail_url',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'standard_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function showroomStock(): HasOne
    {
        return $this->hasOne(ShowroomStock::class, 'product_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'product_id');
    }
}
