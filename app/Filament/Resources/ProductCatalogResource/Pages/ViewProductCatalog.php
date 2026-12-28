<?php

namespace App\Filament\Resources\ProductCatalogResource\Pages;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ProductCatalogResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Services\CatalogCacheService;
use App\Services\ImageOptimizationService;
use App\Support\ErpDate;
use App\Support\ErpMoney;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ViewProductCatalog extends ViewRecord
{
    protected static string $resource = ProductCatalogResource::class;

    protected static string $view = 'filament.resources.product-catalog-resource.pages.view-product-catalog';

    public function getTitle(): string|Htmlable
    {
        return (string) ($this->record?->model_name ?: 'Product Model');
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function toggleArchive(): void
    {
        /** @var ProductCatalog $product */
        $product = $this->record;
        Gate::authorize('update', $product);

        $product->update([
            'is_active' => ! $product->is_active,
        ]);
        $product->refresh();
        CatalogCacheService::flush();

        Notification::make()
            ->title($product->is_active ? 'Model activated' : 'Model archived')
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    public function getModelViewDataProperty(): array
    {
        /** @var ProductCatalog $product */
        $product = $this->record->fresh(['showroomStock']) ?? $this->record;
        $user = auth()->user();
        $isFactory = $user?->isRole(UserRole::FactoryManager) === true;

        $canUpdate = Gate::allows('update', $product);
        $canCreateOrder = $product->is_active && Gate::allows('create', Order::class);
        $canViewStock = Gate::allows('viewAny', ShowroomStock::class);

        $rawThumb = trim((string) ($product->thumbnail_url ?? ''));
        $fullImageUrl = null;
        $thumbImageUrl = null;
        if ($rawThumb !== '') {
            $clean = ltrim($rawThumb, '/');
            $fullImageUrl = '/storage/'.$clean;
            $thumbCandidate = ImageOptimizationService::thumbnailPathFor($clean);
            $thumbImageUrl = ($thumbCandidate !== '' && Storage::disk('public')->exists($thumbCandidate))
                ? '/storage/'.$thumbCandidate
                : $fullImageUrl;
        }

        // Order stats (excluding cancelled and soft-deleted orders)
        $orderStats = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at')
            ->where('order_items.product_id', $product->id)
            ->where('orders.internal_status', '!=', OrderStatus::Cancelled->value)
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as total_qty, COUNT(DISTINCT order_items.order_id) as order_count, MAX(orders.created_at) as last_ordered_at')
            ->first();

        $totalQty = (int) ($orderStats?->total_qty ?? 0);
        $orderCount = (int) ($orderStats?->order_count ?? 0);
        $lastOrderedAt = $orderStats?->last_ordered_at
            ? ErpDate::formatDhaka((string) $orderStats->last_ordered_at, 'j M Y')
            : null;

        $details = [];

        if (filled($product->category)) {
            $details[] = ['label' => 'Category', 'value' => (string) $product->category];
        }
        if (filled($product->default_wood_type)) {
            $details[] = ['label' => 'Default wood', 'value' => (string) $product->default_wood_type];
        }
        if (filled($product->default_polish_color)) {
            $details[] = ['label' => 'Default polish / color', 'value' => (string) $product->default_polish_color];
        }
        if ($canViewStock && $product->showroomStock) {
            $avail = (int) $product->showroomStock->available_qty;
            $display = (int) $product->showroomStock->display_qty;
            $stockText = "{$avail} available".($display > 0 ? " · {$display} on display" : '');
            $details[] = ['label' => 'Showroom stock', 'value' => $stockText];
        }

        $details[] = [
            'label' => 'Total ordered',
            'value' => $totalQty > 0
                ? "{$totalQty} pcs ({$orderCount} ".($orderCount === 1 ? 'order' : 'orders').')'
                : '0 pcs',
        ];

        if ($lastOrderedAt !== null) {
            $details[] = ['label' => 'Last ordered', 'value' => $lastOrderedAt];
        }

        return [
            'id' => $product->id,
            'name' => (string) $product->model_name,
            'code' => (string) $product->model_code,
            'category' => (string) ($product->category ?? ''),
            'is_active' => (bool) $product->is_active,
            'show_price' => ! $isFactory,
            'price_formatted' => ErpMoney::format($product->standard_price),
            'thumb_url' => $thumbImageUrl,
            'full_url' => $fullImageUrl,
            'details' => $details,
            'can_update' => $canUpdate,
            'can_create_order' => $canCreateOrder,
            'edit_url' => ProductCatalogResource::getUrl('edit', ['record' => $product]),
            'list_url' => ProductCatalogResource::getUrl('index'),
            'new_order_url' => OrderResource::getUrl('create', ['product_id' => $product->id]),
        ];
    }
}
