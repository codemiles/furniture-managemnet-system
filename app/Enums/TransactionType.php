<?php

namespace App\Enums;

enum TransactionType: string
{
    case Advance = 'advance';
    case DueCollection = 'due_collection';
    case Refund = 'refund';
    case Forfeit = 'forfeit';

    public function label(): string
    {
        return match ($this) {
            self::Advance => 'Advance',
            self::DueCollection => 'Due Collection',
            self::Refund => 'Refund',
            self::Forfeit => 'Forfeit Marker',
        };
    }
}
