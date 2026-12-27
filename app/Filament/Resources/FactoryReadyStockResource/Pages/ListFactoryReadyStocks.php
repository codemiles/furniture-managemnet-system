<?php

namespace App\Filament\Resources\FactoryReadyStockResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\FactoryReadyStockResource;
use App\Models\FactoryReadyStock;
use App\Models\ProductCatalog;
use App\Models\StockMovement;
use App\Services\ImageOptimizationService;
use App\Services\InventoryService;
use App\Support\ErpDate;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Attributes\Url;

class ListFactoryReadyStocks extends ListRecords
{
    protected static string $resource = FactoryReadyStockResource::class;

    protected static string $view = 'filament.resources.factory-ready-stock-resource.pages.list-factory-ready-stocks';

    public const LOW_STOCK_MAX = 2;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'recently_updated')]
    public string $sort = 'recently_updated';

    #[Url(except: 'all')]
    public string $statusChip = 'all';

    // Add Ready Stock modal state (Factory Manager only)
    public bool $addModalOpen = false;

    public ?int $addProductId = null;

    public string $addModelSearch = '';

    public int $addQuantity = 1;

    public string $addWoodType = '';

    public string $addPolishColor = '';

    public string $addNotes = '';

    // Reduce / Dispatch modal state (Factory Manager only)
    public bool $reduceModalOpen = false;

    public ?int $reduceProductId = null;

    public int $reduceQuantity = 1;

    public string $reduceNotes = '';

    // Movement History detail sheet
    public ?int $detailStockId = null;

    public function getTitle(): string
    {
        return 'Factory Ready Stock';
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setStatusChip(string $chip): void
    {
        $allowed = ['all', 'in_stock', 'low_stock', 'out_of_stock'];
        $this->statusChip = in_array($chip, $allowed, true) ? $chip : 'all';
        $this->resetPage();
    }

    public function setSort(string $sort): void
    {
        $allowed = ['recently_updated', 'name_asc', 'highest_stock', 'lowest_stock'];
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'recently_updated';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusChip = 'all';
        $this->sort = 'recently_updated';
        $this->resetPage();
    }

    public function canManageStock(): bool
    {
        return auth()->user()?->isRole(UserRole::FactoryManager) === true;
    }

    public function hasActiveSearch(): bool
    {
        return trim($this->search) !== '';
    }

    public function getSortLabel(): string
    {
        return match ($this->sort) {
            'name_asc' => 'Name A–Z',
            'highest_stock' => 'Most ready first',
            'lowest_stock' => 'Lowest ready first',
            default => 'Recently updated',
        };
    }

    public function openAddStock(?int $productId = null): void
    {
        abort_unless($this->canManageStock(), 403);

        $this->addProductId = $productId;
        $this->addModelSearch = '';
        $this->addQuantity = 1;
        $this->addNotes = '';

        if ($productId !== null) {
            $existing = FactoryReadyStock::query()->where('product_id', $productId)->first();
            $product = ProductCatalog::query()->find($productId);
            $this->addWoodType = (string) ($existing?->wood_type ?? $product?->default_wood_type ?? '');
            $this->addPolishColor = (string) ($existing?->polish_color ?? $product?->default_polish_color ?? '');
        } else {
            $this->addWoodType = '';
            $this->addPolishColor = '';
        }

        $this->addModalOpen = true;
    }

    public function selectAddProduct(int $productId): void
    {
        $this->addProductId = $productId;
        $existing = FactoryReadyStock::query()->where('product_id', $productId)->first();
        $product = ProductCatalog::query()->find($productId);
        $this->addWoodType = (string) ($existing?->wood_type ?? $product?->default_wood_type ?? '');
        $this->addPolishColor = (string) ($existing?->polish_color ?? $product?->default_polish_color ?? '');
    }

    public function incrementAddQty(): void
    {
        $this->addQuantity = max(1, $this->addQuantity + 1);
    }

    public function decrementAddQty(): void
    {
        $this->addQuantity = max(1, $this->addQuantity - 1);
    }

    public function closeAddStock(): void
    {
        $this->addModalOpen = false;
    }

    public function saveAddStock(): void
    {
        abort_unless($this->canManageStock(), 403);

        if (! $this->addProductId) {
            Notification::make()->title('Please select a model')->danger()->send();

            return;
        }

        try {
            $product = ProductCatalog::query()->findOrFail($this->addProductId);
            app(InventoryService::class)->addFactoryReadyStock(
                auth()->user(),
                $product,
                max(1, (int) $this->addQuantity),
                trim($this->addWoodType) !== '' ? trim($this->addWoodType) : null,
                trim($this->addPolishColor) !== '' ? trim($this->addPolishColor) : null,
                trim($this->addNotes) !== '' ? trim($this->addNotes) : null,
            );

            $this->addModalOpen = false;
            Notification::make()->title('Factory ready stock updated.')->success()->send();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->title('Could not update stock')->body($e->getMessage())->danger()->send();
        }
    }

    public function openReduceStock(int $productId): void
    {
        abort_unless($this->canManageStock(), 403);

        $this->reduceProductId = $productId;
        $this->reduceQuantity = 1;
        $this->reduceNotes = '';
        $this->reduceModalOpen = true;
    }

    public function incrementReduceQty(): void
    {
        $max = (int) (FactoryReadyStock::query()->where('product_id', $this->reduceProductId)->value('ready_qty') ?? 1);
        $this->reduceQuantity = min(max(1, $max), max(1, $this->reduceQuantity + 1));
    }

    public function decrementReduceQty(): void
    {
        $this->reduceQuantity = max(1, $this->reduceQuantity - 1);
    }

    public function closeReduceStock(): void
    {
        $this->reduceModalOpen = false;
    }

    public function saveReduceStock(): void
    {
        abort_unless($this->canManageStock(), 403);

        if (! $this->reduceProductId) {
            return;
        }

        try {
            $product = ProductCatalog::query()->findOrFail($this->reduceProductId);
            app(InventoryService::class)->reduceFactoryReadyStock(
                auth()->user(),
                $product,
                max(1, (int) $this->reduceQuantity),
                trim($this->reduceNotes) !== '' ? trim($this->reduceNotes) : null,
            );

            $this->reduceModalOpen = false;
            Notification::make()->title('Factory ready stock reduced.')->success()->send();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->title('Could not reduce stock')->body($e->getMessage())->danger()->send();
        }
    }

    public function openDetails(int $stockId): void
    {
        $this->detailStockId = $stockId;
    }

    public function closeDetails(): void
    {
        $this->detailStockId = null;
    }

    /**
     * @return array{models: int, total_ready: int, in_stock: int, low_stock: int, out_of_stock: int}
     */
    public function getSummaryAndCounts(): array
    {
        $row = FactoryReadyStock::query()
            ->selectRaw('COUNT(*) as models_count')
            ->selectRaw('COALESCE(SUM(ready_qty), 0) as total_ready')
            ->selectRaw('SUM(CASE WHEN ready_qty > ? THEN 1 ELSE 0 END) as in_stock_count', [self::LOW_STOCK_MAX])
            ->selectRaw('SUM(CASE WHEN ready_qty >= 1 AND ready_qty <= ? THEN 1 ELSE 0 END) as low_stock_count', [self::LOW_STOCK_MAX])
            ->selectRaw('SUM(CASE WHEN ready_qty = 0 THEN 1 ELSE 0 END) as out_of_stock_count')
            ->first();

        return [
            'models' => (int) ($row?->models_count ?? 0),
            'total_ready' => (int) ($row?->total_ready ?? 0),
            'in_stock' => (int) ($row?->in_stock_count ?? 0),
            'low_stock' => (int) ($row?->low_stock_count ?? 0),
            'out_of_stock' => (int) ($row?->out_of_stock_count ?? 0),
        ];
    }

    public function getStocks(): LengthAwarePaginator
    {
        $query = FactoryReadyStock::query()
            ->leftJoin('products_catalog', 'products_catalog.id', '=', 'factory_ready_stock.product_id')
            ->select('factory_ready_stock.*')
            ->with(['product', 'updatedBy:id,name']);

        match ($this->statusChip) {
            'in_stock' => $query->where('factory_ready_stock.ready_qty', '>', self::LOW_STOCK_MAX),
            'low_stock' => $query->whereBetween('factory_ready_stock.ready_qty', [1, self::LOW_STOCK_MAX]),
            'out_of_stock' => $query->where('factory_ready_stock.ready_qty', '=', 0),
            default => null,
        };

        $search = trim($this->search);
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('products_catalog.model_name', 'like', '%'.$search.'%')
                    ->orWhere('products_catalog.model_code', 'like', '%'.$search.'%')
                    ->orWhere('products_catalog.category', 'like', '%'.$search.'%')
                    ->orWhere('factory_ready_stock.wood_type', 'like', '%'.$search.'%')
                    ->orWhere('factory_ready_stock.polish_color', 'like', '%'.$search.'%')
                    ->orWhere('factory_ready_stock.notes', 'like', '%'.$search.'%');
            });
        }

        match ($this->sort) {
            'name_asc' => $query->orderBy('products_catalog.model_name')->orderBy('products_catalog.model_code'),
            'highest_stock' => $query->orderByDesc('factory_ready_stock.ready_qty')->orderBy('products_catalog.model_name'),
            'lowest_stock' => $query->orderBy('factory_ready_stock.ready_qty')->orderBy('products_catalog.model_name'),
            default => $query->orderByDesc('factory_ready_stock.updated_at')->orderByDesc('factory_ready_stock.id'),
        };

        return $query->paginate(50);
    }

    /**
     * @return array<int, array{id: int, code: string, name: string, category: string, thumb: ?string, current_qty: int}>
     */
    public function getAddModelOptions(): array
    {
        if (! $this->addModalOpen) {
            return [];
        }

        $stockByProduct = FactoryReadyStock::query()->pluck('ready_qty', 'product_id')->all();

        $query = ProductCatalog::query()
            ->where('is_active', true)
            ->orderBy('model_name');

        $q = trim($this->addModelSearch);
        if ($q !== '') {
            $query->where(function (Builder $sub) use ($q): void {
                $sub->where('model_name', 'like', '%'.$q.'%')
                    ->orWhere('model_code', 'like', '%'.$q.'%');
            });
        }

        return $query->limit(30)->get()->map(function (ProductCatalog $p) use ($stockByProduct): array {
            return [
                'id' => $p->id,
                'code' => $p->model_code,
                'name' => $p->model_name,
                'category' => (string) ($p->category ?? ''),
                'thumb' => $this->thumbnailForProduct($p),
                'current_qty' => (int) ($stockByProduct[$p->id] ?? 0),
            ];
        })->all();
    }

    /**
     * @return array{product: ProductCatalog, current_qty: int, new_qty: int}|null
     */
    public function getSelectedAddProductPreview(): ?array
    {
        if (! $this->addModalOpen || ! $this->addProductId) {
            return null;
        }

        $product = ProductCatalog::query()->find($this->addProductId);
        if (! $product) {
            return null;
        }

        $current = (int) (FactoryReadyStock::query()->where('product_id', $product->id)->value('ready_qty') ?? 0);

        return [
            'product' => $product,
            'current_qty' => $current,
            'new_qty' => $current + max(1, (int) $this->addQuantity),
        ];
    }

    /**
     * @return array{product: ProductCatalog, current_qty: int, new_qty: int}|null
     */
    public function getSelectedReduceProductPreview(): ?array
    {
        if (! $this->reduceModalOpen || ! $this->reduceProductId) {
            return null;
        }

        $product = ProductCatalog::query()->find($this->reduceProductId);
        if (! $product) {
            return null;
        }

        $current = (int) (FactoryReadyStock::query()->where('product_id', $product->id)->value('ready_qty') ?? 0);

        return [
            'product' => $product,
            'current_qty' => $current,
            'new_qty' => max(0, $current - max(1, (int) $this->reduceQuantity)),
        ];
    }

    /**
     * @return array{stock: FactoryReadyStock, movements: array<int, array{type_label: string, tone: string, qty_text: string, date: string, by: string, notes: ?string}>}|null
     */
    public function getDetailSheetData(): ?array
    {
        if (! $this->detailStockId) {
            return null;
        }

        $stock = FactoryReadyStock::query()->with(['product', 'updatedBy:id,name'])->find($this->detailStockId);
        if (! $stock) {
            return null;
        }

        $movements = StockMovement::query()
            ->where('item_type', 'factory_ready_product')
            ->where('item_id', $stock->product_id)
            ->with('performedBy:id,name')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $rows = $movements->map(function (StockMovement $m): array {
            $typeVal = $m->movement_type?->value ?? '';
            $isOut = str_contains($typeVal, 'out');
            $qtyNum = (int) round((float) $m->quantity);

            return [
                'type_label' => $isOut ? 'Dispatched / Reduced' : 'Added at factory',
                'tone' => $isOut ? 'rose' : 'emerald',
                'qty_text' => ($isOut ? '-' : '+').$qtyNum,
                'date' => $m->created_at ? ErpDate::formatDhaka($m->created_at, 'd M Y, g:i A') : '',
                'by' => $m->performedBy?->name ?? 'Factory',
                'notes' => filled($m->notes) ? (string) $m->notes : null,
            ];
        })->all();

        return [
            'stock' => $stock,
            'movements' => $rows,
        ];
    }

    public function stockStatus(int $readyQty): array
    {
        if ($readyQty <= 0) {
            return ['label' => 'Out of stock', 'short' => 'Out', 'tone' => 'rose'];
        }
        if ($readyQty <= self::LOW_STOCK_MAX) {
            return ['label' => 'Low ready', 'short' => 'Low', 'tone' => 'amber'];
        }

        return ['label' => 'Ready', 'short' => 'Ready', 'tone' => 'emerald'];
    }

    public function thumbnailForProduct(?ProductCatalog $product): ?string
    {
        $raw = trim((string) ($product?->thumbnail_url ?? ''));
        if ($raw === '') {
            return null;
        }

        $clean = ltrim($raw, '/');
        $thumb = ImageOptimizationService::thumbnailPathFor($clean);

        return '/storage/'.(Storage::disk('public')->exists($thumb) ? $thumb : $clean);
    }

    public function formatUpdated(?FactoryReadyStock $stock): string
    {
        if (! $stock?->updated_at) {
            return 'Not updated';
        }

        return ErpDate::formatDhaka($stock->updated_at, 'd M Y');
    }

    public function getEmptyChipMessage(): string
    {
        return match ($this->statusChip) {
            'out_of_stock' => 'No out-of-stock factory models',
            'low_stock' => 'No low-stock factory models right now',
            'in_stock' => 'No models currently ready at factory',
            default => $this->canManageStock()
                ? 'No factory ready stock added yet'
                : 'Factory has not listed any ready stock yet',
        };
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
