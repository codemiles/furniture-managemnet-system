<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\IdSequence;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleAndAdminSeeder extends Seeder
{
    public function run(): void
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

        $email = (string) env('SEED_ADMIN_EMAIL', 'admin@rahimaenterprise.local');
        $rawPassword = (string) env('SEED_ADMIN_PASSWORD', '');
        $mustChange = false;

        if ($rawPassword === '') {
            if (app()->isProduction()) {
                $rawPassword = Str::password(16);
                $mustChange = true;
                $this->command?->warn("Generated one-time production Super Admin password for {$email}: {$rawPassword}");
            } else {
                $rawPassword = 'Admin@123456!';
            }
        } elseif (app()->isProduction()) {
            $mustChange = true;
        }

        $admin = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Super Admin',
                'phone' => (string) env('SEED_ADMIN_PHONE', '01700000001'),
                'password' => Hash::make($rawPassword),
                'role' => UserRole::SuperAdmin,
                'designation' => 'Owner / Super Admin',
                'status' => UserStatus::Active,
                'must_change_password' => $mustChange,
                'password_changed_at' => $mustChange ? null : now(),
            ]
        );

        $admin->syncRoles([UserRole::SuperAdmin->value]);
    }
}
