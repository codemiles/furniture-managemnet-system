<?php

namespace App\Rules;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class StrongPasswordRule implements ValidationRule
{
    public const MIN_LENGTH = 8;

    /** @var array<int, string> */
    public const COMMON_PASSWORDS = [
        '12345678',
        '123456789',
        '1234567890',
        '00000000',
        '11111111',
        '22222222',
        '33333333',
        '44444444',
        '55555555',
        '66666666',
        '77777777',
        '88888888',
        '99999999',
        '87654321',
        'password',
        'password1',
        'password123',
        'qwertyui',
        'qwerty123',
        'abcdefgh',
        'abcd1234',
        'admin123',
        'admin1234',
        'welcome1',
        'iloveyou',
        'letmein1',
        'pass1234',
        'bangladesh',
    ];

    public function __construct(
        private readonly ?UserRole $role = null,
        private readonly ?string $email = null,
        private readonly ?string $name = null,
        private readonly ?string $phone = null,
    ) {}

    public static function forUser(?User $user): self
    {
        return new self(
            role: $user?->role,
            email: $user?->email,
            name: $user?->name,
            phone: $user?->phone,
        );
    }

    public static function forIdentity(?string $email = null, ?string $name = null, ?string $phone = null, ?UserRole $role = null): self
    {
        return new self(
            role: $role,
            email: $email,
            name: $name,
            phone: $phone,
        );
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $password = (string) $value;

        if (mb_strlen($password) < self::MIN_LENGTH) {
            $fail('Password must be at least '.self::MIN_LENGTH.' characters.');

            return;
        }

        $normalized = mb_strtolower(trim($password));

        if (in_array($normalized, self::COMMON_PASSWORDS, true)) {
            $fail('This password is too common. Please choose a different password.');

            return;
        }

        $identityCandidates = array_filter([
            $this->email ? mb_strtolower(trim($this->email)) : null,
            $this->name ? mb_strtolower(trim($this->name)) : null,
            $this->phone ? mb_strtolower(trim($this->phone)) : null,
        ]);

        // Also check email local part (username before @) and digits-only phone match
        if ($this->email && str_contains($this->email, '@')) {
            $localPart = mb_strtolower(trim(explode('@', $this->email, 2)[0]));
            if ($localPart !== '') {
                $identityCandidates[] = $localPart;
            }
        }

        if (in_array($normalized, $identityCandidates, true)) {
            $fail('Password cannot be the same as your email, name, or phone number.');

            return;
        }

        if ($this->phone) {
            $phoneDigits = preg_replace('/\D+/', '', $this->phone) ?: '';
            $passwordDigits = preg_replace('/\D+/', '', $password) ?: '';
            if ($phoneDigits !== '' && $passwordDigits === $phoneDigits && $passwordDigits === trim($password)) {
                $fail('Password cannot be the same as your email, name, or phone number.');
            }
        }
    }
}
