<?php

namespace App\Enums;

enum RevisionActionType: string
{
    case Query = 'query';
    case Resubmit = 'resubmit';

    public function label(): string
    {
        return match ($this) {
            self::Query => 'Correction Query',
            self::Resubmit => 'Resubmitted',
        };
    }
}
