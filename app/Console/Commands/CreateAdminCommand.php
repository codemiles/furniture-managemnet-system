<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\IdSequence;
use App\Models\User;
use App\Rules\BangladeshPhoneRule;
use App\Rules\StrongPasswordRule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class CreateAdminCommand extends Command
{
    protected $signature = 'erp:create-admin
                            {--name= : Full Name of the Super Admin}
                            {--email= : Email Address of the Super Admin}
                            {--phone= : Bangladesh phone number (e.g. 017XXXXXXXX)}
                            {--password= : Strong password (min 12 chars, upper/lower/number/symbol)}';

    protected $description = 'Create a Super Admin user (interactive or via CLI options) with strong password validation';

    public function handle(): int
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (UserRole::cases() as $role) {
            Role::firstOrCreate([
                'name' => $role->value,
                'guard_name' => 'web',
            ]);
        }

        IdSequence::firstOrCreate(['name' => 'customer_code'], ['current_value' => 0]);
        IdSequence::firstOrCreate(['name' => 'invoice_no'], ['current_value' => 0]);

        $nameOpt = $this->option('name');
        $emailOpt = $this->option('email');
        $phoneOpt = $this->option('phone');
        $passwordOpt = $this->option('password');

        $name = trim((string) ($nameOpt !== null && $nameOpt !== '' ? $nameOpt : $this->ask('Full Name')));
        $email = strtolower(trim((string) ($emailOpt !== null && $emailOpt !== '' ? $emailOpt : $this->ask('Email Address'))));
        $phone = trim((string) ($phoneOpt !== null && $phoneOpt !== '' ? $phoneOpt : $this->ask('Phone Number (e.g. 017XXXXXXXX)')));

        if ($passwordOpt !== null && $passwordOpt !== '') {
            $password = (string) $passwordOpt;
            $passwordConfirmation = $password;
        } else {
            $password = (string) $this->secret('Password (min 12 chars, upper/lower/number/symbol)');
            $passwordConfirmation = (string) $this->secret('Confirm Password');
        }

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:20', new BangladeshPhoneRule],
            'password' => ['required', 'confirmed', new StrongPasswordRule(UserRole::SuperAdmin)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::query()->create([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make($password),
            'role' => UserRole::SuperAdmin,
            'designation' => 'Owner / Super Admin',
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ]);

        $user->syncRoles([UserRole::SuperAdmin->value]);

        $this->info("Super Admin [{$user->email}] created successfully.");

        return self::SUCCESS;
    }
}
