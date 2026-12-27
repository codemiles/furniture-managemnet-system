<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderInternalNote extends Model
{
    protected $fillable = [
        'order_id',
        'author_id',
        'author_role',
        'body',
        'voice_path',
        'voice_mime',
        'voice_duration_seconds',
        'hidden_at',
        'hidden_by_id',
    ];

    protected function casts(): array
    {
        return [
            'voice_duration_seconds' => 'integer',
            'hidden_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function hiddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_by_id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at');
    }

    public function roleLabel(): string
    {
        $role = UserRole::tryFrom((string) ($this->author_role ?? ''));

        return $role ? $role->label() : ucwords(str_replace('_', ' ', (string) ($this->author_role ?: 'Staff')));
    }
}
