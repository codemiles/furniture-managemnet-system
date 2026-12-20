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
use App\Models\IdSequence;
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
use ZipArchive;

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

    private function wipeTestDatabase(): void
    {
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
    }

    public function test_backup_database_wipe_and_restore_preserves_counts_and_triggers(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        try {
            $sales = $this->createUser(UserRole::SalesManager, 'sales.bak@test.local');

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

            // 1. Back up database via erp:backup-local (.sql.gz)
            $exit = Artisan::call(BackupErpCommand::class, ['--type' => 'db']);
            $this->assertSame(0, $exit);

            $backupFiles = Storage::disk('local')->files('backups');
            $this->assertCount(1, $backupFiles);
            $backupFilename = basename($backupFiles[0]);
            $this->assertStringEndsWith('.sql.gz', $backupFilename);

            // 2. Empty the test database completely
            $this->wipeTestDatabase();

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
            RefreshDatabaseState::$migrated = false;
            Artisan::call('migrate:fresh');
        }
    }

    public function test_full_backup_zip_contains_db_files_manifest_and_full_restore_syncs_sequences(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        try {
            $sales = $this->createUser(UserRole::SalesManager, 'sales.full@test.local');
            $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

            $product = ProductCatalog::query()->create([
                'model_code' => 'FULL-201',
                'model_name' => 'Teak Wardrobe',
                'category' => 'Wardrobe',
                'standard_price' => '32000.00',
                'is_active' => true,
            ]);

            $customer = Customer::query()->create([
                'customer_code' => 'CUST-0012',
                'full_name' => 'রহিমা খাতুন',
                'primary_phone' => '01755667788',
                'created_by_id' => $sales->id,
            ]);

            $order = app(OrderWorkflowService::class)->createOrder($sales, [
                'customer_id' => $customer->id,
                'fulfillment_source' => FulfillmentSource::Factory->value,
                'expected_delivery_date' => now()->addDays(5)->toDateString(),
                'delivery_location' => 'মিরপুর, ঢাকা',
                'discount' => '0.00',
                'delivery_charge' => '1000.00',
                'advance_paid' => '8000.00',
                'advance_payment_method' => PaymentMethod::Cash->value,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '32000.00'],
                ],
            ]);

            Storage::disk('local')->put('order-attachments/ref-photo.webp', 'private-photo-bytes');
            Storage::disk('public')->put('avatars/staff-avatar.webp', 'public-avatar-bytes');

            // Request Full Backup via Backups page -> scheduler flag builds it in background
            Livewire::actingAs($superAdmin)
                ->test(Backups::class)
                ->call('requestFullBackup')
                ->assertHasNoErrors();

            $service = app(BackupService::class);
            $this->assertTrue($service->hasRequestedFullBackup());
            $this->assertTrue($service->processRequestedBackups());
            $this->assertFalse($service->hasRequestedFullBackup());

            $fullZipPath = collect(Storage::disk('local')->files('backups'))
                ->first(fn (string $p): bool => str_starts_with(basename($p), 'full-backup-') && str_ends_with($p, '.zip'));
            $this->assertNotNull($fullZipPath);
            $fullZipFilename = basename($fullZipPath);

            // Inspect zip contents: manifest.json + database.sql.gz + private/ + public/
            $zip = new ZipArchive;
            $this->assertTrue($zip->open(Storage::disk('local')->path($fullZipPath)) === true);
            $manifestRaw = $zip->getFromName('manifest.json');
            $this->assertNotFalse($manifestRaw);
            $manifest = json_decode((string) $manifestRaw, true);
            $this->assertSame(Order::query()->count(), $manifest['counts']['orders']);
            $this->assertSame(Customer::query()->count(), $manifest['counts']['customers']);
            $this->assertNotFalse($zip->locateName('database.sql.gz'));
            $this->assertNotFalse($zip->locateName('private/order-attachments/ref-photo.webp'));
            $this->assertNotFalse($zip->locateName('public/avatars/staff-avatar.webp'));
            $zip->close();

            $expectedOrders = Order::query()->count();
            $expectedCustomers = Customer::query()->count();

            // Delete uploaded files & wipe DB completely
            Storage::disk('local')->delete('order-attachments/ref-photo.webp');
            Storage::disk('public')->delete('avatars/staff-avatar.webp');
            $this->wipeTestDatabase();

            // Restore from full-backup zip with --min-invoice=50
            $this->artisan('erp:restore', ['file' => $fullZipFilename, '--min-invoice' => 50])
                ->expectsQuestion('WARNING: This will overwrite the database. Type RESTORE to continue', 'RESTORE')
                ->assertExitCode(0);

            $this->assertSame($expectedOrders, Order::query()->count());
            $this->assertSame($expectedCustomers, Customer::query()->count());
            $this->assertSame('রহিমা খাতুন', Customer::query()->findOrFail($customer->id)->full_name);

            // Files restored cleanly
            $this->assertSame('private-photo-bytes', Storage::disk('local')->get('order-attachments/ref-photo.webp'));
            $this->assertSame('public-avatar-bytes', Storage::disk('public')->get('avatars/staff-avatar.webp'));

            // Sequences moved forward so old invoice/customer codes are NEVER reused
            $invoiceSeq = (int) IdSequence::query()->where('name', 'invoice_no')->value('current_value');
            $customerSeq = (int) IdSequence::query()->where('name', 'customer_code')->value('current_value');
            $this->assertGreaterThanOrEqual(50, $invoiceSeq);
            $this->assertGreaterThanOrEqual(12, $customerSeq);
        } finally {
            RefreshDatabaseState::$migrated = false;
            Artisan::call('migrate:fresh');
        }
    }

    public function test_orders_customers_csv_export_has_utf8_bom_bangla_and_exact_totals(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $sales = $this->createUser(UserRole::SalesManager, 'sales.csv@test.local');
        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $product = ProductCatalog::query()->create([
            'model_code' => 'CSV-301',
            'model_name' => 'সেগুন খাট',
            'category' => 'Bed',
            'standard_price' => '24000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-0301',
            'full_name' => 'রহিমা ক্ষমা স্ত্রী',
            'primary_phone' => '01788990011',
            'district' => 'ঢাকা',
            'created_by_id' => $sales->id,
        ]);

        app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(6)->toDateString(),
            'delivery_location' => 'মিরপুর ১০, ঢাকা',
            'discount' => '500.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '24000.00'],
            ],
        ]);

        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('exportOrdersCustomersCsv')
            ->assertHasNoErrors();

        $csvZipPath = collect(Storage::disk('local')->files('backups'))
            ->first(fn (string $p): bool => str_starts_with(basename($p), 'orders-customers-') && str_ends_with($p, '.zip'));
        $this->assertNotNull($csvZipPath);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($csvZipPath)) === true);

        foreach (['customers.csv', 'orders.csv', 'order_items.csv', 'payments.csv', 'deliveries.csv'] as $csvName) {
            $content = $zip->getFromName($csvName);
            $this->assertNotFalse($content, "Missing {$csvName} in CSV export zip.");
            $this->assertStringStartsWith("\xEF\xBB\xBF", (string) $content, "{$csvName} must start with UTF-8 BOM.");
        }

        $customersCsv = (string) $zip->getFromName('customers.csv');
        $ordersCsv = (string) $zip->getFromName('orders.csv');
        $paymentsCsv = (string) $zip->getFromName('payments.csv');
        $zip->close();

        $this->assertStringContainsString('রহিমা ক্ষমা স্ত্রী', $customersCsv);
        $this->assertStringContainsString('24500.00', $ordersCsv);
        $this->assertStringContainsString('5000.00', $ordersCsv);
        $this->assertStringContainsString('19500.00', $ordersCsv);
        $this->assertStringContainsString('5000.00', $paymentsCsv);
    }

    public function test_nightly_keeps_only_one_any_backup_can_be_deleted_weekly_reminder_and_non_super_admin_403(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $superAdmin = $this->createUser(UserRole::SuperAdmin, 'sa.bak@test.local');
        $admin = $this->createUser(UserRole::Admin, 'adm.bak@test.local');

        $service = app(BackupService::class);

        // Pre-seed 5 old nightly DB backups -> nightly keeps ONLY 1 on the server
        for ($i = 1; $i <= 5; $i++) {
            Storage::disk('local')->put("backups/db-2026-12-0{$i}_020000.sql.gz", 'old-db');
        }
        $newDb = $service->createDatabaseBackup();
        $dbFiles = collect(Storage::disk('local')->files('backups'))
            ->map(fn (string $p): string => basename($p))
            ->filter(fn (string $n): bool => str_starts_with($n, 'db-') && str_ends_with($n, '.sql.gz'));
        $this->assertCount(1, $dbFiles);

        $fullZip = $service->createFullBackup();
        $fullZipName = basename($fullZip);
        $dbName = basename($newDb);

        // Non-super_admin gets 403
        $this->actingAs($admin)->get('/erp/backups')->assertForbidden();
        $this->actingAs($admin)->get(route('erp.backups.download', ['filename' => $fullZipName]))->assertForbidden();
        $this->flushSession();

        // Weekly Full Backup reminder shows before downloading a Full Backup
        $this->actingAs($superAdmin)
            ->get('/erp/backups')
            ->assertOk()
            ->assertSee('Backups on server:')
            ->assertSee('Download a Full Backup this week to keep your data safe on your computer.')
            ->assertSee('NOT for restore');

        // Download Full Backup -> logs BACKUP_DOWNLOADED, supports Range (206), clears reminder
        $rangeRes = $this->actingAs($superAdmin)
            ->withHeaders(['Range' => 'bytes=0-255'])
            ->get(route('erp.backups.download', ['filename' => $fullZipName]));
        $rangeRes->assertStatus(206);
        $this->assertSame('bytes', $rangeRes->headers->get('Accept-Ranges'));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'action_code' => 'BACKUP_DOWNLOADED',
            'entity_type' => 'backup',
            'action_summary' => "Downloaded backup [{$fullZipName}].",
        ]);

        $this->actingAs($superAdmin)
            ->get('/erp/backups')
            ->assertOk()
            ->assertSee('Downloaded ✓')
            ->assertDontSee('Download a Full Backup this week to keep your data safe on your computer.');

        // ANY backup (including the latest DB backup AND the Full Backup) can now be deleted
        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('markDownloadStarted', $fullZipName)
            ->assertSet('downloadedPromptFilename', $fullZipName)
            ->assertSee('Downloaded successfully? Delete it from the server to free space?')
            ->call('confirmDeleteBackup', $fullZipName)
            ->assertSet('downloadedPromptFilename', null);
        $this->assertFalse(Storage::disk('local')->exists("backups/{$fullZipName}"));

        Livewire::actingAs($superAdmin)
            ->test(Backups::class)
            ->call('requestDeleteBackup', $dbName)
            ->assertSet('confirmDeleteFilename', $dbName)
            ->call('confirmDeleteBackup', $dbName)
            ->assertSet('confirmDeleteFilename', null);
        $this->assertFalse(Storage::disk('local')->exists("backups/{$dbName}"));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superAdmin->id,
            'action_code' => 'BACKUP_DELETED',
            'entity_type' => 'backup',
        ]);

        // Path traversal blocked
        $this->actingAs($superAdmin)
            ->get('/erp/backups/download/..%2F.env')
            ->assertNotFound();

        // Failure notification still works
        $failingService = new class(app(NotificationService::class)) extends BackupService
        {
            public function createDatabaseBackup(): string
            {
                throw new \RuntimeException('Simulated disk full failure');
            }
        };
        $this->app->instance(BackupService::class, $failingService);

        $this->assertSame(1, Artisan::call(BackupErpCommand::class, ['--type' => 'db']));
        $this->assertTrue(
            ErpNotification::query()->where('entity_type', 'backup')->where('title', 'Backup Failed (Database)')->exists()
        );
    }
}
