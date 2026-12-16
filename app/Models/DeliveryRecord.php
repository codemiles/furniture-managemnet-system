<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryRecord extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'recorded_by_id',
        'delivery_method',
        'driver_name',
        'driver_phone',
        'vehicle_no',
        'receiver_name',
        'receiver_phone',
        'due_collected_on_delivery',
        'due_payment_method',
        'delivery_notes',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'due_collected_on_delivery' => 'decimal:2',
            'delivered_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
