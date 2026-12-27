<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushRetryItem extends Model
{
    public $timestamps = false;

    protected $table = 'push_retry_queue';

    protected $fillable = [
        'subscription_id',
        'payload_json',
        'attempts',
        'available_at',
        'last_error',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class, 'subscription_id');
    }
}
