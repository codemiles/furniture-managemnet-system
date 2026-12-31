<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderInternalNote extends Model
{
    protected $fillable = [
        'order_id',
        'parent_note_id',
        'author_id',
        'author_role',
        'recipient_scope',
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

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_note_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(OrderInternalNoteRecipient::class, 'note_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(OrderInternalNoteReaction::class, 'note_id');
    }

    public function sentToLabel(): string
    {
        if (($this->recipient_scope ?? 'everyone') === 'everyone') {
            return 'Everyone';
        }

        $names = $this->recipients
            ->map(fn (OrderInternalNoteRecipient $r): string => (string) ($r->user?->name ?? ''))
            ->filter(fn (string $n): bool => $n !== '')
            ->values()
            ->all();

        return $names !== [] ? implode(', ', $names) : 'Selected staff';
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
