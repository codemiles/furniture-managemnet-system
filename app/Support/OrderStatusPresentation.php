<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Models\Order;

class OrderStatusPresentation
{
    /**
     * Resolve the latest-action status badge (key, label, tone, icon) for any order.
     * Always reflects the newest workflow action (e.g. "Understood" replaces "Order Approved",
     * "Production Started" replaces "Understood", etc.).
     *
     * @return array{key: string, label: string, tone: string, icon: string}
     */
    public static function forOrder(Order $order): array
    {
        if ($order->trashed()) {
            return [
                'key' => 'deleted',
                'label' => 'Deleted',
                'tone' => 'stone',
                'icon' => 'x-circle',
            ];
        }

        if ($order->internal_status === OrderStatus::OrderApproved && $order->factory_understood_at !== null) {
            return [
                'key' => 'understood',
                'label' => 'Understood',
                'tone' => 'cyan',
                'icon' => 'check',
            ];
        }

        if ($order->internal_status === OrderStatus::ProductionDone && $order->factory_qc_verified_at !== null) {
            return [
                'key' => 'quality_verified',
                'label' => 'Quality Verified',
                'tone' => 'emerald',
                'icon' => 'badge-check',
            ];
        }

        return match ($order->internal_status) {
            OrderStatus::PendingApproval => [
                'key' => 'pending',
                'label' => 'Pending Approval',
                'tone' => 'amber',
                'icon' => 'clock',
            ],
            OrderStatus::CorrectionNeeded => [
                'key' => 'correction',
                'label' => 'Correction Needed',
                'tone' => 'rose',
                'icon' => 'exclamation',
            ],
            OrderStatus::OrderApproved => [
                'key' => 'approved',
                'label' => 'Order Approved',
                'tone' => 'blue',
                'icon' => 'badge-check',
            ],
            OrderStatus::InProduction => [
                'key' => 'in_production',
                'label' => 'Production Started',
                'tone' => 'indigo',
                'icon' => 'wrench',
            ],
            OrderStatus::ProductionDone => [
                'key' => 'production_done',
                'label' => 'Production Done',
                'tone' => 'violet',
                'icon' => 'cube',
            ],
            OrderStatus::PolishRunning => [
                'key' => 'polish',
                'label' => 'Polish Running',
                'tone' => 'sky',
                'icon' => 'sparkles',
            ],
            OrderStatus::ReadyToDelivery => [
                'key' => 'ready',
                'label' => 'Ready to Deliver',
                'tone' => 'teal',
                'icon' => 'truck',
            ],
            OrderStatus::Delivered => [
                'key' => 'delivered',
                'label' => 'Delivered',
                'tone' => 'emerald',
                'icon' => 'check-circle',
            ],
            OrderStatus::ServicingRequired => [
                'key' => 'servicing',
                'label' => 'Servicing',
                'tone' => 'orange',
                'icon' => 'wrench',
            ],
            OrderStatus::Cancelled => [
                'key' => 'cancelled',
                'label' => 'Cancelled',
                'tone' => 'stone',
                'icon' => 'x-circle',
            ],
        };
    }

    /**
     * Inline SVG path(s) for each status icon (Heroicons 24x24 outline, stroke-width 2).
     */
    public static function svgPath(string $icon): string
    {
        return match ($icon) {
            'check' => '<path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />',
            'check-circle' => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />',
            'badge-check' => '<path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M12 3l2.25 1.5L17 4.25l1.25 2.5L21 8.5l-.75 2.75L21 14l-2.75 1.75L17 18.25l-2.75-.25L12 19.5l-2.25-1.5-2.75.25-1.25-2.5L3 14l.75-2.75L3 8.5l2.75-1.75L7 4.25l2.75.25L12 3Z" />',
            'clock' => '<path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />',
            'exclamation' => '<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />',
            'wrench' => '<path stroke-linecap="round" stroke-linejoin="round" d="M11.42 15.17 17.25 21A2.652 2.652 0 0 0 21 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 1 1-3.586-3.586l6.837-5.63m5.108-.233c.55-.164 1.163-.188 1.743-.14a4.5 4.5 0 0 0 4.486-6.336l-3.276 3.277a3.004 3.004 0 0 1-2.25-2.25l3.276-3.276a4.5 4.5 0 0 0-6.336 4.486c.091 1.076-.071 2.264-.904 2.95l-.102.085" />',
            'cube' => '<path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" />',
            'sparkles' => '<path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09ZM18.259 8.715 18 9.75l-.259-1.035a3.375 3.375 0 0 0-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 0 0 2.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 0 0 2.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 0 0-2.456 2.456Z" />',
            'truck' => '<path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 0 1-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 0 0-3.213-9.193 2.056 2.056 0 0 0-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 0 0-10.026 0 1.106 1.106 0 0 0-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" />',
            default => '<path stroke-linecap="round" stroke-linejoin="round" d="m9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />',
        };
    }
}
