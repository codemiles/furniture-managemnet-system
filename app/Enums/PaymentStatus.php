<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case PartialPaid = 'partial_paid';
    case AllPaid = 'all_paid';
    case Forfeited = 'forfeited';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Unpaid',
            self::PartialPaid => 'Partial Paid',
            self::AllPaid => 'ALL PAID',
            self::Forfeited => 'Forfeited',
        };
    }
}
