<?php

namespace App\Rules;

use App\Enums\UserRole;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class StrongPasswordRule implements ValidationRule
{
    public function __construct(
        private readonly UserRole $role = UserRole::SalesManager,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $password = (string) $value;
        $minLength = $this->role->minPasswordLength();

        if (mb_strlen($password) < $minLength) {
            $fail("The {$attribute} must be at least {$minLength} characters for {$this->role->label()}.");

            return;
        }

        if (! preg_match('/[A-Z]/', $password)) {
            $fail("The {$attribute} must contain at least one uppercase letter.");

            return;
        }

        if (! preg_match('/[a-z]/', $password)) {
            $fail("The {$attribute} must contain at least one lowercase letter.");

            return;
        }

        if (! preg_match('/[0-9]/', $password)) {
            $fail("The {$attribute} must contain at least one number.");

            return;
        }

        if (! preg_match('/[^A-Za-z0-9]/', $password)) {
            $fail("The {$attribute} must contain at least one special character.");
        }
    }
}
