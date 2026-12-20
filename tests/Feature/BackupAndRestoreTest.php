<?php

namespace Tests\Feature;

use App\Console\Commands\BackupErpCommand;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Backups;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\BackupService;
use App\Services\NotificationService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BackupAndRestoreTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = new User([
            'name' => $role->label(),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $email,
            'password' => 'Secret@1234!',
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->role = $role;
        $user->save();
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_backup_database_wipe_and_restore_preserves_counts_and_triggers(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        try {
            $sales = $this->createUser(UserRole::SalesManager, 'sales.bak@test.local');
            $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

            $product = ProductCatalog::query()->create([
                'model_code' => 'BAK-101',
                'model_name' => 'Restore Sofa',
                'category' => 'Sofa',
                'standard_price' => '24000.00',
                'is_active' => true,
            ]);

            $customer = Customer::query()->create([
                'customer_code' => 'CUST-4101',
                'full_name' => 'Backup Verify Customer',
                'primary_phone' => '01744556677',
                'created_by_id' => $sales->id,
            ]);

            $order = app(OrderWorkflowService::class)->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(7)->toDateString(),
                'delivery_location' => "Mirpur, Dhaka; Note: O'Brien's \"Sofa\"",
                'discount' => '500.00',
                'delivery_charge' => '1000.00',
                'advance_paid' => '5000.00',
                'advance_payment_method' => PaymentMethod::Bkash->value,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'quantity' => 2,
                        'unit_price' => '12000.00',
                        'wood_type' => 'Shegun',
                        'polish_color' => 'Natural',
                        'size_type' => 'Regular',
                    ],
                ],
            ]);

            $expectedOrders = Order::query()->count();
            $expectedItems = OrderItem::query()->count();
            $expectedPayments = PaymentTransaction::query()->count();
            $expectedCustomers = Customer::query()->count();
            $expectedLogs = ActivityLog::query()->count();

            $this->assertGreaterThan(0, $expectedOrders);
            $this->assertGreaterThan(0, $expectedItems);
            $this->assertGreaterThan(0, $expectedPayments);
            $this->assertGreaterThan(0, $expectedCustomers);

            // 1. Back up database via erp:backup-local (.sql.gz)
            $exit = Artisan::call(BackupErpCommand::class, ['--type' => 'db']);
            $this->assertSame(0, $exit);

            $backupFiles = Storage::disk('local')->files('backups');
            $this->assertCount(1, $backupFiles);
            $backupFilename = basename($backupFiles[0]);
            $this->assertStringEndsWith('.sql.gz', $backupFilename);

            // 2. Empty the test database completely (drop triggers & all tables)
            foreach ([
                'activity_logs_no_update',
                'activity_logs_no_delete',
                'order_status_history_no_update',
                'order_status_history_no_delete',
            ] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS `{$trigger}`");
            }

            Schema::disableForeignKeyConstraints();
            $database = DB::getDatabaseName();
            $tables = DB::select(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'",
                [$database]
            );
            foreach ($tables as $t) {
                DB::unprepared('DROP TABLE IF EXISTS `'.str_replace('`', '``', $t->TABLE_NAME).'`');
            }
            Schema::enableForeignKeyConstraints();

            $remainingTables = DB::select(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'",
                [$database]
            );
            $this->assertCount(0, $remainingTables);

            // 3. Restore via php artisan erp:restore {file}
            $this->artisan('erp:restore', ['file' => $backupFilename])
                ->expectsQuestion('WARNING: This will overwrite the database. Type RESTORE to continue', 'RESTORE')
                ->assertExitCode(0);

            $this->assertFalse(app()->isDownForMaintenance());

            // 4. Verify all counts match and quotes/values survived cleanly
            $this->assertSame($expectedOrders, Order::query()->count());
            $this->assertSame($expectedItems, OrderItem::query()->count());
            $this->assertSame($expectedPayments, PaymentTransaction::query()->count());
            $this->assertSame($expectedCustomers, Customer::query()->count());
            $this->assertSame($expectedLogs, ActivityLog::query()->count());

            $restoredOrder = Order::query()->findOrFail($order->id);
            $this->assertStringContainsString("O'Brien's", (string) $restoredOrder->delivery_location);

            // 5. Verify append-only MySQL triggers on activity_logs and order_status_history still block UPDATE/DELETE
            $log = ActivityLog::query()->firstOrFail();
            try {
                DB::table('activity_logs')->where('id', $log->id)->update(['action_summary' => 'Tamper']);
                $this->fail('Expected restored activity_logs UPDATE trigger to block mutation.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }

            try {
                DB::table('order_status_history')->where('order_id', $order->id)->delete();
                $this->fail('Expected restored order_status_history DELETE trigger to block deletion.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        } finally {
            // Reset fresh schema cleanly for subsequent tests since DDL committed inside RefreshDatabase
            RefreshDatabaseState::$migrated = false;
            Artisan::call('migrate:fresh');
        }
    }

    public function test_retention_prunes_before_new_backup_super_admin_page_download_and_failure_notification(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $superAdmin = $this->createUser(UserRole::SuperAdmin, 'sa.bak@test.local');
        $admin = $this->createUser(UserRole::Admin, 'adm.bak@test.local');

        $service = app(BackupService::class);

        // Pre-seed 8 old DB backups and 2 old file backups -> pruning BEFORE writing leaves max 3 db and max 1 files (default retention)
        for ($i = 1; $i <= 8; $i++) {
            Storage::disk('local')->put("backups/db-2026-12-0{$i}_020000.sql.gz", 'old-db');
        }
        Storage::disk('local')->put('backups/files-2026-12-01_030000.zip', 'old-zip-1');
        Storage::disk('local')->put('backups/files-2026-12-08_030000.zip', 'old-zip-2');
        Storage::disk('local')->put('order-attachments/keep-me.webp', 'img-data');
        Storage::disk('public')->put('avatars/keep-avatar.webp', 'avatar-data');

        $newDb = $service->createDatabaseBackup();
        $newFiles = $service->createFilesBackup();

        $allFiles = collect(Storage::disk('local')->files('backups'))->map(fn (string $p): string => basename($p));
        $dbFiles = $allFiles->filter(fn (string $n): bool => str_starts_with($n, 'db-') && str_ends_with($n, '.sql.gz'));
        $fileZips = $allFiles->filter(fn (string $n): bool => str_starts_with($n, 'files-') && str_ends_with($n, '.zip'));

        $this->assertCount(3, $dbFiles);
        $this->assertCount(1, $fileZips);

        // Super Admin only access for Backups page & download route
        $this->actingAs($admin)->get('/erp/backups')->assertForbidden();
        $this->actingAs($admin)->get(route('erp.backups.download', ['filename' => basename($newDb)]))->assertForbidden();
        $this->flushSession();

        $this->actingAs($superAdmin)
            ->get('/erp/backups')
            ->assertOk()
            ->assertSee('Last successful backup:')
            ->assertSee(basename($newDb))
            ->assertSee(basename($newFiles));

        $this->actingAs($superAdmin)
            ->get(route('erp.backups.download', ['filename' => basename($newDb)]))
            ->assertOk();

        // Trigger Backup Now button via Livewire as Super Admin
        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('backupNow')
            ->assertHasNoErrors();

        // Path traversal blocked
        $this->actingAs($superAdmin)
            ->get('/erp/backups/download/..%2F.env')
            ->assertNotFound();

        // Simulated backup failure creates an ERP notification for Super Admin
        $failingService = new class(app(NotificationService::class)) extends BackupService
        {
            public function createDatabaseBackup(): string
            {
                throw new \RuntimeException('Simulated disk full failure');
            }
        };
        $this->app->instance(BackupService::class, $failingService);

        $failExit = Artisan::call(BackupErpCommand::class, ['--type' => 'db']);
        $this->assertSame(1, $failExit);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::SuperAdmin->value,
            'entity_type' => 'backup',
            'title' => 'Backup Failed (Database)',
        ]);
        $this->assertTrue(
            ErpNotification::query()->where('entity_type', 'backup')->exists()
        );
    }

    public function test_backup_download_then_delete_safety_rule_activity_logs_and_custom_retention(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $superAdmin = $this->createUser(UserRole::SuperAdmin, 'sa.del@test.local');
        $admin = $this->createUser(UserRole::Admin, 'adm.del@test.local');

        $olderDb = 'db-2026-12-10_020000.sql.gz';
        $latestDb = 'db-2026-12-20_020000.sql.gz';
        $filesZip = 'files-2026-12-18_030000.zip';

        Storage::disk('local')->put("backups/{$olderDb}", str_repeat('A', 2048));
        touch(Storage::disk('local')->path("backups/{$olderDb}"), now()->subDays(10)->timestamp);

        Storage::disk('local')->put("backups/{$latestDb}", str_repeat('B', 4096));
        touch(Storage::disk('local')->path("backups/{$latestDb}"), now()->timestamp);

        Storage::disk('local')->put("backups/{$filesZip}", str_repeat('C', 3072));
        touch(Storage::disk('local')->path("backups/{$filesZip}"), now()->subDays(2)->timestamp);

        // Non-super_admin is blocked (403)
        $this->actingAs($admin)->get('/erp/backups')->assertForbidden();
        $this->actingAs($admin)->get(route('erp.backups.download', ['filename' => $olderDb]))->assertForbidden();
        $this->flushSession();

        // Page shows space info, weekly reminder (files zip not downloaded yet), and safety tooltip on latest DB
        $this->actingAs($superAdmin)
            ->get('/erp/backups')
            ->assertOk()
            ->assertSee('Backups on server:')
            ->assertSee('3 files')
            ->assertSee('Weekly backup not downloaded yet')
            ->assertSee('The latest database backup is always kept on the server for safety');

        // Download supports streaming + Range requests (206) and logs BACKUP_DOWNLOADED
        $rangeRes = $this->actingAs($superAdmin)
            ->withHeaders(['Range' => 'bytes=0-1023'])
            ->get(route('erp.backups.download', ['filename' => $filesZip]));
        $rangeRes->assertStatus(206);
        $this->assertSame('bytes', $rangeRes->headers->get('Accept-Ranges'));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'action_code' => 'BACKUP_DOWNLOADED',
            'entity_type' => 'backup',
            'action_summary' => "Downloaded backup [{$filesZip}].",
        ]);

        // After downloading the weekly files zip, the Downloaded ✓ mark shows and the weekly reminder clears
        $this->actingAs($superAdmin)
            ->get('/erp/backups')
            ->assertOk()
            ->assertSee('Downloaded ✓')
            ->assertDontSee('Weekly backup not downloaded yet');

        // SAFETY RULE: Attempting to delete the NEWEST DB backup fails and keeps the file on disk
        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('confirmDeleteBackup', $latestDb);
        $this->assertTrue(Storage::disk('local')->exists("backups/{$latestDb}"));

        // Older DB backup CAN be deleted after confirmation and logs BACKUP_DELETED
        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('requestDeleteBackup', $olderDb)
            ->assertSet('confirmDeleteFilename', $olderDb)
            ->assertSee('This backup will be removed from the server.')
            ->call('confirmDeleteBackup', $olderDb)
            ->assertSet('confirmDeleteFilename', null);

        $this->assertFalse(Storage::disk('local')->exists("backups/{$olderDb}"));
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'action_code' => 'BACKUP_DELETED',
            'entity_type' => 'backup',
        ]);

        // Files zip CAN be deleted via the post-download prompt
        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('markDownloadStarted', $filesZip)
            ->assertSet('downloadedPromptFilename', $filesZip)
            ->assertSee('Downloaded successfully? Delete it from the server to free space?')
            ->call('confirmDeleteBackup', $filesZip)
            ->assertSet('downloadedPromptFilename', null);

        $this->assertFalse(Storage::disk('local')->exists("backups/{$filesZip}"));

        // Custom retention via config (BACKUP_KEEP_DB=2, BACKUP_KEEP_FILES=2)
        config(['erp.backup.keep_db' => 2, 'erp.backup.keep_files' => 2]);
        $service = app(BackupService::class);
        Storage::disk('local')->put('backups/db-2026-12-01_020000.sql.gz', 'old1');
        Storage::disk('local')->put('backups/db-2026-12-02_020000.sql.gz', 'old2');
        Storage::disk('local')->put('backups/db-2026-12-03_020000.sql.gz', 'old3');
        Storage::disk('local')->put('backups/files-2026-12-01_030000.zip', 'z1');
        Storage::disk('local')->put('backups/files-2026-12-08_030000.zip', 'z2');
        Storage::disk('local')->put('order-attachments/sample.webp', 'img-data');

        $service->createDatabaseBackup();
        $service->createFilesBackup();

        $all = collect(Storage::disk('local')->files('backups'))->map(fn (string $p): string => basename($p));
        $this->assertCount(2, $all->filter(fn (string $n): bool => str_starts_with($n, 'db-') && str_ends_with($n, '.sql.gz')));
        $this->assertCount(2, $all->filter(fn (string $n): bool => str_starts_with($n, 'files-') && str_ends_with($n, '.zip')));
    }
}
