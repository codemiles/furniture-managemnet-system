<?php

namespace Tests\Feature;

use App\Console\Commands\DeployNotifyCommand;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\ErpNotification;
use App\Models\User;
use App\Support\DeployedVersion;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class DeploySetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_cpanel_yml_and_deploy_script_protect_live_files_and_use_lf_endings(): void
    {
        $cpanelYml = file_get_contents(base_path('.cpanel.yml'));
        $this->assertIsString($cpanelYml);
        $this->assertStringNotContainsString("\r", $cpanelYml);
        $this->assertStringContainsString('export DEPLOYPATH=/home/logeachi/app.rahimaenterprise.com', $cpanelYml);
        $this->assertStringContainsString('rsync -rltD --no-perms --no-owner --no-group --omit-dir-times --delete', $cpanelYml);
        $this->assertStringNotContainsString('--delete-excluded', $cpanelYml);
        // Prevent cPanel YAML::Syck from parsing any task line as a Perl HASH
        foreach (explode("\n", $cpanelYml) as $line) {
            if (str_starts_with(trim($line), '- ')) {
                $this->assertStringNotContainsString(': ', $line);
            }
        }

        foreach ([
            "--exclude='.git'",
            "--exclude='.env'",
            "--exclude='storage/'",
            "--exclude='vendor/'",
            "--exclude='public/storage'",
            "--exclude='bootstrap/cache/*'",
            "--exclude='node_modules/'",
            "--exclude='tests/'",
            'scripts/deploy.sh',
        ] as $expected) {
            $this->assertStringContainsString($expected, $cpanelYml);
        }

        $deploySh = file_get_contents(base_path('scripts/deploy.sh'));
        $this->assertIsString($deploySh);
        $this->assertStringNotContainsString("\r", $deploySh);
        foreach ([
            '/opt/alt/php83/usr/bin/php',
            '/opt/cpanel/composer/bin/composer',
            'artisan down --retry=30',
            'artisan erp:backup-local --type=db',
            'install --no-dev --optimize-autoloader --no-interaction',
            'artisan migrate --force',
            'artisan optimize:clear',
            'artisan optimize',
            'artisan filament:optimize',
            'artisan icons:cache',
            'artisan up',
            'storage/logs/deploy.log',
            'erp:deploy-notify failed',
            'erp:deploy-notify success',
        ] as $needle) {
            $this->assertStringContainsString($needle, $deploySh);
        }

        $this->assertFileExists(base_path('docs/DEPLOY_SETUP.md'));
        $this->assertFileExists(public_path('build/manifest.json'));
    }

    public function test_deploy_notify_command_records_version_notifies_super_admin_and_shows_in_super_admin_profile_only(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = User::query()->create([
            'name' => 'Sales Staff',
            'phone' => '01799887766',
            'email' => 'sales.deploy@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => UserRole::SalesManager,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $sales->syncRoles([UserRole::SalesManager->value]);

        $versionFile = storage_path(DeployedVersion::FILE_RELATIVE);
        $lastCommitFile = storage_path(DeployNotifyCommand::LAST_NOTIFIED_COMMIT_FILE);
        @unlink($versionFile);
        @unlink($lastCommitFile);

        try {
            $this->artisan('erp:deploy-notify', [
                'status' => 'success',
                '--commit' => '9f8e7d6',
            ])->assertExitCode(0);

            $this->assertFileExists($versionFile);
            $label = DeployedVersion::label();
            $this->assertNotNull($label);
            $this->assertStringContainsString('Version 9f8e7d6', $label);

            $superNotif = ErpNotification::query()
                ->where('entity_type', 'deploy')
                ->where('recipient_role', 'super_admin')
                ->latest('id')
                ->first();
            $this->assertNotNull($superNotif);
            $this->assertSame('App updated', $superNotif->title);
            $this->assertStringContainsString('Version 9f8e7d6 deployed on', $superNotif->message);

            $salesNotif = ErpNotification::query()
                ->where('entity_type', 'deploy')
                ->where('recipient_role', 'sales_manager')
                ->latest('id')
                ->first();
            $this->assertNotNull($salesNotif);
            $this->assertSame('App updated', $salesNotif->title);
            $this->assertSame('A new version is ready. Tap to refresh.', $salesNotif->message);

            // Running again with the SAME commit must NOT create a duplicate notification
            $countBefore = ErpNotification::query()->where('entity_type', 'deploy')->count();
            $this->artisan('erp:deploy-notify', [
                'status' => 'success',
                '--commit' => '9f8e7d6',
            ])->assertExitCode(0);
            $this->assertSame($countBefore, ErpNotification::query()->where('entity_type', 'deploy')->count());

            // Super Admin sees deployed version on My Profile
            $this->actingAs($superAdmin);
            Livewire::test(EditProfile::class)
                ->assertSuccessful()
                ->assertSee('Version 9f8e7d6');

            // Sales Manager does NOT see deployed version on My Profile
            $this->actingAs($sales);
            Livewire::test(EditProfile::class)
                ->assertSuccessful()
                ->assertDontSee('Version 9f8e7d6');

            // Failure notification
            $this->artisan('erp:deploy-notify', [
                'status' => 'failed',
                '--step' => 'database migrations',
                '--commit' => 'bad1234',
            ])->assertExitCode(0);

            $failNotif = ErpNotification::query()->latest('id')->first();
            $this->assertNotNull($failNotif);
            $this->assertSame('super_admin', $failNotif->recipient_role);
            $this->assertSame('Deploy failed at step database migrations', $failNotif->title);
        } finally {
            @unlink($versionFile);
            @unlink($lastCommitFile);
        }
    }
}
