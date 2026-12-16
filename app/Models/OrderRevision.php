<?php

namespace App\Models;

use App\Enums\RevisionActionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderRevision extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'sender_id',
        'sender_role',
        'message',
        'action_type',
    ];

    protected function casts(): array
    {
        return [
            'action_type' => RevisionActionType::class,
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
