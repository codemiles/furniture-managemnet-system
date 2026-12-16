<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\ProductCatalog;
use App\Models\RawMaterial;
use App\Models\ShowroomStock;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InventoryService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly NotificationService $notificationService,
    ) {}

    public function rawMaterialStockIn(
        User $factoryManager,
        RawMaterial $material,
        int|float|string $quantity,
        ?string $notes = null,
    ): RawMaterial {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can record raw material stock-in.');
        }

        $qtyDec = $this->positiveQuantity($quantity);

        return DB::transaction(function () use ($factoryManager, $material, $qtyDec, $notes): RawMaterial {
            $locked = RawMaterial::query()->whereKey($material->id)->lockForUpdate()->firstOrFail();
            $newStock = bcadd((string) $locked->current_stock, $qtyDec, 2);

            $locked->update([
                'current_stock' => $newStock,
            ]);

            StockMovement::query()->create([
                'item_type' => 'raw_material',
                'item_id' => $locked->id,
                'movement_type' => StockMovementType::StockIn,
                'quantity' => $qtyDec,
                'performed_by_id' => $factoryManager->id,
                'notes' => $notes,
            ]);

            $this->activityLogger->log(
                'RAW_MATERIAL_STOCK_IN',
                "Added {$qtyDec} {$locked->unit} of [{$locked->name}]. New stock: {$newStock}.",
                $factoryManager,
                'raw_material',
                $locked->id
            );

            return $locked->fresh();
        });
    }

    public function rawMaterialProductionOut(
        User $factoryManager,
        RawMaterial $material,
        int|float|string $quantity,
        ?int $orderId = null,
        ?string $notes = null,
    ): RawMaterial {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can issue raw materials.');
        }

        $qtyDec = $this->positiveQuantity($quantity);

        return DB::transaction(function () use ($factoryManager, $material, $qtyDec, $orderId, $notes): RawMaterial {
            $locked = RawMaterial::query()->whereKey($material->id)->lockForUpdate()->firstOrFail();
            $current = (string) $locked->current_stock;

            if (bccomp($qtyDec, $current, 2) > 0) {
                throw new InvalidArgumentException("Insufficient stock for [{$locked->name}]: available {$current} {$locked->unit}, requested {$qtyDec} {$locked->unit}.");
            }

            $newStock = bcsub($current, $qtyDec, 2);

            $locked->update([
                'current_stock' => $newStock,
            ]);

            StockMovement::query()->create([
                'item_type' => 'raw_material',
                'item_id' => $locked->id,
                'movement_type' => StockMovementType::ProductionOut,
                'quantity' => $qtyDec,
                'reference_type' => $orderId ? 'order' : null,
                'reference_id' => $orderId,
                'performed_by_id' => $factoryManager->id,
                'notes' => $notes,
            ]);

            $orderRef = $orderId ? (' for Order #'.(Order::query()->whereKey($orderId)->value('invoice_no') ?? $orderId)) : '';
            $this->activityLogger->log(
                'RAW_MATERIAL_PRODUCTION_OUT',
                "Issued {$qtyDec} {$locked->unit} of [{$locked->name}]{$orderRef}. Remaining: {$newStock}.",
                $factoryManager,
                'raw_material',
                $locked->id
            );

            $threshold = (string) $locked->low_stock_threshold;
            if (bccomp($threshold, '0.00', 2) > 0
                && bccomp($current, $threshold, 2) > 0
                && bccomp($newStock, $threshold, 2) <= 0) {
                $this->notificationService->notifyRole(
                    UserRole::FactoryManager,
                    'Low Stock Alert',
                    "{$locked->name} - Only {$newStock} {$locked->unit} left",
                    'raw_material',
                    $locked->id
                );
            }

            return $locked->fresh();
        });
    }

    public function rawMaterialReturnIn(
        User $factoryManager,
        RawMaterial $material,
        int|float|string $quantity,
        ?int $orderId = null,
        ?string $notes = null,
    ): RawMaterial {
        if (! $factoryManager->isRole(UserRole::FactoryManager)) {
            throw new AuthorizationException('Only Factory Manager can return raw materials to store.');
        }

        $qtyDec = $this->positiveQuantity($quantity);

        return DB::transaction(function () use ($factoryManager, $material, $qtyDec, $orderId, $notes): RawMaterial {
            $locked = RawMaterial::query()->whereKey($material->id)->lockForUpdate()->firstOrFail();
            $newStock = bcadd((string) $locked->current_stock, $qtyDec, 2);

            $locked->update([
                'current_stock' => $newStock,
            ]);

            StockMovement::query()->create([
                'item_type' => 'raw_material',
                'item_id' => $locked->id,
                'movement_type' => StockMovementType::ReturnIn,
                'quantity' => $qtyDec,
                'reference_type' => $orderId ? 'order' : null,
                'reference_id' => $orderId,
                'performed_by_id' => $factoryManager->id,
                'notes' => $notes,
            ]);

            $this->activityLogger->log(
                'RAW_MATERIAL_RETURN_IN',
                "Returned {$qtyDec} {$locked->unit} of [{$locked->name}] to store. New stock: {$newStock}.",
                $factoryManager,
                'raw_material',
                $locked->id
            );

            return $locked->fresh();
        });
    }

    public function addShowroomStock(
        User $showroomManager,
        ProductCatalog $product,
        int $quantity,
        ?int $displayQty = null,
        ?string $notes = null,
    ): ShowroomStock {
        if (! $showroomManager->isRole(UserRole::ShowroomManager)) {
            throw new AuthorizationException('Only Showroom Manager can replenish showroom stock.');
        }

        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity added must be at least 1.');
        }

        return DB::transaction(function () use ($showroomManager, $product, $quantity, $displayQty, $notes): ShowroomStock {
            $stock = ShowroomStock::query()
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                $stock = ShowroomStock::query()->create([
                    'product_id' => $product->id,
                    'available_qty' => $quantity,
                    'display_qty' => max(0, $displayQty ?? 0),
                ]);
            } else {
                $updates = [
                    'available_qty' => $stock->available_qty + $quantity,
                ];
                if ($displayQty !== null) {
                    $updates['display_qty'] = max(0, $displayQty);
                }
                $stock->update($updates);
            }

            StockMovement::query()->create([
                'item_type' => 'showroom_product',
                'item_id' => $product->id,
                'movement_type' => StockMovementType::ShowroomIn,
                'quantity' => $quantity,
                'reference_type' => 'product_catalog',
                'reference_id' => $product->id,
                'performed_by_id' => $showroomManager->id,
                'notes' => $notes ?? "Replenished showroom stock for {$product->model_code}.",
            ]);

            $this->activityLogger->log(
                'SHOWROOM_STOCK_ADDED',
                "Added {$quantity} unit(s) of [{$product->model_code} - {$product->model_name}] to showroom stock. Available: {$stock->available_qty}.",
                $showroomManager,
                'showroom_stock',
                $stock->id
            );

            return $stock->fresh(['product']);
        });
    }

    private function positiveQuantity(int|float|string $value): string
    {
        $raw = trim((string) $value);
        if (! is_numeric($raw)) {
            throw new InvalidArgumentException('Quantity must be a valid number.');
        }

        $formatted = number_format((float) $raw, 2, '.', '');
        if (bccomp($formatted, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Quantity must be greater than zero.');
        }

        return $formatted;
    }
}
