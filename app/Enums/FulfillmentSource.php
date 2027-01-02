<?php

namespace App\Enums;

enum FulfillmentSource: string
{
    case Factory = 'factory';
    case ShowroomStock = 'showroom_stock';
    case Readymade = 'readymade';

    public function label(): string
    {
        return match ($this) {
            self::Factory => 'Factory Production',
            self::ShowroomStock => 'Showroom Ready Stock',
            self::Readymade => 'Readymade',
        };
    }
}
