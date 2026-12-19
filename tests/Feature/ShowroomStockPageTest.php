<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\ShowroomStockResource\Pages\ListShowroomStocks;
use App\Models\ProductCatalog;
use App\Models\ShowroomStock;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ShowroomStockPageTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $email): User
    {
        $user = User::query()->create([
            'name' => $role->label(),
            'email' => $email,
            'phone' => '017'.random_int(10000000, 99999999),
            'password' => bcrypt('StrongPass@123!'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_showroom_stock_role_permissions_and_add_stock_authorization(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = $this->makeUser(UserRole::SuperAdmin, 'stk-super@example.com');
        $admin = $this->makeUser(UserRole::Admin, 'stk-admin@example.com');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'stk-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'stk-sales@example.com');
        $factory = $this->makeUser(UserRole::FactoryManager, 'stk-factory@example.com');

        $product = ProductCatalog::query()->create([
            'model_code' => 'WRD-401',
            'model_name' => 'Classic Wardrobe',
            'category' => 'Wardrobe',
            'standard_price' => 42000,
            'is_active' => true,
        ]);

        $stock = ShowroomStock::query()->create([
            'product_id' => $product->id,
            'available_qty' => 2,
            'display_qty' => 1,
        ]);

        // Factory Manager cannot view Showroom Stock
        $this->actingAs($factory)->get('/erp/showroom-stocks')->assertForbidden();

        // Showroom Manager sees Add Stock button and row "+" button
        $this->flushSession();
        $this->actingAs($showroom)
            ->get('/erp/showroom-stocks')
            ->assertOk()
            ->assertSee('Showroom Stock')
            ->assertSee('Classic Wardrobe')
            ->assertSee('WRD-401')
            ->assertSee('1 on display')
            ->assertSee('erp-stk-add-btn')
            ->assertSee('erp-stk-plus-btn');

        // Sales, Admin, Super Admin can view list & history sheet, but CANNOT add stock
        foreach ([$sales, $admin, $superAdmin] as $viewer) {
            $this->flushSession();
            $this->actingAs($viewer)
                ->get('/erp/showroom-stocks')
                ->assertOk()
                ->assertSee('Showroom Stock')
                ->assertSee('Classic Wardrobe')
                ->assertDontSee('erp-stk-add-btn')
                ->assertDontSee('erp-stk-plus-btn');

            Livewire::actingAs($viewer)
                ->test(ListShowroomStocks::class)
                ->call('openDetails', $stock->id)
                ->assertSee('Recent stock movements')
                ->call('openAddStock', $product->id)
                ->assertForbidden();
        }
    }

    public function test_summary_strip_chips_sort_add_stock_stepper_history_and_empty_states(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $showroom = $this->makeUser(UserRole::ShowroomManager, 'stk-ops@example.com');

        // Empty state
        Livewire::actingAs($showroom)
            ->test(ListShowroomStocks::class)
            ->assertSee('No showroom stock yet')
            ->assertSee('+ Add Stock');

        $pIn = ProductCatalog::query()->create([
            'model_code' => 'SOF-10',
            'model_name' => 'Alpha Sofa',
            'category' => 'Sofa',
            'standard_price' => 35000,
            'is_active' => true,
        ]);
        $pLow = ProductCatalog::query()->create([
            'model_code' => 'WRD-20',
            'model_name' => 'Beta Wardrobe',
            'category' => 'Wardrobe',
            'standard_price' => 45000,
            'is_active' => true,
        ]);
        $pOut = ProductCatalog::query()->create([
            'model_code' => 'BED-30',
            'model_name' => 'Gamma Bed',
            'category' => 'Bed',
            'standard_price' => 55000,
            'is_active' => true,
        ]);

        ShowroomStock::query()->create(['product_id' => $pIn->id, 'available_qty' => 5, 'display_qty' => 1]);
        $lowStock = ShowroomStock::query()->create(['product_id' => $pLow->id, 'available_qty' => 2, 'display_qty' => 1]);
        ShowroomStock::query()->create(['product_id' => $pOut->id, 'available_qty' => 0, 'display_qty' => 0]);

        Livewire::actingAs($showroom)
            ->test(ListShowroomStocks::class)
            // Summary strip: 3 models, 7 pcs available, 1 out of stock
            ->assertSee('pcs available')
            ->assertSee('out of stock')
            // Lowest stock sort puts Gamma Bed (0) first
            ->call('setSort', 'lowest_stock')
            ->assertSeeInOrder(['Gamma Bed', 'Beta Wardrobe', 'Alpha Sofa'])
            // Chips: Low stock (1-2) shows Beta Wardrobe only
            ->call('setStatusChip', 'low_stock')
            ->assertSee('Beta Wardrobe')
            ->assertDontSee('Alpha Sofa')
            ->assertDontSee('Gamma Bed')
            // Chips: Out of stock shows Gamma Bed only
            ->call('setStatusChip', 'out_of_stock')
            ->assertSee('Gamma Bed')
            ->assertDontSee('Alpha Sofa')
            // Search no match
            ->call('setStatusChip', 'all')
            ->set('search', 'NO-MODEL-XYZ')
            ->assertSee('No models match your search')
            ->call('clearFilters')
            // Add Stock stepper: Current 2 -> New 5 (+3), saves via InventoryService & logs movement
            ->call('openAddStock', $pLow->id)
            ->call('incrementAddQty')
            ->call('incrementAddQty')
            ->assertSee('Current:')
            ->assertSee('New:')
            ->set('addNotes', 'Factory batch #12')
            ->call('saveAddStock')
            // Details sheet shows new movement history
            ->call('openDetails', $lowStock->id)
            ->assertSee('Stock added')
            ->assertSee('+3')
            ->assertSee('Factory batch #12');

        $this->assertSame(5, $lowStock->fresh()->available_qty);
    }
}
