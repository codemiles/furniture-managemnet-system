<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShowroomExpense extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'showroom_manager_id',
        'expense_date',
        'expense_head',
        'amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function showroomManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'showroom_manager_id');
    }
}
