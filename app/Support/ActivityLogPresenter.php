<?php

namespace App\Support;

use App\Filament\Resources\OrderResource;
use App\Models\ActivityLog;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Formats append-only ActivityLog rows into plain English sentences with category badges,
 * icons, tones, and optional Order deep links — never modifying stored records.
 */
class ActivityLogPresenter
{
    /** @var array<string, array{label: string, tone: string, bg: string, fg: string, border: string}> */
    public const CATEGORIES = [
        'orders' => ['label' => 'Orders', 'tone' => 'amber', 'bg' => '#fffbeb', 'fg' => '#b45309', 'border' => '#fde68a'],
        'payments' => ['label' => 'Payments', 'tone' => 'emerald', 'bg' => '#ecfdf5', 'fg' => '#047857', 'border' => '#a7f3d0'],
        'production' => ['label' => 'Production', 'tone' => 'indigo', 'bg' => '#eef2ff', 'fg' => '#4338ca', 'border' => '#c7d2fe'],
        'delivery' => ['label' => 'Delivery', 'tone' => 'blue', 'bg' => '#eff6ff', 'fg' => '#1d4ed8', 'border' => '#bfdbfe'],
        'notes' => ['label' => 'Notes', 'tone' => 'violet', 'bg' => '#f5f3ff', 'fg' => '#6d28d9', 'border' => '#ddd6fe'],
        'users' => ['label' => 'Users', 'tone' => 'rose', 'bg' => '#fff1f2', 'fg' => '#be123c', 'border' => '#fecdd3'],
        'login' => ['label' => 'Login', 'tone' => 'slate', 'bg' => '#f8fafc', 'fg' => '#334155', 'border' => '#cbd5e1'],
        'system' => ['label' => 'System', 'tone' => 'stone', 'bg' => '#f5f5f4', 'fg' => '#44403c', 'border' => '#d6d3d1'],
    ];

    public static function categoryFor(ActivityLog $log): string
    {
        $code = strtoupper((string) $log->action_code);

        if (str_contains($code, 'LOGIN') || str_contains($code, 'LOGOUT') || str_contains($code, 'AUTH')) {
            return 'login';
        }
        if (str_contains($code, 'USER') || str_contains($code, 'PASSWORD')) {
            return 'users';
        }
        if (str_contains($code, 'PAYMENT') || str_contains($code, 'DUE_COLLECT') || str_contains($code, 'EXPENSE') || str_contains($code, 'KHATA')) {
            return 'payments';
        }
        if (str_contains($code, 'DELIVER') || str_contains($code, 'WHATSAPP') || str_contains($code, 'INVOICE_MARKED')) {
            return 'delivery';
        }
        if (str_contains($code, 'PRODUCTION') || str_contains($code, 'FACTORY') || str_contains($code, 'POLISH') || str_contains($code, 'QC') || str_contains($code, 'STOCK')) {
            return 'production';
        }
        if (str_contains($code, 'NOTE')) {
            return 'notes';
        }
        if (str_contains($code, 'ORDER') || str_contains($code, 'SERVICING') || str_contains($code, 'CUSTOMER') || str_contains($code, 'CATALOG') || str_contains($code, 'CATEGORY')) {
            return 'orders';
        }

        return 'system';
    }

    /**
     * @return array{
     *     id: int,
     *     category: string,
     *     category_meta: array{label: string, tone: string, bg: string, fg: string, border: string},
     *     actor: string,
     *     sentence: string,
     *     raw_summary: string,
     *     action_label: string,
     *     time_short: string,
     *     time_full: string,
     *     group_key: string,
     *     group_label: string,
     *     order_url: ?string
     * }
     */
    public static function present(ActivityLog $log): array
    {
        $category = self::categoryFor($log);
        $meta = self::CATEGORIES[$category] ?? self::CATEGORIES['system'];
        $actor = trim((string) ($log->user?->name ?? 'System'));
        $code = strtoupper((string) $log->action_code);
        $rawSummary = trim((string) $log->action_summary);

        $sentence = self::buildSentence($actor, $code, $rawSummary);

        $dhaka = ErpDate::toDhaka($log->created_at);
        $nowDhaka = ErpDate::nowDhaka();
        $dateKey = $dhaka ? $dhaka->toDateString() : 'unknown';

        if ($dhaka && $dhaka->isSameDay($nowDhaka)) {
            $groupLabel = 'Today';
        } elseif ($dhaka && $dhaka->isSameDay($nowDhaka->copy()->subDay())) {
            $groupLabel = 'Yesterday';
        } else {
            $groupLabel = $dhaka ? $dhaka->format('d M Y') : 'Earlier';
        }

        $orderUrl = null;
        if (strtolower((string) $log->entity_type) === 'order' && filled($log->entity_id)) {
            if (Order::query()->whereKey((int) $log->entity_id)->exists()) {
                $orderUrl = OrderResource::getUrl('view', ['record' => (int) $log->entity_id]);
            }
        }

        return [
            'id' => $log->id,
            'category' => $category,
            'category_meta' => $meta,
            'actor' => $actor,
            'sentence' => $sentence,
            'raw_summary' => $rawSummary,
            'action_label' => Str::of($code)->replace('_', ' ')->lower()->ucfirst()->toString(),
            'time_short' => $dhaka ? $dhaka->format('h:i A') : '—',
            'time_full' => $dhaka ? $dhaka->format('d M Y, h:i A') : '—',
            'group_key' => $dateKey,
            'group_label' => $groupLabel,
            'order_url' => $orderUrl,
        ];
    }

    private static function buildSentence(string $actor, string $code, string $rawSummary): string
    {
        $clean = preg_replace('/\[([^\]]+)\]/', '$1', $rawSummary) ?? $rawSummary;
        $clean = trim($clean);

        if ($code === 'USER_LOGIN') {
            return "{$actor} signed in";
        }
        if ($code === 'USER_LOGOUT') {
            return "{$actor} signed out";
        }
        if ($clean === '') {
            $readable = Str::of($code)->replace('_', ' ')->lower()->toString();

            return "{$actor} {$readable}";
        }

        if (str_starts_with(strtolower($clean), strtolower($actor))) {
            return $clean;
        }

        return "{$actor} — {$clean}";
    }
}
