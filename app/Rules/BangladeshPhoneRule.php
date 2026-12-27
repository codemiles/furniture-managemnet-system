<?php

namespace App\Rules;

use App\Support\BangladeshPhone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class BangladeshPhoneRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! BangladeshPhone::isValid(is_scalar($value) ? (string) $value : null)) {
            $fail("The {$attribute} must be a valid 11-digit Bangladesh mobile number (01XXXXXXXXX).");
        }
    }
}
