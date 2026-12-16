<?php

namespace App\Services;

use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CatalogCacheService
{
    private const CATALOG_KEY = 'erp_cache:active_catalog_v1';

    private const ALL_CATALOG_KEY = 'erp_cache:all_catalog_v1';

    private const CATEGORIES_KEY = 'erp_cache:active_categories_v1';

    /**
     * @return Collection<int, ProductCatalog>
     */
    public static function activeProducts(): Collection
    {
        return Cache::remember(self::CATALOG_KEY, 300, static function (): Collection {
            return ProductCatalog::query()
                ->select(['id', 'model_code', 'model_name', 'category', 'standard_price', 'thumbnail_url', 'is_active'])
                ->where('is_active', true)
                ->orderBy('model_name')
                ->get();
        });
    }

    /**
     * @return Collection<int, ProductCatalog>
     */
    public static function allProductsCompact(): Collection
    {
        return Cache::remember(self::ALL_CATALOG_KEY, 300, static function (): Collection {
            return ProductCatalog::query()
                ->select(['id', 'model_code', 'model_name', 'category', 'standard_price', 'thumbnail_url', 'is_active'])
                ->orderByDesc('is_active')
                ->orderBy('model_code')
                ->get();
        });
    }

    /**
     * @return array<string, string>
     */
    public static function activeCategoryOptions(): array
    {
        return Cache::remember(self::CATEGORIES_KEY, 300, static function (): array {
            return ProductCategory::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->pluck('name', 'name')
                ->all();
        });
    }

    public static function flush(): void
    {
        Cache::forget(self::CATALOG_KEY);
        Cache::forget(self::ALL_CATALOG_KEY);
        Cache::forget(self::CATEGORIES_KEY);
    }
}
