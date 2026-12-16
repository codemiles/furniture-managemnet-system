<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderChangeRequest extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'requested_by_id',
        'change_type',
        'change_reason',
        'change_summary',
        'old_payload',
        'new_payload',
        'price_delta',
        'new_delivery_date',
        'factory_acknowledged_by_id',
        'factory_acknowledged_at',
    ];

    protected function casts(): array
    {
        return [
            'old_payload' => 'array',
            'new_payload' => 'array',
            'price_delta' => 'decimal:2',
            'new_delivery_date' => 'date',
            'factory_acknowledged_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
