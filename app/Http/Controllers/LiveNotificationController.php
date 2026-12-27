<?php

namespace App\Http\Controllers;

use App\Filament\Resources\ErpNotificationResource;
use App\Models\ErpNotification;
use App\Services\OrderInternalNoteService;
use App\Support\ErpDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LiveNotificationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $isInit = $request->boolean('init') || ! $request->has('since_id');
        $sinceId = max(0, (int) $request->query('since_id', 0));
        $baseQuery = ErpNotificationResource::getEloquentQuery();

        $latestId = (int) ((clone $baseQuery)->max('id') ?? 0);
        $unreadCount = (int) (clone $baseQuery)->where('is_read', false)->count();

        $items = [];
        if (! $isInit && $latestId > $sinceId) {
            $items = (clone $baseQuery)
                ->where('id', '>', $sinceId)
                ->where('is_read', false)
                ->orderBy('id')
                ->limit(10)
                ->get()
                ->map(fn (ErpNotification $n): array => [
                    'id' => $n->id,
                    'title' => $n->title,
                    'message' => $n->message,
                    'entity_type' => $n->entity_type,
                    'is_important' => self::isImportantNotification($n),
                    'icon_type' => self::resolveIconType($n),
                    'url' => ErpNotificationResource::resolveTargetUrl($n)
                        ?? ErpNotificationResource::getUrl('index'),
                    'mark_read_url' => route('erp.notifications.read', ['notification' => $n->id]),
                    'time_dhaka' => ErpDate::toDhaka($n->created_at)?->format('h:i A') ?? '',
                ])
                ->values()
                ->all();
        }

        $user = $request->user();
        $pendingNotes = $user
            ? app(OrderInternalNoteService::class)->pendingPopupNotesForUser($user)
            : [];

        return response()->json([
            'latest_id' => $latestId,
            'unread_count' => $unreadCount,
            'items' => $items,
            'pending_internal_notes' => $pendingNotes,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function markRead(Request $request, ErpNotification $notification): Response
    {
        $allowed = ErpNotificationResource::getEloquentQuery()
            ->whereKey($notification->id)
            ->exists();

        abort_unless($allowed, 403);

        if (! $notification->is_read) {
            $notification->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
        }

        return response()->noContent();
    }

    public static function isImportantNotification(ErpNotification $notification): bool
    {
        $entityType = strtolower((string) $notification->entity_type);
        $title = strtolower((string) $notification->title);

        if (in_array($entityType, ['backup', 'auth', 'internal_note'], true)) {
            return true;
        }

        if ($entityType === 'delivery_reminder' && str_contains($title, '1 day left')) {
            return true;
        }

        foreach ([
            'new order',
            'resubmitted',
            'correction needed',
            'stop work',
            'stop-work',
            'order cancelled',
            'backup failed',
            'locked',
            'security',
        ] as $needle) {
            if (str_contains($title, $needle)) {
                return true;
            }
        }

        return false;
    }

    public static function resolveIconType(ErpNotification $notification): string
    {
        $entityType = strtolower((string) $notification->entity_type);
        $title = strtolower((string) $notification->title);

        if ($entityType === 'delivery_reminder') {
            return 'reminder';
        }
        if ($entityType === 'backup' || $entityType === 'auth' || str_contains($title, 'cancel') || str_contains($title, 'stop') || str_contains($title, 'correction')) {
            return 'alert';
        }
        if ($entityType === 'order' || $entityType === 'internal_note') {
            return 'order';
        }

        return 'info';
    }
}
