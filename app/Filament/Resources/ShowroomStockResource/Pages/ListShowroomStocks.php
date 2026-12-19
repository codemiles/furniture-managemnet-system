<?php

namespace App\Filament\Resources\ShowroomStockResource\Pages;

use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ShowroomStockResource;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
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

class ListShowroomStocks extends ListRecords
{
    protected static string $resource = ShowroomStockResource::class;

    protected static string $view = 'filament.resources.showroom-stock-resource.pages.list-showroom-stocks';

    public const LOW_STOCK_MAX = 2;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'name_asc')]
    public string $sort = 'name_asc';

    #[Url(except: 'all')]
    public string $statusChip = 'all';

    // Add Stock modal/sheet state
    public bool $addModalOpen = false;

    public ?int $addProductId = null;

    public string $addModelSearch = '';

    public int $addQuantity = 1;

    public string $addDisplayQty = '';

    public string $addNotes = '';

    // Stock Details & Movement History sheet state
    public ?int $detailStockId = null;

    public function getTitle(): string
    {
        return 'Showroom Stock';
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
        $allowed = ['name_asc', 'lowest_stock', 'highest_stock', 'recently_updated'];
        $this->sort = in_array($sort, $allowed, true) ? $sort : 'name_asc';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusChip = 'all';
        $this->sort = 'name_asc';
        $this->resetPage();
    }

    public function canAddStock(): bool
    {
        return auth()->user()?->isRole(UserRole::ShowroomManager) === true;
    }

    public function hasActiveSearch(): bool
    {
        return trim($this->search) !== '';
    }

    public function getSortLabel(): string
    {
        return match ($this->sort) {
            'lowest_stock' => 'Lowest stock first',
            'highest_stock' => 'Highest stock first',
            'recently_updated' => 'Recently updated',
            default => 'Name A–Z',
        };
    }

    public function openAddStock(?int $productId = null): void
    {
        abort_unless($this->canAddStock(), 403);

        $this->addProductId = $productId;
        $this->addModelSearch = '';
        $this->addQuantity = 1;
        $this->addNotes = '';

        if ($productId !== null) {
            $existing = ShowroomStock::query()->where('product_id', $productId)->first();
            $this->addDisplayQty = $existing ? (string) $existing->display_qty : '';
        } else {
            $this->addDisplayQty = '';
        }

        $this->addModalOpen = true;
    }

    public function selectAddProduct(int $productId): void
    {
        $this->addProductId = $productId;
        $existing = ShowroomStock::query()->where('product_id', $productId)->first();
        $this->addDisplayQty = $existing ? (string) $existing->display_qty : '';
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
        abort_unless($this->canAddStock(), 403);

        if (! $this->addProductId) {
            Notification::make()->title('Please select a model')->danger()->send();

            return;
        }

        $qty = max(1, (int) $this->addQuantity);
        $displayQty = trim($this->addDisplayQty) !== '' ? max(0, (int) $this->addDisplayQty) : null;
        $notes = trim($this->addNotes) !== '' ? trim($this->addNotes) : null;

        try {
            $product = ProductCatalog::query()->findOrFail($this->addProductId);
            app(InventoryService::class)->addShowroomStock(
                auth()->user(),
                $product,
                $qty,
                $displayQty,
                $notes
            );

            $this->addModalOpen = false;
            Notification::make()->title('Showroom stock updated.')->success()->send();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->title('Could not add stock')->body($e->getMessage())->danger()->send();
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
     * Summary strip + chip counts in minimal SQL queries.
     *
     * @return array{models: int, total_available: int, in_stock: int, low_stock: int, out_of_stock: int}
     */
    public function getSummaryAndCounts(): array
    {
        $row = ShowroomStock::query()
            ->selectRaw('COUNT(*) as models_count')
            ->selectRaw('COALESCE(SUM(available_qty), 0) as total_available')
            ->selectRaw('SUM(CASE WHEN available_qty > ? THEN 1 ELSE 0 END) as in_stock_count', [self::LOW_STOCK_MAX])
            ->selectRaw('SUM(CASE WHEN available_qty >= 1 AND available_qty <= ? THEN 1 ELSE 0 END) as low_stock_count', [self::LOW_STOCK_MAX])
            ->selectRaw('SUM(CASE WHEN available_qty = 0 THEN 1 ELSE 0 END) as out_of_stock_count')
            ->first();

        return [
            'models' => (int) ($row?->models_count ?? 0),
            'total_available' => (int) ($row?->total_available ?? 0),
            'in_stock' => (int) ($row?->in_stock_count ?? 0),
            'low_stock' => (int) ($row?->low_stock_count ?? 0),
            'out_of_stock' => (int) ($row?->out_of_stock_count ?? 0),
        ];
    }

    public function getStocks(): LengthAwarePaginator
    {
        $query = ShowroomStock::query()
            ->leftJoin('products_catalog', 'products_catalog.id', '=', 'showroom_stock.product_id')
            ->select('showroom_stock.*')
            ->with('product');

        match ($this->statusChip) {
            'in_stock' => $query->where('showroom_stock.available_qty', '>', self::LOW_STOCK_MAX),
            'low_stock' => $query->whereBetween('showroom_stock.available_qty', [1, self::LOW_STOCK_MAX]),
            'out_of_stock' => $query->where('showroom_stock.available_qty', '=', 0),
            default => null,
        };

        $search = trim($this->search);
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('products_catalog.model_name', 'like', '%'.$search.'%')
                    ->orWhere('products_catalog.model_code', 'like', '%'.$search.'%')
                    ->orWhere('products_catalog.category', 'like', '%'.$search.'%');
            });
        }

        match ($this->sort) {
            'lowest_stock' => $query->orderBy('showroom_stock.available_qty')->orderBy('products_catalog.model_name'),
            'highest_stock' => $query->orderByDesc('showroom_stock.available_qty')->orderBy('products_catalog.model_name'),
            'recently_updated' => $query->orderByDesc('showroom_stock.updated_at')->orderByDesc('showroom_stock.id'),
            default => $query->orderBy('products_catalog.model_name')->orderBy('products_catalog.model_code'),
        };

        return $query->paginate(50);
    }

    /**
     * Searchable active models for the Add Stock modal when opened from header.
     *
     * @return array<int, array{id: int, code: string, name: string, category: string, thumb: ?string, current_qty: int}>
     */
    public function getAddModelOptions(): array
    {
        if (! $this->addModalOpen) {
            return [];
        }

        $stockByProduct = ShowroomStock::query()->pluck('available_qty', 'product_id')->all();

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
                'category' => $p->category,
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

        $current = (int) (ShowroomStock::query()->where('product_id', $product->id)->value('available_qty') ?? 0);
        $added = max(1, (int) $this->addQuantity);

        return [
            'product' => $product,
            'current_qty' => $current,
            'new_qty' => $current + $added,
        ];
    }

    /**
     * Details sheet data: stock record + recent movements with order links.
     *
     * @return array{stock: ShowroomStock, movements: array<int, array{type_label: string, tone: string, qty_text: string, date: string, by: string, notes: ?string, order_invoice: ?string, order_url: ?string}>}|null
     */
    public function getDetailSheetData(): ?array
    {
        if (! $this->detailStockId) {
            return null;
        }

        $stock = ShowroomStock::query()->with('product')->find($this->detailStockId);
        if (! $stock) {
            return null;
        }

        $movements = StockMovement::query()
            ->where('item_type', 'showroom_product')
            ->where('item_id', $stock->product_id)
            ->with('performedBy:id,name')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $orderIds = $movements
            ->where('reference_type', 'order')
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $ordersById = count($orderIds) > 0
            ? Order::query()->whereIn('id', $orderIds)->get(['id', 'invoice_no'])->keyBy('id')
            : collect();

        $rows = $movements->map(function (StockMovement $m) use ($ordersById): array {
            $typeVal = $m->movement_type?->value ?? '';
            $isOut = str_contains($typeVal, 'out');
            $qtyNum = (int) round((float) $m->quantity);
            $qtyText = ($isOut ? '-' : '+').$qtyNum;

            $label = match ($typeVal) {
                'showroom_in' => 'Stock added',
                'showroom_sale_out' => 'Order sale',
                'return_in' => 'Restored (cancel)',
                default => str($typeVal)->replace('_', ' ')->title()->toString(),
            };

            $order = ($m->reference_type === 'order' && $m->reference_id)
                ? $ordersById->get((int) $m->reference_id)
                : null;

            return [
                'type_label' => $label,
                'tone' => $isOut ? 'rose' : 'emerald',
                'qty_text' => $qtyText,
                'date' => $m->created_at ? ErpDate::formatDhaka($m->created_at, 'd M Y, g:i A') : '',
                'by' => $m->performedBy?->name ?? 'System',
                'notes' => filled($m->notes) ? (string) $m->notes : null,
                'order_invoice' => $order?->invoice_no,
                'order_url' => $order ? OrderResource::getUrl('view', ['record' => $order]) : null,
            ];
        })->all();

        return [
            'stock' => $stock,
            'movements' => $rows,
        ];
    }

    public function stockStatus(int $availableQty): array
    {
        if ($availableQty <= 0) {
            return ['label' => 'Out of stock', 'short' => 'Out', 'tone' => 'rose'];
        }
        if ($availableQty <= self::LOW_STOCK_MAX) {
            return ['label' => 'Low stock', 'short' => 'Low', 'tone' => 'amber'];
        }

        return ['label' => 'In stock', 'short' => 'In stock', 'tone' => 'emerald'];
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

    public function formatUpdated(?ShowroomStock $stock): string
    {
        if (! $stock?->updated_at) {
            return 'Not updated';
        }

        return ErpDate::formatDhaka($stock->updated_at, 'd M Y');
    }

    public function getEmptyChipMessage(): string
    {
        return match ($this->statusChip) {
            'out_of_stock' => 'Nothing is out of stock 🎉',
            'low_stock' => 'No low stock models right now',
            'in_stock' => 'No models currently in stock',
            default => 'No showroom stock yet',
        };
    }
}
