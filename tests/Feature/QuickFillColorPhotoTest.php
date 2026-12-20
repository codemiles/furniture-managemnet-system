<?php

namespace Tests\Feature;

use App\Enums\AttachmentType;
use App\Enums\FulfillmentSource;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\OrderResource\Pages\CreateOrder;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\ProductCatalog;
use App\Models\User;
use App\Services\OrderWorkflowService;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class QuickFillColorPhotoTest extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(UserRole $role): User
    {
        $user = User::query()->create([
            'name' => $role->label().' QFP',
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.qfp.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);
        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_quick_fill_color_photo_attaches_to_single_item_and_is_visible_to_factory_manager(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager);
        $showroom = $this->makeStaff(UserRole::ShowroomManager);
        $factory = $this->makeStaff(UserRole::FactoryManager);

        ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Classic Bed C-13',
            'category' => 'Bed',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        $message = <<<'TEXT'
নাম - কামাল হোসেন
ফোন - 01711223344
ঠিকানা - Mirpur 10, Dhaka
প্রোডাক্ট - C-13
কালার - কাঠ কালার
সাইজ - ৬*৪ ফিট
কাঠ - মেহেগুনি
প্রাইজ - ১০৮০০
ডেলিভারি চার্জ - ১০০০
এডভান্স - ২০০০
TEXT;

        $this->actingAs($sales);

        $photo = UploadedFile::fake()->image('wood-sample.jpg', 800, 600);

        Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal')
            ->set('quickFillRawText', $message)
            ->set('quickFillPendingPhoto', $photo)
            ->assertSet('quickFillPhotoError', null)
            ->assertSet('quickFillOpen', true)
            ->call('parseQuickFill')
            ->assertSet('quickFillStep', 'preview')
            ->call('applyQuickFill')
            ->assertSet('quickFillOpen', false)
            ->assertSet('quickFillApplied', true)
            ->assertDispatched('erp-quickfill-applied')
            ->set('data.fulfillment_source', FulfillmentSource::Factory->value)
            ->set('data.advance_payment_method', PaymentMethod::Bkash->value)
            ->set('data.expected_delivery_date', now('Asia/Dhaka')->addDays(5)->toDateString())
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->with(['items.attachments', 'attachments'])->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertCount(1, $order->items);

        $item = $order->items->first();
        $colorAttachments = $item->attachments->where('attachment_type', AttachmentType::ColorSamplePhoto);
        $this->assertCount(1, $colorAttachments);
        $this->assertStringStartsWith('order-attachments/', $colorAttachments->first()->file_url);
        Storage::disk('local')->assertExists($colorAttachments->first()->file_url);

        // Approve the order so factory_manager can view it and see the color sample photo
        $workflow = app(OrderWorkflowService::class);
        $workflow->verifyPayment($showroom, $order);
        $order = $workflow->approveOrder($showroom, $order->fresh());

        $this->actingAs($factory);
        $attachmentId = $colorAttachments->first()->id;
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSuccessful()
            ->assertSee('কাঠ কালার')
            ->assertSee("/erp/attachments/{$attachmentId}");
    }

    public function test_quick_fill_color_photos_attach_to_selected_items_in_two_item_order(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager);

        $c13 = ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Classic Bed C-13',
            'category' => 'Bed',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        $sofa = ProductCatalog::query()->create([
            'model_code' => 'SOFA-101',
            'model_name' => 'Royal Sofa',
            'category' => 'Sofa',
            'standard_price' => '30000.00',
            'is_active' => true,
        ]);

        $message = <<<'TEXT'
নাম - তানভীর আহমেদ
ফোন - 01812345678
ঠিকানা - Dhanmondi, Dhaka
প্রোডাক্ট - C-13
কালার - কাঠ কালার
প্রাইজ - ১১০০০
প্রোডাক্ট - SOFA-101
কালার - ডার্ক ওয়ালনাট
প্রাইজ - ২৮০০০
ডেলিভারি চার্জ - ১৫০০
এডভান্স - ৫০০০
TEXT;

        $this->actingAs($sales);

        $photo1 = UploadedFile::fake()->image('item1-color.jpg', 600, 600);
        $photo2 = UploadedFile::fake()->image('item2-color.png', 600, 600);

        $component = Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal')
            ->set('quickFillRawText', $message)
            ->set('quickFillPendingPhoto', $photo1)
            ->set('quickFillPendingPhoto', $photo2)
            ->call('parseQuickFill');

        $photoIds = array_keys($component->get('quickFillColorPhotos'));
        $this->assertCount(2, $photoIds);

        // Assign photo 2 to Item 2 (index 1); photo 1 stays on Item 1 (index 0)
        $component
            ->call('setQuickFillPhotoItem', $photoIds[1], 1)
            ->call('applyQuickFill')
            ->set('data.fulfillment_source', FulfillmentSource::Factory->value)
            ->set('data.advance_payment_method', PaymentMethod::Cash->value)
            ->set('data.expected_delivery_date', now('Asia/Dhaka')->addDays(7)->toDateString())
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->with(['items.attachments'])->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertCount(2, $order->items);

        $item1 = $order->items->firstWhere('product_id', $c13->id);
        $item2 = $order->items->firstWhere('product_id', $sofa->id);

        $this->assertNotNull($item1);
        $this->assertNotNull($item2);
        $this->assertCount(1, $item1->attachments->where('attachment_type', AttachmentType::ColorSamplePhoto));
        $this->assertCount(1, $item2->attachments->where('attachment_type', AttachmentType::ColorSamplePhoto));
    }

    public function test_photo_without_color_text_shows_warning_in_preview(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager);

        ProductCatalog::query()->create([
            'model_code' => 'C-13',
            'model_name' => 'Classic Bed C-13',
            'category' => 'Bed',
            'standard_price' => '12000.00',
            'is_active' => true,
        ]);

        $message = <<<'TEXT'
