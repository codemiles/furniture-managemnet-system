<?php

namespace App\Enums;

enum DeliveryMethod: string
{
    case CompanyVan = 'company_van';
    case Courier = 'courier';
    case CustomerPickup = 'customer_pickup';

    public function label(): string
    {
        return match ($this) {
            self::CompanyVan => 'Company Van',
            self::Courier => 'Courier',
            self::CustomerPickup => 'Customer Pickup',
        };
    }
}
