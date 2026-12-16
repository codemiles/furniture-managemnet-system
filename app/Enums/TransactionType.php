<?php

namespace App\Enums;

enum TransactionType: string
{
    case Advance = 'advance';
    case DueCollection = 'due_collection';
    case Forfeit = 'forfeit';

    public function label(): string
    {
        return match ($this) {
            self::Advance => 'Advance',
            self::DueCollection => 'Due Collection',
            self::Forfeit => 'Forfeit Marker',
        };
    }
}
