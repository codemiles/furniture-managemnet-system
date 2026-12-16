<?php

namespace App\Models;

use App\Enums\AttachmentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderAttachment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'order_item_id',
        'attachment_type',
        'file_url',
        'caption',
        'uploaded_by_id',
    ];

    protected function casts(): array
    {
        return [
            'attachment_type' => AttachmentType::class,
            'created_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }
}
