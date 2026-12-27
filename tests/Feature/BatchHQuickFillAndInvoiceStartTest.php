<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\IdSequence;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use App\Services\SequenceService;
use App\Services\WhatsappMessageService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class BatchHQuickFillAndInvoiceStartTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, string $email, string $phone, string $name): User
    {
        $user = User::query()->create([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'password' => Hash::make('BatchHPass88'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_quick_fill_colour_photo_shows_attached_state_applies_to_form_and_saves_with_order(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.bh@rahima.test', '01788000001', 'Sales BH');

        $product = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Sofa Cum Bed',
            'category' => 'Sofa',
            'standard_price' => '13500.00',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'customer_code' => 'CUST-BH01',
            'full_name' => 'Quick Fill Buyer',
            'primary_phone' => '01788001122',
            'street_address' => 'Mirpur, Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $this->actingAs($sales);

        $sampleText = "নাম - Quick Fill Buyer\nফোন - 01788001122\nঠিকানা - Mirpur, Dhaka\nপ্রোডাক্ট - C 13\nকালার - কাঠ কালার\nকাঠ - মেহেগুনি\nপ্রাইজ - ১৩৫০০ টাকা\nডেলিভারি চার্জ - ১০০০ টাকা";
        $photo = UploadedFile::fake()->image('wood-swatch.jpg', 400, 400);

        $component = Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal')
            ->set('quickFillRawText', $sampleText)
            ->set('quickFillPendingPhoto', $photo)
            ->assertSee('Photo attached')
            ->assertSee('wood-swatch.jpg')
            ->call('parseQuickFill')
            ->assertSet('quickFillStep', 'preview')
            ->call('applyQuickFill')
            ->assertSet('quickFillOpen', false)
            ->assertSet('quickFillHasColorPhoto', true)
            ->assertNotified('Applied. 1 colour photo attached.');

        // Verify the persisted path is in the form's first item color_photos
        $items = $component->get('data.items');
        $this->assertIsArray($items);
        $firstKey = array_key_first($items);
        $colorPhotos = $items[$firstKey]['color_photos'] ?? [];
        $this->assertCount(1, $colorPhotos);

        $storedPath = array_values($colorPhotos)[0];
        $this->assertIsString($storedPath);
        $this->assertStringStartsWith('order-attachments/qf-color-', $storedPath);
        $this->assertTrue(Storage::disk('local')->exists($storedPath));

        // Edit another field (delivery_location) before creating the order -> photo must persist & appear in Order View
        $component
            ->set('data.fulfillment_source', FulfillmentSource::Factory->value)
            ->set('data.expected_delivery_date', now()->addDays(6)->toDateString())
            ->set('data.delivery_location', 'Mirpur 10, Dhaka (Edited)')
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame('Mirpur 10, Dhaka (Edited)', $order->delivery_location);

        $attachment = OrderAttachment::query()
            ->where('order_id', $order->id)
            ->where('attachment_type', AttachmentType::ColorSamplePhoto->value)
            ->first();
        $this->assertNotNull($attachment);
        $this->assertStringStartsWith(pathinfo($storedPath, PATHINFO_DIRNAME).'/'.pathinfo($storedPath, PATHINFO_FILENAME), $attachment->file_url);
        $this->assertTrue(Storage::disk('local')->exists($attachment->file_url));

        // Order View renders the saved colour photo under Color & Visual Reference (never as main item thumb)
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSuccessful()
            ->assertSee('Color Sample')
            ->assertSee(route('erp.attachments.show', $attachment), false);

        $summaryHtml = view('filament.infolists.order-short-summary', ['record' => $order->fresh(['items', 'attachments', 'customer'])])->render();
        $this->assertStringContainsString('Color &amp; Visual Reference', $summaryHtml);
        $this->assertStringContainsString(route('erp.attachments.show', $attachment), $summaryHtml);
    }

    public function test_invoice_start_command_is_increase_only_supports_dry_run_and_confirm_and_generates_inv_5214(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->createUser(UserRole::SalesManager, 'sales.seq@rahima.test', '01788000002', 'Sales Seq');
        $product = ProductCatalog::query()->create([
            'model_code' => 'SEQ-1',
            'model_name' => 'Seq Chair',
            'category' => 'Chair',
            'standard_price' => '5000.00',
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-SEQ1',
            'full_name' => 'Sequence Customer',
            'primary_phone' => '01788002233',
            'street_address' => 'Dhaka',
            'created_by_id' => $sales->id,
        ]);

        $workflow = app(OrderWorkflowService::class);

        // Create an existing order first (gets INV-0001)
        $oldOrder = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '5000.00']],
        ]);
        $this->assertSame('INV-0001', $oldOrder->invoice_no);

        // 1. Dry-run previews INV-5214 without changing id_sequences
        $this->artisan('erp:set-invoice-start', ['start' => 5214, '--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN] Would set invoice_no counter to 5213. Next invoice would be: INV-5214')
            ->assertExitCode(0);

        $this->assertSame(1, (int) IdSequence::query()->where('name', 'invoice_no')->value('current_value'));

        // 2. Without --confirm or --dry-run -> refuses & changes nothing
        $this->artisan('erp:set-invoice-start', ['start' => 5214])
            ->assertExitCode(1);
        $this->assertSame(1, (int) IdSequence::query()->where('name', 'invoice_no')->value('current_value'));

        // 3. Apply with --confirm -> sets counter to 5213, logs activity, prints INV-5214
        $this->artisan('erp:set-invoice-start', ['start' => 5214, '--confirm' => true])
            ->expectsOutputToContain('INV-5214')
            ->assertExitCode(0);

        $this->assertSame(5213, (int) IdSequence::query()->where('name', 'invoice_no')->value('current_value'));
        $this->assertTrue(ActivityLog::query()->where('action_code', 'INVOICE_SEQUENCE_UPDATED')->exists());

        // 4. Counter CANNOT go down or stay equal
        $this->artisan('erp:set-invoice-start', ['start' => 5213, '--confirm' => true])->assertExitCode(1);
        $this->artisan('erp:set-invoice-start', ['start' => 100, '--confirm' => true])->assertExitCode(1);

        // 5. Next new order gets INV-5214, then INV-5215; old INV-0001 stays untouched
        $order5214 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '5000.00']],
        ]);
        $order5215 = $workflow->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => now()->addDays(4)->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '5000.00']],
        ]);

        $this->assertSame('INV-0001', $oldOrder->fresh()->invoice_no);
        $this->assertSame('INV-5214', $order5214->invoice_no);
        $this->assertSame('INV-5215', $order5215->invoice_no);

        // WhatsApp & public tracking work cleanly with INV-5214
        $waText = app(WhatsappMessageService::class)->buildMessageForOrder($order5214, 'invoice');
        $this->assertStringContainsString('INV-5214', $waText);
        $this->get('/t/'.$order5214->short_code)->assertOk()->assertSee('INV-5214');

        // Sequential/concurrent calls via SequenceService always give unique numbers and expand > 9999 cleanly
        $seq = app(SequenceService::class);
        $generated = [];
        for ($i = 0; $i < 5; $i++) {
            $generated[] = $seq->nextInvoiceNumber();
        }
        $this->assertSame(['INV-5216', 'INV-5217', 'INV-5218', 'INV-5219', 'INV-5220'], $generated);

        $seq->setInvoiceStart(10000, dryRun: false);
        $this->assertSame('INV-10000', $seq->nextInvoiceNumber());
    }
}
