<?php

namespace App\Models;

use App\Enums\ServicingTicketStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServicingTicket extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'created_by_id',
        'issue_details',
        'servicing_cost',
        'status',
        'resolved_by_id',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'servicing_cost' => 'decimal:2',
            'status' => ServicingTicketStatus::class,
            'resolved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
