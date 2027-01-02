<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $fillable = [
        'customer_code',
        'full_name',
        'primary_phone',
        'alt_phone',
        'email',
        'street_address',
        'area_thana',
        'district',
        'created_by_id',
        'edit_count',
        'last_edited_at',
        'last_edited_by_id',
    ];

    protected function casts(): array
    {
        return [
            'edit_count' => 'integer',
            'last_edited_at' => 'datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function lastEditedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_edited_by_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
