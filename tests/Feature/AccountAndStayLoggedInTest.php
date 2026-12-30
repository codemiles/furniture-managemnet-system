<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Models\LoginChallenge;
use App\Models\User;
use App\Rules\StrongPasswordRule;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

class AccountAndStayLoggedInTest extends TestCase
{
    use RefreshDatabase;

    private function solveMath(string $question): string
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

    private function makeUser(UserRole $role = UserRole::SalesManager, string $password = 'furniture99'): User
    {
        $user = User::query()->create([
            'name' => 'Staff Tester',
            'phone' => '01755667788',
            'email' => 'tester.'.uniqid().'@example.test',
            'password' => Hash::make($password),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_shared_password_rule_accepts_simple_8_char_and_blocks_common_and_identity_passwords(): void
    {
        $rule = [StrongPasswordRule::forIdentity('demo.user@example.test', 'Demo User', '01755667788')];

        // Simple 8+ char lowercase password passes (no upper/digit/symbol required)
        $this->assertFalse(Validator::make(['p' => 'teakwood'], ['p' => $rule])->fails());

        // Under 8 chars rejected
        $this->assertTrue(Validator::make(['p' => 'teakwoo'], ['p' => $rule])->fails());

        // Common passwords rejected
        foreach (['12345678', 'password', '11111111', '00000000', 'qwertyui', 'PASSWORD'] as $bad) {
            $this->assertTrue(Validator::make(['p' => $bad], ['p' => $rule])->fails(), "Expected [{$bad}] to fail");
        }

        // Matching email, local username, name, or phone rejected
        foreach (['demo.user@example.test', 'demo.user', 'Demo User', '01755667788'] as $same) {
            $this->assertTrue(Validator::make(['p' => $same], ['p' => $rule])->fails(), "Expected [{$same}] to fail");
        }
    }

    public function test_password_change_logs_out_other_sessions(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $user = $this->makeUser(UserRole::SalesManager, 'oldwood99');

        DB::table('sessions')->insert([
            'id' => 'other-device-session-1',
            'user_id' => $user->id,
            'ip_address' => '10.0.0.2',
            'user_agent' => 'Other Phone',
            'payload' => base64_encode('other'),
            'last_activity' => now()->timestamp,
        ]);

        Livewire::actingAs($user)
            ->test(EditProfile::class)
            ->call('togglePasswordForm')
            ->set('currentPassword', 'oldwood99')
            ->set('newPassword', 'newwood99')
            ->set('newPasswordConfirmation', 'newwood99')
            ->call('savePassword')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session-1']);
        $this->assertTrue(Hash::check('newwood99', $user->fresh()->password));
    }

    public function test_session_config_is_30_days_rolling_and_remember_me_persists_after_session_expires_until_sign_out(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        // 1. Hard-set 30-day session config (no .env edit required)
        $this->assertGreaterThanOrEqual(43200, (int) config('session.lifetime'));
        $this->assertFalse((bool) config('session.expire_on_close'));
        $this->assertTrue((bool) config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));

        // 2. Service worker never caches auth/login/HTML pages
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertIsString($sw);
        $this->assertStringContainsString("request.mode === 'navigate'", $sw);
        $this->assertStringContainsString("path.indexOf('/erp') === 0", $sw);
        $this->assertStringContainsString("path.indexOf('/login') === 0", $sw);

        // 3. Login via panel enables remember-me by default and sets remember_token
        $user = $this->makeUser(UserRole::ShowroomManager, 'teaktable9');

        $loginComponent = Livewire::test(Login::class)
            ->assertSet('data.remember', true);

        $challenge = LoginChallenge::query()->latest('created_at')->firstOrFail();

        $loginComponent
            ->set('data.login', $user->email)
            ->set('data.password', 'teaktable9')
            ->set('data.challenge_answer', $this->solveMath($challenge->question))
            ->call('authenticate')
            ->assertHasNoErrors();

        $user->refresh();
        $this->assertNotNull($user->getRememberToken());

        // Capture the remember cookie value queued by Laravel's SessionGuard
        $recallerName = Auth::guard('web')->getRecallerName();
        $recallerValue = $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$user->getAuthPassword();

        // 4. Simulate normal session expiring completely (flush session + logout in-memory user)
        //    Sending ONLY the remember cookie must re-authenticate the user seamlessly.
        $this->flushSession();
        Auth::guard('web')->forgetUser();

        $this->withCookie($recallerName, $recallerValue)
            ->get('/erp')
            ->assertOk();
        $this->assertAuthenticatedAs($user);

        // 5. Sign out clears the remember token so the old remember cookie no longer authenticates
        $oldRecallerValue = $recallerValue;
        Livewire::actingAs($user)
            ->test(EditProfile::class)
            ->call('signOut')
            ->assertRedirect('/erp/login');

        $this->flushSession();
        Auth::guard('web')->forgetUser();

        $this->withCookie($recallerName, $oldRecallerValue)
            ->get('/erp')
            ->assertRedirect('/erp/login');
        $this->assertGuest();
    }

    public function test_login_page_renders_mobile_friendly_ui_and_does_not_leak_email_existence(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $this->get('/erp/login')
            ->assertOk()
            ->assertSee('Sign in to Furniture ERP')
            ->assertSee('Security Check')
            ->assertSee('Keep me signed in')
            ->assertSee('inputmode="numeric"', false);

        // Non-existent email returns generic credential error (never reveals whether email exists)
        LoginChallenge::query()->delete();
        $component = Livewire::test(Login::class);
        $challenge = LoginChallenge::query()->firstOrFail();

        $component
            ->set('data.login', 'nonexistent@example.test')
            ->set('data.password', 'somepassword')
            ->set('data.challenge_answer', $this->solveMath($challenge->question))
            ->call('authenticate')
            ->assertHasErrors(['data.login']);

        $this->assertGuest();
    }

    public function test_user_can_login_with_email_or_phone_in_any_bd_format(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = $this->makeUser(UserRole::SalesManager, 'PhoneLoginPass1');
        $user->forceFill([
            'email' => 'phone.login@rahima.test',
            'phone' => '01755443322',
        ])->save();

        foreach ([
            'phone.login@rahima.test',
            'PHONE.LOGIN@RAHIMA.TEST',
            '01755443322',
            '+8801755443322',
            '+88 01755-443 322',
            '০১৭৫৫৪৪৩৩২২',
        ] as $identifier) {
            auth()->logout();
            session()->flush();
            LoginChallenge::query()->delete();

            $component = Livewire::test(Login::class);
            $challenge = LoginChallenge::query()->firstOrFail();

            $component
                ->set('data.login', $identifier)
                ->set('data.password', 'PhoneLoginPass1')
                ->set('data.challenge_answer', $this->solveMath($challenge->question))
                ->call('authenticate')
                ->assertHasNoErrors();

            $this->assertAuthenticatedAs($user);
        }
    }
}
