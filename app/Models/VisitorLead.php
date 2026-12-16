<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorLead extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'showroom_manager_id',
        'visitor_name',
        'phone',
        'interested_model',
        'notes',
        'follow_up_date',
    ];

    protected function casts(): array
    {
        return [
            'follow_up_date' => 'date',
            'created_at' => 'datetime',
        ];
    }

    public function showroomManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'showroom_manager_id');
    }
}
