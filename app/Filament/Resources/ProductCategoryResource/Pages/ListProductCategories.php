<?php

namespace App\Filament\Resources\ProductCategoryResource\Pages;

use App\Filament\Resources\ProductCategoryResource;
use App\Models\ProductCategory;
use App\Services\ActivityLogger;
use App\Support\ErpDate;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListProductCategories extends ListRecords
{
    protected static string $resource = ProductCategoryResource::class;

    protected static string $view = 'filament.resources.product-category-resource.pages.list-product-categories';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'name_asc')]
    public string $sort = 'name_asc';

    #[Url(except: 'all')]
    public string $statusTab = 'all';

    public function getTitle(): string
    {
        return 'Product Categories';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['name_asc', 'name_desc', 'most_models', 'newest'];
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'name_asc';
        $this->resetPage();
    }

    public function setStatusTab(string $tab): void
    {
        $allowed = ['all', 'active', 'archived'];
        $this->statusTab = in_array($tab, $allowed, true) ? $tab : 'all';
        $this->resetPage();
    }

    public function canCreateCategory(): bool
    {
        return auth()->user()?->can('create', ProductCategory::class) ?? false;
    }

    public function canManageRows(): bool
    {
        return (bool) auth()->user()?->isAdminTier();
    }

    public function toggleActive(int $categoryId): void
    {
        abort_unless($this->canManageRows(), 403);

        $record = ProductCategory::query()->findOrFail($categoryId);
        $record->update(['is_active' => ! $record->is_active]);

        app(ActivityLogger::class)->log(
            'CATEGORY_STATUS_CHANGED',
            "Set category [{$record->name}] active status to ".($record->is_active ? 'active' : 'archived').'.',
            auth()->user(),
            'product_category',
            $record->id
        );

        Notification::make()
            ->success()
            ->title($record->is_active ? 'Category activated' : 'Category archived')
            ->send();
    }

    public function getSortLabel(): string
    {
        return match ($this->sort) {
            'name_desc' => 'Name Z–A',
            'most_models' => 'Most models',
            'newest' => 'Newest',
            default => 'Name A–Z',
        };
    }

    /**
     * @return array{all: int, active: int, archived: int}
     */
    public function getStatusCounts(): array
    {
        $baseQuery = $this->baseCategoryQuery();

        if (! $this->canManageRows()) {
            $activeCount = (clone $baseQuery)->count();

            return [
                'all' => $activeCount,
                'active' => $activeCount,
                'archived' => 0,
            ];
        }

        $activeCount = (clone $baseQuery)->where('is_active', true)->count();
        $archivedCount = (clone $baseQuery)->where('is_active', false)->count();

        return [
            'all' => $activeCount + $archivedCount,
            'active' => $activeCount,
            'archived' => $archivedCount,
        ];
    }

    public function getCategories(): LengthAwarePaginator
    {
        $query = $this->baseCategoryQuery();

        if ($this->statusTab === 'active') {
            $query->where('is_active', true);
        } elseif ($this->statusTab === 'archived') {
            $query->where('is_active', false);
        }

        $search = trim($this->search);
        if ($search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }

        match ($this->sort) {
            'name_desc' => $query->orderByDesc('name'),
            'most_models' => $query->orderByDesc('products_count')->orderBy('name'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->orderBy('name'),
        };

        return $query->paginate(50);
    }

    public function formatCreatedDate(ProductCategory $category): string
    {
        if (! $category->created_at) {
            return '';
        }

        return ErpDate::toDhaka($category->created_at)->format('d M Y');
    }

    protected function baseCategoryQuery(): Builder
    {
        return ProductCategoryResource::getEloquentQuery();
    }
}
