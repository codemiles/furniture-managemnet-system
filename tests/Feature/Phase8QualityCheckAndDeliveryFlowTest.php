<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Phase8QualityCheckAndDeliveryFlowTest extends TestCase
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

    private function createFactoryOrderInProduction(User $sales, User $showroom, User $factory): Order
    {
        $product = ProductCatalog::query()->create([
            'model_code' => 'QC-505',
            'model_name' => 'Quality Sofa Set',
            'category' => 'Sofa',
            'standard_price' => '30000.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-8801',
            'full_name' => 'Kamrul Hasan',
            'primary_phone' => '01711223344',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(10)->toDateString(),
            'delivery_location' => 'Dhanmondi, Dhaka',
            'discount' => '0',
            'delivery_charge' => '0',
            'advance_paid' => '10000.00',
            'advance_payment_method' => PaymentMethod::Bkash->value,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '30000.00'],
            ],
        ]);

        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order);
        $order = $workflow->markFactoryUnderstood($factory, $order);

        return $workflow->confirmProduction($factory, $order);
    }

    public function test_factory_quality_check_moves_straight_to_production_done_without_photo_upload(): void
    {
        Storage::fake('local');

        $sales = $this->createUser(UserRole::SalesManager, 'Sales QC', 'sales.qc@phase8.test');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'Showroom QC', 'showroom.qc@phase8.test');
        $factory = $this->createUser(UserRole::FactoryManager, 'Factory QC', 'factory.qc@phase8.test');

        $order = $this->createFactoryOrderInProduction($sales, $showroom, $factory);

        // Factory completes Quality Check with a note (no image required when note is provided) & moves straight to Production Done
        Livewire::actingAs($factory)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('mark_production_done')
            ->callAction('mark_production_done', [
                'factory_qc_verified' => true,
                'factory_qc_note' => 'Photo already sent on WhatsApp',
            ])
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::ProductionDone, $order->internal_status);
        $this->assertNotNull($order->factory_qc_verified_at);
        $this->assertSame($factory->id, $order->factory_qc_verified_by_id);
        $this->assertSame(0, $order->attachments()->where('attachment_type', AttachmentType::RawProductionPhoto->value)->count());

        // "Quality Verified" badge renders on the order view and order list
        $this->actingAs($factory)
            ->get(OrderResource::getUrl('view', ['record' => $order]))
            ->assertOk()
            ->assertSee('Quality Verified');

        $this->actingAs($factory)
            ->get(OrderResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Quality Verified');
    }

    public function test_showroom_quality_check_customer_confirmation_ready_to_deliver_and_simple_delivery_flow(): void
    {
        Storage::fake('local');

        $sales = $this->createUser(UserRole::SalesManager, 'Sales Flow', 'sales.flow@phase8.test');
        $showroom = $this->createUser(UserRole::ShowroomManager, 'Showroom Flow', 'showroom.flow@phase8.test');
        $factory = $this->createUser(UserRole::FactoryManager, 'Factory Flow', 'factory.flow@phase8.test');

        $order = $this->createFactoryOrderInProduction($sales, $showroom, $factory);
        $workflow = app(OrderWorkflowService::class);
        $order = $workflow->markProductionDone($factory, $order);
        $order = $workflow->startPolish($showroom, $order);

        // Before Showroom Quality Check: markReadyToDelivery and markDelivered are BOTH blocked
        $this->assertTrue(Gate::forUser($showroom)->allows('verifyShowroomQc', $order));
        $this->assertTrue(Gate::forUser($showroom)->allows('sendCustomerConfirmation', $order));
        $this->assertFalse(Gate::forUser($showroom)->allows('markReadyToDelivery', $order));
        $this->assertFalse(Gate::forUser($showroom)->allows('markDelivered', $order));

        try {
            $workflow->markReadyToDelivery($showroom, $order);
            $this->fail('Expected markReadyToDelivery to require Showroom Quality Check.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Quality Check', $e->getMessage());
        }

        // 1. Showroom Manager completes Quality Check via ViewOrder
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('showroom_quality_check')
            ->assertActionVisible('send_customer_confirmation')
            ->assertActionHidden('mark_ready')
            ->assertActionHidden('mark_delivered')
            ->callAction('showroom_quality_check', [
                'showroom_qc_verified' => true,
            ])
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertNotNull($order->showroom_qc_verified_at);
        $this->assertTrue(Gate::forUser($showroom)->allows('markReadyToDelivery', $order));
        $this->assertFalse(Gate::forUser($showroom)->allows('markDelivered', $order));

        // 2. Customer Confirmation (WhatsApp) stores polished photos & generates secure customer photo links
        Storage::disk('local')->put('order-attachments/polish-cam.jpg', 'cam-bytes');
        Storage::disk('local')->put('order-attachments/polish-gal.jpg', 'gal-bytes');

        $order = $workflow->sendCustomerConfirmation(
            $showroom,
            $order,
            ['order-attachments/polish-cam.jpg', 'order-attachments/polish-gal.jpg'],
            'Please confirm finishing'
        );

        $this->assertNotNull($order->customer_confirmation_sent_at);
        $polishedPhoto = $order->attachments()
            ->where('attachment_type', AttachmentType::PolishedConfirmationPhoto->value)
            ->firstOrFail();

        $waUrl = $workflow->buildWhatsappConfirmationUrl($order);
        $this->assertStringStartsWith('https://wa.me/8801711223344?text=', $waUrl);
        $this->assertStringContainsString('polished-photos', urldecode($waUrl));

        // Token-gated public tracking gallery displays polished photos and protects other attachment types
        $this->get('/track-order?t='.$order->tracking_token)
            ->assertOk()
            ->assertSee('Polished Product Photos')
            ->assertSee('Confirm Design');

        $this->get(route('tracking.polished-photo', ['attachment' => $polishedPhoto->id, 't' => $order->tracking_token]))
            ->assertOk();

        $this->get(route('tracking.polished-photo', ['attachment' => $polishedPhoto->id, 't' => str_repeat('0', 40)]))
            ->assertNotFound();

        $invoiceAtt = $order->latestInvoiceAttachment();
        $this->assertInstanceOf(OrderAttachment::class, $invoiceAtt);
        $this->get(route('tracking.polished-photo', ['attachment' => $invoiceAtt->id, 't' => $order->tracking_token]))
            ->assertNotFound();

        // Check Polish section & Camera/Gallery controls render cleanly on ViewOrder
        $this->actingAs($showroom)
            ->get(OrderResource::getUrl('view', ['record' => $order]))
            ->assertOk()
            ->assertSee('Polish, Quality Check')
            ->assertSee('Send Confirmation to Customer')
            ->assertSee('Ready to Deliver')
            ->assertDontSee('Mark as Delivered');

        // 3. Ready to Deliver shown FIRST, Mark as Delivered hidden until Ready to Deliver is clicked
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('mark_ready')
            ->assertActionHidden('mark_delivered')
            ->callAction('mark_ready')
            ->assertHasNoActionErrors()
            ->assertActionHidden('mark_ready')
            ->assertActionVisible('mark_delivered');

        $order->refresh();
        $this->assertSame(OrderStatus::ReadyToDelivery, $order->internal_status);

        // 4. Mark as Delivered works via simple Confirm/Cancel confirmation popup (zero required form inputs!)
        Livewire::actingAs($showroom)
            ->test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('mark_delivered')
            ->callAction('mark_delivered')
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Delivered, $order->internal_status);
        $this->assertSame(PaymentStatus::AllPaid, $order->payment_status);
        $this->assertSame('0.00', $order->due_amount);
        $this->assertNotNull($order->delivered_at);
    }
}
