<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\Login;
use App\Http\Middleware\EnforceRoleIdleTimeout;
use App\Models\LoginChallenge;
use App\Models\User;
use App\Rules\StrongPasswordRule;
use App\Services\Auth\MathChallengeService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

class Step22SecurityAndAuthTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, array $overrides = []): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create(array_merge([
            'name' => 'Test '.$role->label(),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ], $overrides));

        $user->syncRoles([$role->value]);

        return $user;
    }

    private function solveQuestion(string $question): string
    {
        if (preg_match('/(\d+)\s*([+\-×])\s*(\d+)/u', $question, $m)) {
            $a = (int) $m[1];
            $b = (int) $m[3];

            return (string) match ($m[2]) {
                '+' => $a + $b,
                '-' => $a - $b,
                '×' => $a * $b,
            };
        }

        $this->fail("Could not parse math challenge: {$question}");
    }

    public function test_strong_password_rules_enforce_role_lengths_and_complexity(): void
    {
        // Staff requires >= 10 chars + upper, lower, digit, special
        $staffRule = [new StrongPasswordRule(UserRole::SalesManager)];
        $this->assertTrue(Validator::make(['p' => 'Abcdef1!9'], ['p' => $staffRule])->fails()); // 9 chars
        $this->assertTrue(Validator::make(['p' => 'abcdefgh1!'], ['p' => $staffRule])->fails()); // no upper
        $this->assertTrue(Validator::make(['p' => 'ABCDEFGH1!'], ['p' => $staffRule])->fails()); // no lower
        $this->assertTrue(Validator::make(['p' => 'Abcdefgh!!'], ['p' => $staffRule])->fails()); // no digit
        $this->assertTrue(Validator::make(['p' => 'Abcdefgh12'], ['p' => $staffRule])->fails()); // no special
        $this->assertFalse(Validator::make(['p' => 'Abcdefg1!2'], ['p' => $staffRule])->fails()); // 10 chars valid

        // Super Admin requires >= 12 chars
        $adminRule = [new StrongPasswordRule(UserRole::SuperAdmin)];
        $this->assertTrue(Validator::make(['p' => 'Abcdefg1!23'], ['p' => $adminRule])->fails()); // 11 chars
        $this->assertFalse(Validator::make(['p' => 'Abcdefgh1!23'], ['p' => $adminRule])->fails()); // 12 chars valid
    }

    public function test_single_screen_login_requires_server_stored_math_challenge(): void
    {
        $sales = $this->createUser(UserRole::SalesManager);

        $component = Livewire::test(Login::class);

        $challenge = LoginChallenge::query()->latest('created_at')->first();
        $this->assertNotNull($challenge);
        $this->assertNull($challenge->used_at);
        $component->assertSee($challenge->question);

        // Wrong math answer fails and refreshes to a new challenge visibly
        $component
            ->set('data.login', $sales->phone)
            ->set('data.password', 'StrongPass!123')
            ->set('data.challenge_answer', '9999')
            ->call('authenticate')
            ->assertHasErrors(['data.challenge_answer']);
        $this->assertGuest();

        $freshChallenge = LoginChallenge::query()->whereNull('used_at')->latest('created_at')->first();
        $this->assertNotNull($freshChallenge);
        $this->assertNotSame($challenge->id, $freshChallenge->id);
        $component->assertSee($freshChallenge->question);

        $answer = $this->solveQuestion($freshChallenge->question);

        $component
            ->set('data.login', $sales->phone)
            ->set('data.password', 'StrongPass!123')
            ->set('data.challenge_answer', $answer)
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($sales);
        $freshChallenge->refresh();
        $this->assertNotNull($freshChallenge->used_at);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $sales->id,
            'action_code' => 'LOGIN_SUCCESS',
        ]);
    }

    public function test_math_challenge_is_single_use_and_expires_after_two_minutes(): void
    {
        $user = $this->createUser(UserRole::ShowroomManager);
        $service = app(MathChallengeService::class);

        $challenge = $service->issue($user, '127.0.0.1');
        $answer = $this->solveQuestion($challenge->question);

        $this->assertTrue($service->verify($challenge->id, $user, $answer));
        // Reusing the same challenge fails
        $this->assertFalse($service->verify($challenge->id, $user, $answer));

        // Expired challenge fails
        $expired = $service->issue($user, '127.0.0.1');
        $expiredAnswer = $this->solveQuestion($expired->question);
        $expired->update(['expires_at' => now()->subSecond()]);

        $this->assertFalse($service->verify($expired->id, $user, $expiredAnswer));
    }

    public function test_five_failed_logins_lock_account_for_15_minutes_and_notify_super_admin(): void
    {
        $sales = $this->createUser(UserRole::SalesManager);

        $component = Livewire::test(Login::class);

        for ($i = 1; $i <= 5; $i++) {
            $challenge = LoginChallenge::query()->whereNull('used_at')->latest('created_at')->firstOrFail();
            $component
                ->set('data.login', $sales->email)
                ->set('data.password', 'WrongPass!999')
                ->set('data.challenge_answer', $this->solveQuestion($challenge->question))
                ->call('authenticate')
                ->assertHasErrors(['data.login']);
        }

        $sales->refresh();
        $this->assertTrue($sales->isLocked());
        $this->assertNotNull($sales->locked_until);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::SuperAdmin->value,
            'entity_type' => 'security',
            'entity_id' => $sales->id,
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $sales->id,
            'action_code' => 'ACCOUNT_LOCKED',
        ]);

        // Even correct password & math answer is blocked while locked
        $challenge = LoginChallenge::query()->whereNull('used_at')->latest('created_at')->firstOrFail();
        $component
            ->set('data.login', $sales->email)
            ->set('data.password', 'StrongPass!123')
            ->set('data.challenge_answer', $this->solveQuestion($challenge->question))
            ->call('authenticate')
            ->assertHasErrors(['data.login']);
        $this->assertGuest();
    }

    public function test_admin_created_user_must_change_password_on_first_login(): void
    {
        $sales = $this->createUser(UserRole::SalesManager, [
            'must_change_password' => true,
        ]);

        $this->actingAs($sales)
            ->get('/erp')
            ->assertRedirect(route('filament.admin.pages.force-password-change'));

        $this->actingAs($sales)
            ->get('/erp/force-password-change')
            ->assertOk();
    }

    public function test_role_based_idle_timeouts_and_inactive_status_revoke_session(): void
    {
        $showroom = $this->createUser(UserRole::ShowroomManager);

        // Showroom Manager: 30 min limit -> 31 min idle triggers logout
        $this->actingAs($showroom)
            ->withSession([EnforceRoleIdleTimeout::SESSION_KEY => now()->subMinutes(31)->timestamp])
            ->get('/erp')
            ->assertRedirect('/erp/login');
        $this->assertGuest();

        // Sales Manager: 60 min limit -> 45 min idle stays logged in
        $sales = $this->createUser(UserRole::SalesManager);
        $this->actingAs($sales)
            ->withSession([EnforceRoleIdleTimeout::SESSION_KEY => now()->subMinutes(45)->timestamp])
            ->get('/erp')
            ->assertOk();
        $this->assertAuthenticatedAs($sales);

        // Sales Manager at 61 min idle -> logged out
        $this->actingAs($sales)
            ->withSession([EnforceRoleIdleTimeout::SESSION_KEY => now()->subMinutes(61)->timestamp])
            ->get('/erp')
            ->assertRedirect('/erp/login');
        $this->assertGuest();

        // Deactivated user -> immediately logged out
        $sales->update(['status' => UserStatus::Inactive]);
        $this->actingAs($sales)
            ->withSession([EnforceRoleIdleTimeout::SESSION_KEY => now()->timestamp])
            ->get('/erp')
            ->assertRedirect('/erp/login');
        $this->assertGuest();
    }
}
