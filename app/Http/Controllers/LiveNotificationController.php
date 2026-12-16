<?php

namespace App\Http\Controllers;

use App\Filament\Resources\ErpNotificationResource;
use App\Models\ErpNotification;
use App\Support\ErpDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
                ->limit(5)
                ->get()
                ->map(fn (ErpNotification $n): array => [
                    'id' => $n->id,
                    'title' => $n->title,
                    'message' => $n->message,
                    'entity_type' => $n->entity_type,
                    'url' => ErpNotificationResource::resolveTargetUrl($n)
                        ?? ErpNotificationResource::getUrl('index'),
                    'time_dhaka' => ErpDate::toDhaka($n->created_at)?->format('h:i A') ?? '',
                ])
                ->values()
                ->all();
        }

        return response()->json([
            'latest_id' => $latestId,
            'unread_count' => $unreadCount,
            'items' => $items,
        ])->header('Cache-Control', 'no-store, private');
    }
}
