<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ProfilePageTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role, string $password = 'OldStrong!123'): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label().' User',
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.uniqid().'@rahima.test',
            'password' => Hash::make($password),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'last_login_at' => now(),
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_all_five_roles_see_redesigned_profile_and_correct_password_min_length(): void
    {
        $roles = [
            [UserRole::SuperAdmin, 12],
            [UserRole::Admin, 10],
            [UserRole::ShowroomManager, 10],
            [UserRole::SalesManager, 10],
            [UserRole::FactoryManager, 10],
        ];

        foreach ($roles as [$role, $expectedMin]) {
            $user = $this->createStaff($role);

            $this->actingAs($user)
                ->get('/erp/profile')
                ->assertOk()
                ->assertSee($user->name)
                ->assertSee($role->label())
                ->assertSee('Personal info')
                ->assertSee('Contact admin to change your phone number')
                ->assertSee('Tap to change photo')
                ->assertSee('Change password')
                ->assertSee('Last login')
                ->assertSee('Sign out')
                ->assertDontSee('Drag & Drop');

            Livewire::actingAs($user)
                ->test(EditProfile::class)
                ->call('togglePasswordForm')
                ->assertSee("At least {$expectedMin} characters")
                ->assertSee('Confirm new password')
                ->assertSee('Changing your password will sign you out on other devices.');

            $this->flushSession();
        }
    }

    public function test_separate_personal_info_avatar_and_password_saves_work_independently(): void
    {
        Storage::fake('public');

        $sales = $this->createStaff(UserRole::SalesManager, 'CurrentPass!1');
        $other = $this->createStaff(UserRole::ShowroomManager, 'OtherPass!123');
        $originalPasswordHash = $sales->password;

        // 1. Personal Info saves without touching password; duplicate email is rejected
        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->call('startEditPersonalInfo')
            ->set('profileName', 'Shakil Ahmed')
            ->set('profileEmail', $other->email)
            ->call('savePersonalInfo')
            ->assertHasErrors(['profileEmail'])
            ->set('profileEmail', 'shakil.updated@rahima.test')
            ->call('savePersonalInfo')
            ->assertHasNoErrors();

        $sales->refresh();
        $this->assertSame('Shakil Ahmed', $sales->name);
        $this->assertSame('shakil.updated@rahima.test', $sales->email);
        $this->assertSame($originalPasswordHash, $sales->password);

        // 2. Avatar upload & removal
        $avatar = UploadedFile::fake()->image('me.jpg', 400, 400);
        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->set('avatarUpload', $avatar)
            ->call('saveAvatar')
            ->assertHasNoErrors();

        $sales->refresh();
        $this->assertNotNull($sales->avatar_url);
        Storage::disk('public')->assertExists($sales->avatar_url);

        $savedPath = $sales->avatar_url;
        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->call('removeAvatar')
            ->assertHasNoErrors();

        $sales->refresh();
        $this->assertNull($sales->avatar_url);
        Storage::disk('public')->assertMissing($savedPath);

        // 3. Password change enforces current password, StrongPasswordRule, and confirmation match
        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->call('togglePasswordForm')
            ->set('currentPassword', 'WrongPass!1')
            ->set('newPassword', 'NewStrong!12')
            ->set('newPasswordConfirmation', 'NewStrong!12')
            ->call('savePassword')
            ->assertHasErrors(['currentPassword'])
            ->set('currentPassword', 'CurrentPass!1')
            ->set('newPassword', 'NewStrong!12')
            ->set('newPasswordConfirmation', 'Mismatch!123')
            ->call('savePassword')
            ->assertHasErrors(['newPasswordConfirmation'])
            ->set('newPasswordConfirmation', 'NewStrong!12')
            ->call('savePassword')
            ->assertHasNoErrors();

        $sales->refresh();
        $this->assertTrue(Hash::check('NewStrong!12', $sales->password));
        $this->assertNotNull($sales->password_changed_at);

        // 4. Super Admin enforces 12-character minimum
        $this->flushSession();
        $superAdmin = $this->createStaff(UserRole::SuperAdmin, 'SuperOldPass!1');
        Livewire::actingAs($superAdmin)
            ->test(EditProfile::class)
            ->call('togglePasswordForm')
            ->set('currentPassword', 'SuperOldPass!1')
            ->set('newPassword', 'Short!1234') // 10 chars — rejected for super_admin
            ->set('newPasswordConfirmation', 'Short!1234')
            ->call('savePassword')
            ->assertHasErrors(['newPassword'])
            ->set('newPassword', 'SuperNewPass!12')
            ->set('newPasswordConfirmation', 'SuperNewPass!12')
            ->call('savePassword')
            ->assertHasNoErrors();
    }
}
