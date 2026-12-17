<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\IdSequence;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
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

        // Never create demo users or default passwords in production; use `php artisan erp:create-admin`.
        if (app()->isProduction()) {
            $this->command?->info('Production mode: roles and sequences seeded without demo/default admin user.');

            return;
        }

        $email = (string) env('SEED_ADMIN_EMAIL', 'admin@rahimaenterprise.local');
        $rawPassword = (string) env('SEED_ADMIN_PASSWORD', 'Admin@123456!');

        $admin = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Super Admin',
                'phone' => (string) env('SEED_ADMIN_PHONE', '01700000001'),
                'password' => Hash::make($rawPassword),
                'role' => UserRole::SuperAdmin,
                'designation' => 'Owner / Super Admin',
                'status' => UserStatus::Active,
                'must_change_password' => false,
                'password_changed_at' => now(),
            ]
        );

        $admin->syncRoles([UserRole::SuperAdmin->value]);
    }
}
