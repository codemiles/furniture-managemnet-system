<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\SessionRevocationService;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

class CpanelReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_env_example_and_guide_have_no_redis_and_include_cpanel_requirements(): void
    {
        $envExample = file_get_contents(base_path('.env.example'));
        $this->assertIsString($envExample);
        $this->assertStringContainsString('APP_ENV=production', $envExample);
        $this->assertStringContainsString('APP_DEBUG=false', $envExample);
        $this->assertStringContainsString('APP_URL=https://', $envExample);
        $this->assertStringContainsString('QUEUE_CONNECTION=sync', $envExample);
        $this->assertStringContainsString('SESSION_DRIVER=database', $envExample);
        $this->assertStringContainsString('CACHE_STORE=database', $envExample);
        $this->assertStringContainsString('SESSION_SECURE_COOKIE=true', $envExample);
        $this->assertStringContainsString('LOG_CHANNEL=daily', $envExample);
        $this->assertStringContainsString('LOG_DAILY_DAYS=14', $envExample);
        $this->assertDoesNotMatchRegularExpression('/^REDIS_/m', $envExample);

        $guide = file_get_contents(base_path('docs/CPANEL_DEPLOYMENT_GUIDE.md'));
        $this->assertIsString($guide);
        foreach ([
            'pdo_mysql', 'gd', 'zip', 'bcmath', 'intl', 'fileinfo', 'mbstring', 'openssl', 'exif', 'curl',
            'filament:optimize', 'icons:cache', 'erp:create-admin', 'erp:check-server',
        ] as $needle) {
            $this->assertStringContainsString($needle, $guide);
        }

        $cpanelYml = file_get_contents(base_path('.cpanel.yml'));
        $this->assertIsString($cpanelYml);
        $this->assertStringContainsString('filament:optimize', $cpanelYml);
        $this->assertStringContainsString('icons:cache', $cpanelYml);

        // Database session revocation removes rows cleanly from `sessions` table
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        DB::table('sessions')->insert([
            'id' => 'cpanel-session-test-id',
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);
        app(SessionRevocationService::class)->revokeAllForUser($admin);
        $this->assertDatabaseMissing('sessions', ['id' => 'cpanel-session-test-id']);
    }

    public function test_public_storage_fallback_route_serves_images_only_and_blocks_traversal(): void
    {
        Storage::fake('public');

        $img = imagecreatetruecolor(10, 10);
        ob_start();
        imagejpeg($img, null, 80);
        $jpgBytes = (string) ob_get_clean();
        imagedestroy($img);

        Storage::disk('public')->put('avatars/test-avatar.jpg', $jpgBytes);
        Storage::disk('public')->put('avatars/evil.svg', '<svg><script>alert(1)</script></svg>');
        Storage::disk('public')->put('avatars/secret.php', '<?php echo 1;');

        $this->get('/storage/avatars/test-avatar.jpg')
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg')
            ->assertHeader('x-content-type-options', 'nosniff');

        $this->get('/storage/avatars/evil.svg')->assertNotFound();
        $this->get('/storage/avatars/secret.php')->assertNotFound();
        $this->get('/storage/..%2F..%2F.env')->assertNotFound();
    }

    public function test_https_enforcement_in_production_and_htaccess_redirect(): void
    {
        $htaccess = file_get_contents(public_path('.htaccess'));
        $this->assertIsString($htaccess);
        $this->assertStringContainsString('RewriteCond %{HTTPS} !=on', $htaccess);
        $this->assertStringContainsString('https://%{HTTP_HOST}%{REQUEST_URI}', $htaccess);

        $originalEnv = app()->environment();
        try {
            app()->detectEnvironment(static fn (): string => 'production');
            app()->getProvider(AppServiceProvider::class)?->boot();

            $this->assertStringStartsWith('https://', URL::to('/erp/login'));
        } finally {
            app()->detectEnvironment(static fn (): string => $originalEnv);
            URL::forceScheme(null);
        }
    }

    public function test_check_server_and_create_admin_and_production_seeder_safety(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('scheduler-heartbeat.txt', now()->toIso8601String());

        $this->artisan('erp:check-server')
            ->expectsOutputToContain('PHP Version')
            ->expectsOutputToContain('Database Connection')
            ->expectsOutputToContain('Last Scheduler Run')
            ->assertExitCode(0);

        // Weak password is rejected by erp:create-admin
        $this->artisan('erp:create-admin')
            ->expectsQuestion('Full Name', 'Owner Boss')
            ->expectsQuestion('Email Address', 'owner@company.com')
            ->expectsQuestion('Phone Number (e.g. 017XXXXXXXX)', '01712345678')
            ->expectsQuestion('Password (min 12 chars, upper/lower/number/symbol)', 'weak')
            ->expectsQuestion('Confirm Password', 'weak')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => 'owner@company.com']);

        // Strong password creates active SuperAdmin with must_change_password = false
        $this->artisan('erp:create-admin')
            ->expectsQuestion('Full Name', 'Owner Boss')
            ->expectsQuestion('Email Address', 'owner@company.com')
            ->expectsQuestion('Phone Number (e.g. 017XXXXXXXX)', '01712345678')
            ->expectsQuestion('Password (min 12 chars, upper/lower/number/symbol)', 'StrongOwner@2026!')
            ->expectsQuestion('Confirm Password', 'StrongOwner@2026!')
            ->assertExitCode(0);

        $owner = User::query()->where('email', 'owner@company.com')->firstOrFail();
        $this->assertSame(UserRole::SuperAdmin, $owner->role);
        $this->assertSame(UserStatus::Active, $owner->status);
        $this->assertFalse($owner->must_change_password);
        $this->assertNotNull($owner->password_changed_at);
        $this->assertTrue($owner->hasRole(UserRole::SuperAdmin->value));

        // Production seeding creates NO demo/default users
        User::query()->delete();
        $originalEnv = app()->environment();
        try {
            app()->detectEnvironment(static fn (): string => 'production');
            $this->artisan('db:seed', ['--class' => RoleAndAdminSeeder::class, '--force' => true])
                ->assertExitCode(0);
            $this->assertSame(0, User::query()->count());

            $this->expectException(RuntimeException::class);
            $this->artisan('db:seed', ['--class' => DemoDataSeeder::class, '--force' => true]);
        } finally {
            app()->detectEnvironment(static fn (): string => $originalEnv);
        }
    }
}
