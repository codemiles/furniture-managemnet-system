<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KhataLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'factory_manager_id',
        'entry_date',
        'category',
        'short_note',
        'total_amount',
        'photo_urls',
        'is_verified_by_admin',
        'verified_by_id',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'total_amount' => 'decimal:2',
            'photo_urls' => 'array',
            'is_verified_by_admin' => 'boolean',
            'verified_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function factoryManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'factory_manager_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_id');
    }
}
