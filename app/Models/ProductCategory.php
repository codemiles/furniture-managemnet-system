<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductCategory extends Model
{
    protected $fillable = [
        'name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(ProductCatalog::class, 'category', 'name');
    }

    public function activeProducts(): HasMany
    {
        return $this->hasMany(ProductCatalog::class, 'category', 'name')
            ->where('is_active', true);
    }
}
