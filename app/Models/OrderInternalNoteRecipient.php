<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderInternalNoteRecipient extends Model
{
    protected $fillable = [
        'note_id',
        'user_id',
        'seen_at',
        'acknowledged_at',
    ];

    protected function casts(): array
    {
        return [
            'seen_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function note(): BelongsTo
    {
        return $this->belongsTo(OrderInternalNote::class, 'note_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