নাম - সাইফুল ইসলাম
ফোন - 01911223344
ঠিকানা - Uttara, Dhaka
প্রোডাক্ট - C-13
প্রাইজ - ১০৮০০
TEXT;

        $this->actingAs($sales);
        $photo = UploadedFile::fake()->image('sample-only.jpg', 500, 500);

        $component = Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal')
            ->set('quickFillRawText', $message)
            ->set('quickFillPendingPhoto', $photo)
            ->call('parseQuickFill')
            ->assertSet('quickFillStep', 'preview');

        $preview = $component->get('quickFillParsed.preview');
        $colorRow = collect($preview)->firstWhere('key', 'item_0_color');

        $this->assertNotNull($colorRow);
        $this->assertSame('check', $colorRow['status']);
        $this->assertSame('Color photo added, color name not found', $colorRow['reason']);
        $this->assertCount(1, $colorRow['photo_ids'] ?? []);
    }

    public function test_cancel_or_unsubmitted_quick_fill_leaves_no_saved_attachments_and_reopen_preserves_state(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager);
        $this->actingAs($sales);

        $photo = UploadedFile::fake()->image('temp-sample.jpg', 500, 500);

        $component = Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal')
            ->set('quickFillRawText', "নাম - টেস্ট\nফোন - 01700000001")
            ->set('quickFillPendingPhoto', $photo)
            ->call('closeQuickFillModal')
            ->assertSet('quickFillOpen', false);

        // Reopening preserves photos & text
        $component->call('openQuickFillModal')->assertSet('quickFillOpen', true);
        $this->assertCount(1, $component->get('quickFillColorPhotos'));
        $this->assertSame("নাম - টেস্ট\nফোন - 01700000001", $component->get('quickFillRawText'));

        // Nothing persisted permanently in order-attachments/ or DB
        $this->assertSame([], Storage::disk('local')->files('order-attachments'));
        $this->assertSame(0, OrderAttachment::query()->count());
        $this->assertSame(0, Order::query()->count());
    }

    public function test_rejects_non_image_oversized_and_more_than_five_photos(): void
    {
        Storage::fake('local');
        $this->seed(RoleAndAdminSeeder::class);

        $sales = $this->makeStaff(UserRole::SalesManager);
        $this->actingAs($sales);

        $component = Livewire::test(CreateOrder::class)
            ->call('openQuickFillModal');

        // 1. Non-image rejected
        $pdf = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');
        $component->set('quickFillPendingPhoto', $pdf);
        $this->assertCount(0, $component->get('quickFillColorPhotos'));
        $this->assertStringContainsString('Only JPG, PNG, WebP, or GIF', (string) $component->get('quickFillPhotoError'));

        // 2. Oversized (> 4 MB) rejected
        $huge = UploadedFile::fake()->image('huge.jpg')->size(5000);
        $component->set('quickFillPendingPhoto', $huge);
        $this->assertCount(0, $component->get('quickFillColorPhotos'));
        $this->assertStringContainsString('ছবিটি অনেক বড়', (string) $component->get('quickFillPhotoError'));

        // 3. Max 5 allowed; 6th rejected
        for ($i = 1; $i <= 5; $i++) {
            $component->set('quickFillPendingPhoto', UploadedFile::fake()->image("sample-{$i}.jpg", 300, 300));
        }
        $this->assertCount(5, $component->get('quickFillColorPhotos'));
        $this->assertNull($component->get('quickFillPhotoError'));

        $component->set('quickFillPendingPhoto', UploadedFile::fake()->image('sample-6.jpg', 300, 300));
        $this->assertCount(5, $component->get('quickFillColorPhotos'));
        $this->assertStringContainsString('Maximum 5', (string) $component->get('quickFillPhotoError'));
    }
}
