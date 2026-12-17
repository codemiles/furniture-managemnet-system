<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('activity_logs is append-only: UPDATE is forbidden.');
        });

        static::deleting(static function (): never {
            throw new LogicException('activity_logs is append-only: DELETE is forbidden.');
        });
    }

    protected $fillable = [
        'user_id',
        'user_role',
        'action_code',
        'action_summary',
        'entity_type',
        'entity_id',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
