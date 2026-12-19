<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase7UiAndNotificationEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $name, string $email): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = new User([
            'name' => $name,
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

    private function seedOrderWithProduct(User $sales, ?string $thumbnailUrl = 'catalog/sofa-101.jpg'): array
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13-MOI',
            'model_name' => 'Royal Dining Table',
            'category' => 'Dining',
            'standard_price' => '13500.00',
            'thumbnail_url' => $thumbnailUrl,
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-7001',
            'full_name' => 'Pinaki Customer',
            'primary_phone' => '01533763326',
            'created_by_id' => $sales->id,
        ]);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(7)->toDateString(),
            'delivery_location' => 'Narayanganj',
            'discount' => '500.00',
            'delivery_charge' => '1000.00',
            'advance_paid' => '2000.00',
            'advance_payment_method' => PaymentMethod::Cash->value,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => '13500.00',
                    'wood_type' => 'Meheguni',
                    'polish_color' => 'Tetul Bici',
                    'size_type' => 'Regular',
                ],
            ],
        ]);

        return [$order, $product, $customer];
    }

    public function test_factory_progress_notifies_showroom_sales_and_super_admin_without_duplicates(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'Sales One', 'sales1@phase7.test');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'Showroom One', 'showroom1@phase7.test');
        $factory = $this->createUser(UserRole::FactoryManager, 'Factory One', 'factory1@phase7.test');
        $superAdmin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();

        $workflow = app(OrderWorkflowService::class);
        [$order] = $this->seedOrderWithProduct($sales);

        // Creating an order notifies Showroom Manager and mirrors to Super Admin
        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::SuperAdmin->value,
            'title' => 'New Order',
            'entity_id' => $order->id,
        ]);

        $workflow->verifyPayment($showroom, $order);
        $workflow->approveOrder($showroom, $order);

        // Approval notifies Factory Manager and mirrors to Super Admin
        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::SuperAdmin->value,
            'title' => 'New Production Order',
            'entity_id' => $order->id,
        ]);

        // 1. Factory Understood -> Showroom, Sales, and 1 mirror to Super Admin
        $workflow->markFactoryUnderstood($factory, $order);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'Order Understood',
            'entity_id' => $order->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_user_id' => $sales->id,
            'title' => 'Order Understood',
            'entity_id' => $order->id,
        ]);
        $this->assertSame(
            1,
            ErpNotification::query()
                ->where('recipient_role', UserRole::SuperAdmin->value)
                ->where('title', 'Order Understood')
                ->where('entity_id', $order->id)
                ->count()
        );

        // 2. Start Production -> Showroom, Sales, and 1 mirror to Super Admin
        $workflow->confirmProduction($factory, $order);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'Production Started',
            'entity_id' => $order->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_user_id' => $sales->id,
            'title' => 'Production Started',
            'entity_id' => $order->id,
        ]);
        $this->assertSame(
            1,
            ErpNotification::query()
                ->where('recipient_role', UserRole::SuperAdmin->value)
                ->where('title', 'Production Started')
                ->where('entity_id', $order->id)
                ->count()
        );

        // 3. Production Done -> Showroom, Sales, and 1 mirror to Super Admin
        $workflow->markProductionDone($factory, $order, ['order-attachments/raw-finish.jpg']);

        $this->assertDatabaseHas('notifications', [
            'recipient_role' => UserRole::ShowroomManager->value,
            'title' => 'Production Done',
            'entity_id' => $order->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'recipient_user_id' => $sales->id,
            'title' => 'Production Done',
            'entity_id' => $order->id,
        ]);
        $this->assertSame(
            1,
            ErpNotification::query()
                ->where('recipient_role', UserRole::SuperAdmin->value)
                ->where('title', 'Production Done')
                ->where('entity_id', $order->id)
                ->count()
        );

        // Super Admin can view notifications & unread count includes mirrored events
        $superAdminUnread = ErpNotification::query()
            ->whereNull('recipient_user_id')
            ->where('recipient_role', $superAdmin->role->value)
            ->where('entity_id', $order->id)
            ->count();

        $this->assertSame(5, $superAdminUnread);
    }

    public function test_notification_service_never_self_duplicates_for_super_admin(): void
    {
        $superAdmin = $this->createUser(UserRole::SuperAdmin, 'Chief Admin', 'chief@phase7.test');
        $svc = app(NotificationService::class);

        $svc->notifyRole(UserRole::SuperAdmin, 'Direct Role Alert', 'Hello', 'security', 99);
        $svc->notifyUser($superAdmin, 'Direct User Alert', 'Hi', 'security', 100);

        $this->assertSame(
            1,
            ErpNotification::query()->where('title', 'Direct Role Alert')->count()
        );
        $this->assertSame(
            1,
            ErpNotification::query()->where('title', 'Direct User Alert')->count()
        );
    }

    public function test_short_summary_visual_photo_rules_and_order_view_ui_enhancements(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $sales = $this->createUser(UserRole::SalesManager, 'Sales Two', 'sales2@phase7.test');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'Showroom Two', 'showroom2@phase7.test');
        $factory = $this->createUser(UserRole::FactoryManager, 'Factory Two', 'factory2@phase7.test');

        [$order] = $this->seedOrderWithProduct($sales, 'catalog/c13-model.jpg');
        $item = $order->items()->firstOrFail();

        // Case A: Neither Color nor Reference uploaded -> Factory falls back to Model Image, Showroom has none
        $factoryFallback = $order->shortSummaryVisualPhotos(isFactoryManager: true);
        $this->assertCount(1, $factoryFallback);
        $this->assertSame('model', $factoryFallback[0]['kind']);
        $this->assertSame('/storage/catalog/c13-model.jpg', $factoryFallback[0]['url']);

        $showroomNoUpload = $order->shortSummaryVisualPhotos(isFactoryManager: false);
        $this->assertCount(0, $showroomNoUpload);

        // Case B: No Color photo, Reference pic uploaded -> Factory sees Reference pic (not model fallback)
        Storage::disk('local')->put('order-attachments/ref-pic.jpg', 'img-data');
        $refAtt = OrderAttachment::query()->create([
            'order_id' => $order->id,
            'order_item_id' => null,
            'attachment_type' => AttachmentType::ReferenceDesign,
            'file_url' => 'order-attachments/ref-pic.jpg',
            'uploaded_by_id' => $sales->id,
        ]);

        $order->unsetRelation('attachments')->unsetRelation('items');
        $factoryWithRef = $order->shortSummaryVisualPhotos(isFactoryManager: true);
        $this->assertCount(1, $factoryWithRef);
        $this->assertSame('reference', $factoryWithRef[0]['kind']);
        $this->assertSame(route('erp.attachments.show', $refAtt), $factoryWithRef[0]['url']);

        // Case C: Color photo uploaded -> Showroom & Factory see Color Sample photo
        Storage::disk('local')->put('order-attachments/color-sample.jpg', 'color-data');
        $colorAtt = OrderAttachment::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'attachment_type' => AttachmentType::ColorSamplePhoto,
            'file_url' => 'order-attachments/color-sample.jpg',
            'uploaded_by_id' => $sales->id,
        ]);

        $order->unsetRelation('attachments')->unsetRelation('items');
        $showroomWithColor = $order->shortSummaryVisualPhotos(isFactoryManager: false);
        $this->assertSame('color', $showroomWithColor[0]['kind']);
        $this->assertSame(route('erp.attachments.show', $colorAtt), $showroomWithColor[0]['url']);

        // Approve order & verify ViewOrder renders Short Summary color image, upgraded color card, and full header action labels
        $workflow = app(OrderWorkflowService::class);
        $workflow->verifyPayment($showroom, $order);
        $workflow->approveOrder($showroom, $order);

        $response = $this->actingAs($showroom)
            ->get(OrderResource::getUrl('view', ['record' => $order]))
            ->assertOk();

        $response->assertSee('erp-color-swatch-card', false);
        $response->assertSee('erp-summary-photo-card', false);
        $response->assertSee('Send WhatsApp');
        $response->assertSee('Download Invoice');
        $response->assertSee('Edit Order');
        $response->assertDontSee('Collect Due');

        // Also check CSS includes desktop header wrapping fix to stop right-edge clipping
        $css = file_get_contents(resource_path('css/erp-mobile.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('.fi-header-actions', $css);
        $this->assertStringContainsString('flex-shrink: 1 !important;', $css);
    }
}
