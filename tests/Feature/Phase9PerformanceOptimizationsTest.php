<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\ExportReportJob;
use App\Jobs\GenerateOrderInvoicePdfJob;
use App\Jobs\ProcessUploadedImageJob;
use App\Jobs\SendOrderNotificationJob;
use App\Models\Customer;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\CatalogCacheService;
use App\Services\ImageOptimizationService;
use App\Services\NotificationService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase9PerformanceOptimizationsTest extends TestCase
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

    public function test_additional_composite_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('order_attachments', 'idx_order_att_order_type_created'));
        $this->assertTrue(Schema::hasIndex('orders', 'idx_orders_overdue_composite'));
        $this->assertTrue(Schema::hasIndex('orders', 'idx_orders_sales_approved'));
        $this->assertTrue(Schema::hasIndex('orders', 'idx_orders_deleted_token'));
        $this->assertTrue(Schema::hasIndex('products_catalog', 'idx_catalog_active_cat_code'));
        $this->assertTrue(Schema::hasIndex('payment_transactions', 'idx_pay_tx_order_type'));
        $this->assertTrue(Schema::hasIndex('activity_logs', 'idx_activity_user_id'));
        $this->assertTrue(Schema::hasIndex('activity_logs', 'idx_activity_action'));
    }

    public function test_image_optimizer_converts_resizes_to_1600_generates_300_thumb_and_serves_thumb_endpoint(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD WebP support unavailable.');
        }

        Storage::fake('local');
        Storage::fake('public');

        $sales = $this->createUser(UserRole::SalesManager, 'sales.img@phase9.test');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'showroom.img@phase9.test');

        // Create a real oversized 2000x1000 JPEG in memory
        $img = imagecreatetruecolor(2000, 1000);
        $amber = imagecolorallocate($img, 217, 119, 6);
        imagefill($img, 0, 0, $amber);
        ob_start();
        imagejpeg($img, null, 95);
        $jpegBytes = (string) ob_get_clean();
        imagedestroy($img);

        Storage::disk('local')->put('order-attachments/big-sample.jpg', $jpegBytes);

        $optimizer = app(ImageOptimizationService::class);
        $result = $optimizer->optimizeDiskImage('local', 'order-attachments/big-sample.jpg');

        $this->assertNotNull($result);
        $this->assertSame('order-attachments/big-sample.webp', $result['path']);
        $this->assertSame('order-attachments/big-sample_thumb.webp', $result['thumb_path']);
        Storage::disk('local')->assertExists($result['path']);
        Storage::disk('local')->assertExists($result['thumb_path']);
        Storage::disk('local')->assertMissing('order-attachments/big-sample.jpg');

        $fullSize = getimagesizefromstring((string) Storage::disk('local')->get($result['path']));
        $thumbSize = getimagesizefromstring((string) Storage::disk('local')->get($result['thumb_path']));
        $this->assertSame(1600, $fullSize[0]);
        $this->assertSame(800, $fullSize[1]);
        $this->assertSame(300, $thumbSize[0]);
        $this->assertSame(150, $thumbSize[1]);

        // Also test Artisan erp:optimize-images command and ?thumb=1 attachment serving
        Storage::disk('local')->put('order-attachments/legacy-color.jpg', $jpegBytes);

        $product = ProductCatalog::query()->create([
            'model_code' => 'P9-101',
            'model_name' => 'Phase 9 Bed',
            'category' => 'Bed',
            'standard_price' => '25000.00',
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9901',
            'full_name' => 'Perf Tester',
            'primary_phone' => '01799887766',
            'created_by_id' => $sales->id,
        ]);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '0',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '25000.00'],
            ],
        ]);

        $att = OrderAttachment::query()->create([
            'order_id' => $order->id,
            'attachment_type' => AttachmentType::ColorSamplePhoto,
            'file_url' => 'order-attachments/legacy-color.jpg',
            'uploaded_by_id' => $sales->id,
        ]);

        $exit = Artisan::call('erp:optimize-images');
        $this->assertSame(0, $exit);

        $att->refresh();
        $this->assertSame('order-attachments/legacy-color.webp', $att->file_url);
        Storage::disk('local')->assertExists('order-attachments/legacy-color_thumb.webp');

        $this->actingAs($showroom)
            ->get(route('erp.attachments.show', ['attachment' => $att, 'thumb' => 1]))
            ->assertOk()
            ->assertHeader('content-type', 'image/webp');
    }

    public function test_jobs_implement_should_queue_and_catalog_cache_flushes_on_mutation(): void
    {
        $this->assertTrue(is_subclass_of(GenerateOrderInvoicePdfJob::class, ShouldQueue::class));
        $this->assertTrue(is_subclass_of(ProcessUploadedImageJob::class, ShouldQueue::class));
        $this->assertTrue(is_subclass_of(SendOrderNotificationJob::class, ShouldQueue::class));
        $this->assertTrue(is_subclass_of(ExportReportJob::class, ShouldQueue::class));

        Cache::flush();

        $cat = ProductCategory::query()->create(['name' => 'Cabinet', 'is_active' => true]);
        $product = ProductCatalog::query()->create([
            'model_code' => 'CAB-901',
            'model_name' => 'Corner Cabinet',
            'category' => 'Cabinet',
            'standard_price' => '18000.00',
            'is_active' => true,
        ]);

        $this->assertArrayHasKey('Cabinet', CatalogCacheService::activeCategoryOptions());
        $this->assertCount(1, CatalogCacheService::activeProducts());

        $product->update(['is_active' => false]);
        $cat->update(['is_active' => false]);

        $this->assertCount(0, CatalogCacheService::activeProducts());
        $this->assertArrayNotHasKey('Cabinet', CatalogCacheService::activeCategoryOptions());

        // Loaded attachments relation eliminates extra SQL in latestInvoiceAttachment()
        Storage::fake('local');
        $sales = $this->createUser(UserRole::SalesManager, 'sales.inv@phase9.test');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'showroom.inv@phase9.test');
        $product->update(['is_active' => true]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-9902',
            'full_name' => 'Cache User',
            'primary_phone' => '01799887700',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'delivery_location' => 'Dhaka',
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '5000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '18000.00'],
            ],
        ]);
        $workflow->verifyPayment($showroom, $order);
        $approved = $workflow->approveOrder($showroom, $order);
        $approved->load('attachments');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $inv = $approved->latestInvoiceAttachment();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($inv);
        $this->assertCount(0, $queries);

        // Overdue count uses raw date comparison and caches cleanly
        $approved->update(['expected_delivery_date' => now()->subDays(2)->toDateString()]);
        $this->assertSame(1, app(AnalyticsService::class)->getOverdueOrdersCount());

        // ExportReportJob runs cleanly and writes file using chunked builder
        $exportPath = 'exports/test-orders-report.csv';
        ExportReportJob::dispatchSync('orders', 'csv', 'this_month', null, null, $exportPath);
        Storage::disk('local')->assertExists($exportPath);

        // NotificationService single-query multi-entity read helper works cleanly
        $notifSvc = app(NotificationService::class);
        $notifSvc->notifyUser($sales, 'A', 'Msg A', 'order', $approved->id);
        $notifSvc->notifyUser($sales, 'B', 'Msg B', 'servicing', $approved->id);
        $this->assertSame(2, $notifSvc->unreadCountForUser($sales));
        $updated = $notifSvc->markEntitiesReadForUser($sales, ['order', 'servicing'], $approved->id);
        $this->assertSame(2, $updated);
    }
}
