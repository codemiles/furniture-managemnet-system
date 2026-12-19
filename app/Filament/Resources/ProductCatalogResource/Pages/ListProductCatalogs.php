<?php

namespace App\Filament\Resources\ProductCatalogResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\ProductCatalogResource;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Services\ActivityLogger;
use App\Services\ImageOptimizationService;
use App\Support\ErpMoney;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Url;

class ListProductCatalogs extends ListRecords
{
    protected static string $resource = ProductCatalogResource::class;

    protected static string $view = 'filament.resources.product-catalog-resource.pages.list-product-catalogs';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'name_asc')]
    public string $sort = 'name_asc';

    #[Url(except: '')]
    public string $category = '';

    #[Url(except: 'active')]
    public string $statusFilter = 'active';

    public function getTitle(): string
    {
        return 'Product Models';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['name_asc', 'price_asc', 'price_desc', 'newest'];
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'name_asc';
        $this->resetPage();
    }

    public function setCategory(string $category): void
    {
        $this->category = trim($category);
        $this->resetPage();
    }

    public function setStatusFilter(string $status): void
    {
        if (! $this->canManageRows()) {
            $this->statusFilter = 'active';

            return;
        }

        $allowed = ['active', 'archived', 'all'];
        $this->statusFilter = in_array($status, $allowed, true) ? $status : 'active';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->category = '';
        $this->statusFilter = 'active';
        $this->sort = 'name_asc';
        $this->resetPage();
    }

    public function canCreateModel(): bool
    {
        return auth()->user()?->can('create', ProductCatalog::class) ?? false;
    }

    public function canManageRows(): bool
    {
        return (bool) auth()->user()?->isAdminTier();
    }

    public function canSeePrice(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) !== true;
    }

    public function getActiveFilterCount(): int
    {
        $count = 0;

        if ($this->canManageRows() && $this->statusFilter !== 'active') {
            $count++;
        }

        return $count;
    }

    public function hasActiveSearchOrFilter(): bool
    {
        return trim($this->search) !== ''
            || $this->category !== ''
            || ($this->canManageRows() && $this->statusFilter !== 'active');
    }

    public function getSortLabel(): string
    {
        return match ($this->sort) {
            'price_asc' => 'Price low–high',
            'price_desc' => 'Price high–low',
            'newest' => 'Newest',
            default => 'Name A–Z',
        };
    }

    public function toggleActive(int $modelId): void
    {
        abort_unless($this->canManageRows(), 403);

        $record = ProductCatalog::query()->findOrFail($modelId);
        $record->update(['is_active' => ! $record->is_active]);

        app(ActivityLogger::class)->log(
            'CATALOG_STATUS_CHANGED',
            "Set model [{$record->model_code}] active status to ".($record->is_active ? 'active' : 'archived').'.',
            auth()->user(),
            'products_catalog',
            $record->id
        );

        Notification::make()
            ->success()
            ->title($record->is_active ? 'Model activated' : 'Model archived')
            ->send();
    }

    /**
     * Active category chips with live counts for the current status filter.
     *
     * @return array<int, array{name: string, label: string, count: int}>
     */
    public function getCategoryChips(): array
    {
        $statusQuery = $this->applyStatusScope($this->baseModelQuery());

        $countsByCategory = (clone $statusQuery)
            ->selectRaw('category, COUNT(*) as aggregate')
            ->groupBy('category')
            ->pluck('aggregate', 'category')
            ->all();

        $totalCount = (int) array_sum($countsByCategory);

        $chips = [
            [
                'name' => '',
                'label' => 'All',
                'count' => $totalCount,
            ],
        ];

        $activeCategories = ProductCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name');

        foreach ($activeCategories as $catName) {
            $chips[] = [
                'name' => (string) $catName,
                'label' => (string) $catName,
                'count' => (int) ($countsByCategory[$catName] ?? 0),
            ];
        }

        return $chips;
    }

    public function getModels(): LengthAwarePaginator
    {
        $query = $this->applyStatusScope($this->baseModelQuery());

        if ($this->category !== '') {
            $query->where('category', $this->category);
        }

        $search = trim($this->search);
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('model_name', 'like', '%'.$search.'%')
                    ->orWhere('model_code', 'like', '%'.$search.'%');
            });
        }

        $effectiveSort = (! $this->canSeePrice() && in_array($this->sort, ['price_asc', 'price_desc'], true))
            ? 'name_asc'
            : $this->sort;

        match ($effectiveSort) {
            'price_asc' => $query->orderBy('standard_price')->orderBy('model_name'),
            'price_desc' => $query->orderByDesc('standard_price')->orderBy('model_name'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->orderBy('model_name')->orderBy('model_code'),
        };

        return $query->paginate(50);
    }

    public function thumbnailSrc(ProductCatalog $model): ?string
    {
        $raw = trim((string) ($model->thumbnail_url ?? ''));
        if ($raw === '') {
            return null;
        }

        $clean = ltrim($raw, '/');
        $thumb = ImageOptimizationService::thumbnailPathFor($clean);

        if (Storage::disk('public')->exists($thumb)) {
            return '/storage/'.$thumb;
        }

        return '/storage/'.$clean;
    }

    public function formatPrice(ProductCatalog $model): string
    {
        return ErpMoney::format($model->standard_price);
    }

    protected function baseModelQuery(): Builder
    {
        return ProductCatalogResource::getEloquentQuery();
    }

    protected function applyStatusScope(Builder $query): Builder
    {
        if (! $this->canManageRows()) {
            return $query->where('is_active', true);
        }

        return match ($this->statusFilter) {
            'archived' => $query->where('is_active', false),
            'all' => $query,
            default => $query->where('is_active', true),
        };
    }
}
