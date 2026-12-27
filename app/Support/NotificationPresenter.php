<?php

namespace App\Support;

use App\Models\ErpNotification;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class NotificationPresenter
{
    private const ORDER_ENTITY_TYPES = [
        'order',
        'change_request',
        'servicing',
        'delivery_reminder',
    ];

    /**
     * Batch eager-load orders referenced by a collection of notifications (1 query, zero N+1).
     *
     * @param  Collection<int, ErpNotification>  $items
     * @return Collection<int, Order>
     */
    public static function loadOrdersFor(Collection $items): Collection
    {
        $orderIds = $items
            ->filter(fn (ErpNotification $n): bool => in_array(strtolower((string) $n->entity_type), self::ORDER_ENTITY_TYPES, true) && filled($n->entity_id))
            ->pluck('entity_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($orderIds === []) {
            return collect();
        }

        return Order::query()
            ->with([
                'customer:id,full_name',
                'items:id,order_id,model_code_snapshot,model_name_snapshot,quantity',
                'salesManager:id,name',
            ])
            ->whereIn('id', $orderIds)
            ->get([
                'id',
                'invoice_no',
                'customer_id',
                'sales_manager_id',
                'expected_delivery_date',
                'internal_status',
            ])
            ->keyBy('id');
    }

    /**
     * Format a notification into a unified, readable, privacy-safe structure at read time.
     * Never modifies stored database records.
     *
     * @param  Collection<int, Order>  $ordersById
     * @return array{
     *     title: string,
     *     line1: ?string,
     *     line2: ?string,
     *     line3: ?string,
     *     fallback: ?string,
     *     category: string,
     *     icon: string,
     *     tone: string
     * }
     */
    public static function present(ErpNotification $item, Collection $ordersById): array
    {
        $entity = strtolower(trim((string) $item->entity_type));
        $rawTitle = trim((string) $item->title);
        $rawMessage = trim((string) $item->message);
        $lowerTitle = strtolower($rawTitle);
        $lowerMsg = strtolower($rawMessage);

        $order = (in_array($entity, self::ORDER_ENTITY_TYPES, true) && filled($item->entity_id))
            ? $ordersById->get((int) $item->entity_id)
            : null;

        $meta = self::classify($entity, $lowerTitle, $lowerMsg);

        // Non-order notifications (deploy, backup, security, raw material, or legacy without linked order)
        if (! $order) {
            $title = self::normalizeNonOrderTitle($entity, $rawTitle, $lowerTitle);
            $fallback = self::stripPhones($rawMessage);

            return [
                'title' => $title,
                'line1' => null,
                'line2' => null,
                'line3' => null,
                'fallback' => $fallback !== '' ? $fallback : null,
                'category' => $meta['category'],
                'icon' => $meta['icon'],
                'tone' => $meta['tone'],
            ];
        }

        $title = self::normalizeOrderTitle($entity, $lowerTitle, $lowerMsg, $rawTitle);

        // Line 1: "INV-xxxx · Customer name" (never phone or address)
        $orderRef = filled($order->invoice_no) ? (string) $order->invoice_no : 'ORD-'.$order->id;
        $customerName = trim((string) ($order->customer?->full_name ?? ''));
        if ($customerName !== '') {
            $customerName = Str::limit($customerName, 36, '…');
            $line1 = "{$orderRef} · {$customerName}";
        } else {
            $line1 = $orderRef;
        }

        // Line 2: "Model × qty · by <actor name>"
        $modelPart = self::summarizeItems($order);
        $actorName = self::extractActorName($rawMessage, $lowerTitle, $order);
        $line2Parts = [];
        if ($modelPart !== '') {
            $line2Parts[] = $modelPart;
        }
        if ($actorName !== '') {
            $line2Parts[] = 'by '.$actorName;
        }
        $line2 = $line2Parts !== [] ? implode(' · ', $line2Parts) : null;

        // Optional Line 3: expected delivery date or short "Next: ..." cue when useful
        $line3 = self::buildLine3($entity, $lowerTitle, $lowerMsg, $order);

        return [
            'title' => $title,
            'line1' => $line1,
            'line2' => $line2,
            'line3' => $line3,
            'fallback' => null,
            'category' => $meta['category'],
            'icon' => $meta['icon'],
            'tone' => $meta['tone'],
        ];
    }

    /**
     * Classify notification into category, icon key, and subtle tint tone.
     *
     * @return array{category: string, icon: string, tone: string}
     */
    public static function classify(string $entity, string $lowerTitle, string $lowerMsg = ''): array
    {
        if ($entity === 'delivery_reminder') {
            return ['category' => 'reminder', 'icon' => 'reminder', 'tone' => 'amber'];
        }

        if ($entity === 'deploy' || str_contains($lowerTitle, 'app updated') || str_contains($lowerTitle, 'deployed')) {
            return ['category' => 'system', 'icon' => 'system', 'tone' => 'slate'];
        }

        if ($entity === 'backup' || str_contains($lowerTitle, 'backup') || str_contains($lowerTitle, 'deploy failed')) {
            return ['category' => 'system', 'icon' => 'alert', 'tone' => 'rose'];
        }

        if (in_array($entity, ['user', 'security'], true) || str_contains($lowerTitle, 'password') || str_contains($lowerTitle, 'security')) {
            return ['category' => 'system', 'icon' => 'alert', 'tone' => 'rose'];
        }

        if ($entity === 'raw_material' || str_contains($lowerTitle, 'stock')) {
            return ['category' => 'system', 'icon' => 'stock', 'tone' => 'orange'];
        }

        if ($entity === 'servicing' || str_contains($lowerTitle, 'servic')) {
            return ['category' => 'production', 'icon' => 'production', 'tone' => 'orange'];
        }

        if (str_contains($lowerTitle, 'stop-work') || str_contains($lowerTitle, 'stop work') || str_contains($lowerTitle, 'cancel')) {
            return ['category' => 'order', 'icon' => 'alert', 'tone' => 'rose'];
        }

        if (str_contains($lowerTitle, 'correction')) {
            return ['category' => 'approval', 'icon' => 'alert', 'tone' => 'rose'];
        }

        if (str_contains($lowerTitle, 'payment') || str_contains($lowerTitle, 'due') || str_contains($lowerTitle, 'paid') || str_contains($lowerTitle, 'khata')) {
            return ['category' => 'payment', 'icon' => 'payment', 'tone' => 'emerald'];
        }

        if (str_contains($lowerTitle, 'quality') || str_contains($lowerTitle, 'confirmation sent') || str_contains($lowerTitle, 'production done')) {
            return ['category' => 'quality', 'icon' => 'quality', 'tone' => 'teal'];
        }

        if (str_contains($lowerTitle, 'delivered') || str_contains($lowerTitle, 'ready to deliver') || str_contains($lowerTitle, 'ready for delivery')) {
            return ['category' => 'delivery', 'icon' => 'delivery', 'tone' => str_contains($lowerTitle, 'delivered') ? 'emerald' : 'teal'];
        }

        if (str_contains($lowerTitle, 'production') || str_contains($lowerTitle, 'understood') || str_contains($lowerTitle, 'polish') || str_contains($lowerTitle, 'job')) {
            return ['category' => 'production', 'icon' => 'production', 'tone' => 'indigo'];
        }

        if (str_contains($lowerTitle, 'approv')) {
            return ['category' => 'approval', 'icon' => 'approval', 'tone' => 'blue'];
        }

        if ($entity === 'change_request' || str_contains($lowerTitle, 'updated')) {
            return ['category' => 'order', 'icon' => 'order', 'tone' => 'blue'];
        }

        return ['category' => 'order', 'icon' => 'order', 'tone' => 'amber'];
    }

    private static function normalizeOrderTitle(string $entity, string $lowerTitle, string $lowerMsg, string $rawTitle): string
    {
        if ($entity === 'delivery_reminder') {
            if (str_contains($lowerTitle, '1 day')) {
                return 'Delivery tomorrow';
            }
            if (str_contains($lowerTitle, '2 day')) {
                return 'Delivery in 2 days';
            }

            return 'Delivery reminder';
        }

        if (str_contains($lowerTitle, 'stop-work') || str_contains($lowerTitle, 'stop work')) {
            return 'Stop-work alert';
        }
        if (str_contains($lowerTitle, 'cancel')) {
            return 'Order cancelled';
        }
        if (str_contains($lowerTitle, 'correction')) {
            return 'Correction needed';
        }
        if (str_contains($lowerTitle, 'resubmitted')) {
            return 'Order resubmitted';
        }
        if (str_contains($lowerTitle, 'new production')) {
            return 'New Production Order';
        }
        if (str_contains($lowerTitle, 'understood')) {
            return 'Order understood';
        }
        if (str_contains($lowerTitle, 'production started') || str_contains($lowerTitle, 'in production')) {
            return 'Production started';
        }
        if (str_contains($lowerTitle, 'production done')) {
            return 'Production done';
        }
        if (str_contains($lowerTitle, 'quality verified')) {
            return 'Quality verified';
        }
        if (str_contains($lowerTitle, 'confirmation sent')) {
            return 'Confirmation sent';
        }
        if (str_contains($lowerTitle, 'ready to deliver') || str_contains($lowerTitle, 'ready for delivery')) {
            return 'Ready to deliver';
        }
        if (str_contains($lowerTitle, 'delivered')) {
            return 'Order delivered';
        }
        if (str_contains($lowerTitle, 'payment') || str_contains($lowerTitle, 'due collected') || str_contains($lowerTitle, 'paid')) {
            return 'Payment received';
        }
        if (str_contains($lowerTitle, 'approv')) {
            return 'Order approved';
        }
        if ($entity === 'change_request' || str_contains($lowerTitle, 'order updated')) {
            return 'Order updated';
        }
        if ($entity === 'servicing' || str_contains($lowerTitle, 'servic')) {
            return 'Servicing requested';
        }
        if (str_contains($lowerTitle, 'new order') || str_contains($lowerTitle, 'submitted')) {
            return 'Order submitted';
        }

        // Strip trailing ": INV-xxxx" if any other order title includes it
        $cleaned = preg_replace('/\s*[:·-]\s*INV-\d+.*$/i', '', $rawTitle) ?? $rawTitle;
        $cleaned = trim($cleaned);

        return $cleaned !== '' ? Str::limit($cleaned, 32, '…') : 'Order update';
    }

    private static function normalizeNonOrderTitle(string $entity, string $rawTitle, string $lowerTitle): string
    {
        if ($entity === 'deploy' || str_contains($lowerTitle, 'new version deployed')) {
            return 'App updated';
        }

        return $rawTitle !== '' ? $rawTitle : 'System notification';
    }

    private static function summarizeItems(Order $order): string
    {
        $items = $order->relationLoaded('items') ? $order->items : collect();
        if ($items->isEmpty()) {
            return '';
        }

        $first = $items->first();
        $name = trim((string) ($first->model_name_snapshot ?: $first->model_code_snapshot ?: 'Item'));
        $name = Str::limit($name, 26, '…');
        $qty = max(1, (int) ($first->quantity ?? 1));

        $summary = "{$name} × {$qty}";
        $extraCount = $items->count() - 1;
        if ($extraCount > 0) {
            $summary .= " +{$extraCount} more";
        }

        return $summary;
    }

    private static function extractActorName(string $rawMessage, string $lowerTitle, Order $order): string
    {
        // Match "... by <Name>" stopping before (, :, ., -, or end of string
        if (preg_match('/\bby\s+([^\(\)\:\.\-\n]{2,40})/i', $rawMessage, $m)) {
            $candidate = trim($m[1]);
            // Remove trailing helper phrases like "for ..."
            $candidate = preg_replace('/\s+(?:for|on|at|to)\s+.*$/i', '', $candidate) ?? $candidate;
            $candidate = trim($candidate, " \t\n\r\0\x0B,.");
            if ($candidate !== '' && ! preg_match('/\d{5,}/', $candidate)) {
                return Str::limit($candidate, 24, '…');
            }
        }

        // For newly submitted orders, sales manager is the actor
        if (str_contains($lowerTitle, 'new order') || str_contains($lowerTitle, 'submitted')) {
            $salesName = trim((string) ($order->salesManager?->name ?? ''));
            if ($salesName !== '') {
                return Str::limit($salesName, 24, '…');
            }
        }

        return '';
    }

    private static function buildLine3(string $entity, string $lowerTitle, string $lowerMsg, Order $order): ?string
    {
        $deliveryDate = $order->expected_delivery_date
            ? $order->expected_delivery_date->format('d M Y')
            : null;

        if ($entity === 'delivery_reminder') {
            if (str_contains($lowerTitle, '1 day') && $order->expected_delivery_date) {
                return 'Delivery: tomorrow ('.$order->expected_delivery_date->format('d M').')';
            }

            return $deliveryDate ? "Delivery: {$deliveryDate}" : null;
        }

        if (str_contains($lowerTitle, 'stop-work') || str_contains($lowerTitle, 'stop work')) {
            return 'Next: Stop work immediately';
        }
        if (str_contains($lowerTitle, 'correction')) {
            return 'Next: Fix & resubmit';
        }
        if (str_contains($lowerTitle, 'new order') || str_contains($lowerTitle, 'resubmitted')) {
            return 'Next: Review & approve';
        }
        if (str_contains($lowerTitle, 'understood')) {
            return 'Next: Start production';
        }
        if (str_contains($lowerTitle, 'production done')) {
            return 'Next: Polish & quality check';
        }
        if (str_contains($lowerTitle, 'quality verified')) {
            return 'Next: Send customer confirmation';
        }
        if (str_contains($lowerTitle, 'confirmation sent')) {
            return 'Next: Mark ready to deliver';
        }
        if (str_contains($lowerTitle, 'approv')
            || str_contains($lowerTitle, 'new production')
            || str_contains($lowerTitle, 'production started')
            || str_contains($lowerTitle, 'ready to deliver')
            || str_contains($lowerTitle, 'ready for delivery')) {
            return $deliveryDate ? "Delivery: {$deliveryDate}" : null;
        }

        return null;
    }

    private static function stripPhones(string $text): string
    {
        $cleaned = preg_replace('/\b(?:\+?880|0)1[3-9]\d{8}\b/', '', $text) ?? $text;
        $cleaned = preg_replace('/\s{2,}/', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned, " \t\n\r\0\x0B·-");
    }
}
