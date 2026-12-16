<?php

namespace App\Enums;

enum ServicingTicketStatus: string
{
    case Required = 'required';
    case Done = 'done';

    public function label(): string
    {
        return match ($this) {
            self::Required => 'Required',
            self::Done => 'Done',
        };
    }
}
