<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class ActivityLogger
{
    public function log(
        string $actionCode,
        string $actionSummary,
        ?User $user = null,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $ipAddress = null,
    ): ActivityLog {
        $actor = $user ?? Auth::user();

        return ActivityLog::query()->create([
            'user_id' => $actor?->id,
            'user_role' => $actor?->role?->value,
            'action_code' => $actionCode,
            'action_summary' => $actionSummary,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'ip_address' => $ipAddress ?? Request::ip(),
        ]);
    }
}
