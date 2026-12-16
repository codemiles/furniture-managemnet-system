<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class BangladeshPhoneRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $phone = trim((string) $value);

        if (! preg_match('/^01[0-9]{9}$/', $phone)) {
            $fail("The {$attribute} must be an 11-digit Bangladesh mobile number (01XXXXXXXXX).");
        }
    }
}
