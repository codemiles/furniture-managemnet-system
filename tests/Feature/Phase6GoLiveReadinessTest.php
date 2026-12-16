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

        $exit = Artisan::call(BackupErpCommand::class);
        $this->assertSame(0, $exit);

        $backups = Storage::disk('local')->files('backups');
        $this->assertCount(1, $backups);

        $zip = new ZipArchive;
        $opened = $zip->open(Storage::disk('local')->path($backups[0]));
        $this->assertTrue($opened === true);

        $json = $zip->getFromName('database-snapshot.json');
        $this->assertNotFalse($json);

        $decoded = json_decode($json, true);
        $this->assertArrayHasKey('tables', $decoded);
        $this->assertArrayHasKey('product_categories', $decoded['tables']);
        $this->assertArrayHasKey('roles', $decoded['tables']);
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
