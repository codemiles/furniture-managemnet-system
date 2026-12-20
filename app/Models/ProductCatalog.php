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

    protected static function booted(): void
    {
        // Model Name is no longer entered in the form: fall back to the Model Code
        // so invoices, order snapshots and lists always have a display name.
        static::saving(function (ProductCatalog $product): void {
            $code = trim((string) $product->model_code);
            $name = trim((string) $product->model_name);
            $originalCode = trim((string) $product->getOriginal('model_code'));

            if ($name === '' || ($product->isDirty('model_code') && $name === $originalCode)) {
                $product->model_name = $code;
            }
        });
    }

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
