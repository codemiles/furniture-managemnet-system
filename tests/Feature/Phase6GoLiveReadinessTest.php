<?php

namespace Tests\Feature;

use App\Console\Commands\BackupErpCommand;
use Barryvdh\Debugbar\ServiceProvider;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Laravel\Telescope\TelescopeServiceProvider;
use Tests\TestCase;
use ZipArchive;

class Phase6GoLiveReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_custom_error_pages_render_without_leaking_technical_details(): void
    {
        foreach (['403', '404', '419', '429', '500', '503'] as $code) {
            $html = view("errors.{$code}")->render();
            $this->assertStringContainsString($code, $html);
            $this->assertStringNotContainsString('SQLSTATE', $html);
            $this->assertStringNotContainsString('Stack trace', $html);
        }
    }

    public function test_backup_command_archives_tables_and_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RoleAndAdminSeeder::class);

        Storage::disk('local')->put('order-attachments/sample.jpg', 'img');
        Storage::disk('public')->put('avatars/user.jpg', 'avatar');

        $dbExit = Artisan::call(BackupErpCommand::class, ['--type' => 'db']);
        $this->assertSame(0, $dbExit);

        $filesExit = Artisan::call(BackupErpCommand::class, ['--type' => 'files']);
        $this->assertSame(0, $filesExit);

        $backups = Storage::disk('local')->files('backups');
        $this->assertCount(2, $backups);

        $dbFile = collect($backups)->first(fn (string $f): bool => str_ends_with($f, '.sql.gz'));
        $filesZip = collect($backups)->first(fn (string $f): bool => str_ends_with($f, '.zip'));

        $this->assertNotNull($dbFile);
        $this->assertNotNull($filesZip);

        $sqlContent = gzdecode((string) Storage::disk('local')->get($dbFile));
        $this->assertIsString($sqlContent);
        $this->assertStringContainsString('product_categories', $sqlContent);
        $this->assertStringContainsString('roles', $sqlContent);
        $this->assertStringContainsString('CREATE TRIGGER', $sqlContent);

        $zip = new ZipArchive;
        $opened = $zip->open(Storage::disk('local')->path($filesZip));
        $this->assertTrue($opened === true);
        $this->assertNotFalse($zip->locateName('private/order-attachments/sample.jpg'));
        $this->assertNotFalse($zip->locateName('public/avatars/user.jpg'));
        $zip->close();
    }

    public function test_built_assets_exist_and_debugbar_telescope_are_not_installed(): void
    {
        $this->assertFileExists(public_path('build/manifest.json'));
        $this->assertFileExists(public_path('build/assets/app.css'));
        $this->assertFalse(class_exists(ServiceProvider::class));
        $this->assertFalse(class_exists(TelescopeServiceProvider::class));
    }
}
