<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderInternalNoteReaction extends Model
{
    public const LIKE = 'like';

    public const DISLIKE = 'dislike';

    protected $fillable = [
        'note_id',
        'user_id',
        'reaction',
    ];

    public function note(): BelongsTo
    {
        return $this->belongsTo(OrderInternalNote::class, 'note_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
