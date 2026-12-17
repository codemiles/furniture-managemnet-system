<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class OrderStatusHistory extends Model
{
    protected $table = 'order_status_history';

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('order_status_history is append-only: UPDATE is forbidden.');
        });

        static::deleting(static function (): never {
            throw new LogicException('order_status_history is append-only: DELETE is forbidden.');
        });
    }

    protected $fillable = [
        'order_id',
        'from_status',
        'to_status',
        'changed_by_id',
        'changed_by_role',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_id');
    }
}
