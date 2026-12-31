<?php

namespace Tests\Feature;

use App\Enums\FulfillmentSource;
use App\Enums\UserRole;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\Customer;
use App\Models\OrderInternalNote;
use App\Models\OrderInternalNoteReaction;
use App\Models\OrderInternalNoteRecipient;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\OrderInternalNoteService;
use App\Services\OrderWorkflowService;
use App\Support\ErpDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class InternalNoteReactionsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_staff_can_toggle_and_switch_like_and_dislike_reactions_and_marks_seen(): void
    {
        $superAdmin = User::factory()->create([
            'name' => 'Shakil Owner',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SuperAdmin->value,
            'status' => 'active',
        ]);
        $showroom = User::factory()->create([
            'name' => 'Rahima Showroom',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::ShowroomManager->value,
            'status' => 'active',
        ]);
        $sales = User::factory()->create([
            'name' => 'Karim Sales',
            'phone' => '017'.random_int(10000000, 99999999),
            'role' => UserRole::SalesManager->value,
            'status' => 'active',
        ]);

        $cat = ProductCategory::query()->create(['name' => 'React Cat '.uniqid()]);
        $product = ProductCatalog::query()->create([
            'category' => $cat->name,
            'model_code' => 'RX-'.strtoupper(substr(uniqid(), -4)),
            'model_name' => 'React Chair',
            'standard_price' => 12000,
            'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-RX-'.uniqid(),
            'full_name' => 'Reaction Client',
            'primary_phone' => '017'.random_int(10000000, 99999999),
            'created_by_id' => $sales->id,
        ]);

        $order = app(OrderWorkflowService::class)->createOrder($sales, [
            'customer_id' => $customer->id,
            'fulfillment_source' => FulfillmentSource::Factory->value,
            'expected_delivery_date' => ErpDate::nowDhaka()->addDays(5)->toDateString(),
            'delivery_charge' => 500,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 12000]],
        ]);
        $order = app(OrderWorkflowService::class)->approveOrder($showroom, $order);

        /** @var OrderInternalNote $note */
        $note = app(OrderInternalNoteService::class)->createMessage(
            $order,
            $sales,
            'Please use dark teak polish',
            null,
            null,
            null,
            'selected',
            [$showroom->id, $superAdmin->id],
        );

        // Showroom Manager taps Like -> saved, displayed with name, and marks seen_at
        $this->actingAs($showroom);
        $lw = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->call('toggleInternalNoteReaction', $note->id, 'like')
            ->assertSee('Rahima Showroom');

        $this->assertDatabaseHas('order_internal_note_reactions', [
            'note_id' => $note->id,
            'user_id' => $showroom->id,
            'reaction' => OrderInternalNoteReaction::LIKE,
        ]);

        $recipient = OrderInternalNoteRecipient::query()
            ->where('note_id', $note->id)
            ->where('user_id', $showroom->id)
            ->first();
        $this->assertNotNull($recipient?->seen_at);

        // Switching Like -> Dislike updates the single row (no duplicate)
        $lw->call('toggleInternalNoteReaction', $note->id, 'dislike');
        $this->assertDatabaseHas('order_internal_note_reactions', [
            'note_id' => $note->id,
            'user_id' => $showroom->id,
            'reaction' => OrderInternalNoteReaction::DISLIKE,
        ]);
        $this->assertSame(1, OrderInternalNoteReaction::query()->where('note_id', $note->id)->where('user_id', $showroom->id)->count());

        // Tapping Dislike again removes the reaction
        $lw->call('toggleInternalNoteReaction', $note->id, 'dislike');
        $this->assertSame(0, OrderInternalNoteReaction::query()->where('note_id', $note->id)->where('user_id', $showroom->id)->count());

        // Super Admin likes it too -> shows Shakil Owner
        $this->actingAs($superAdmin);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->call('toggleInternalNoteReaction', $note->id, 'like')
            ->assertSee('Shakil Owner');

        $this->assertDatabaseHas('order_internal_note_reactions', [
            'note_id' => $note->id,
            'user_id' => $superAdmin->id,
            'reaction' => OrderInternalNoteReaction::LIKE,
        ]);
    }
}
