<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\ProductCatalogResource\Pages\ListProductCatalogs;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductModelsPageTest extends TestCase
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

    public function test_role_permissions_price_visibility_and_row_actions_on_product_models_page(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $superAdmin = $this->makeUser(UserRole::SuperAdmin, 'mod-super@example.com');
        $admin = $this->makeUser(UserRole::Admin, 'mod-admin@example.com');
        $showroom = $this->makeUser(UserRole::ShowroomManager, 'mod-showroom@example.com');
        $sales = $this->makeUser(UserRole::SalesManager, 'mod-sales@example.com');
        $factory = $this->makeUser(UserRole::FactoryManager, 'mod-factory@example.com');

        ProductCategory::query()->delete();
        ProductCatalog::query()->delete();

        ProductCategory::query()->create(['name' => 'Sofa', 'is_active' => true]);
        ProductCategory::query()->create(['name' => 'Bed', 'is_active' => true]);

        $activeModel = ProductCatalog::query()->create([
            'model_code' => 'SOFA-101',
            'model_name' => 'Royal 3-Seater Sofa',
            'category' => 'Sofa',
            'standard_price' => 49500,
            'is_active' => true,
        ]);

        ProductCatalog::query()->create([
            'model_code' => 'BED-999',
            'model_name' => 'Archived Classic Bed',
            'category' => 'Bed',
            'standard_price' => 65000,
            'is_active' => false,
        ]);

        // Factory Manager is forbidden (cannot open Product Models)
        $this->actingAs($factory)->get('/erp/product-catalogs')->assertForbidden();

        // Super Admin & Admin: default shows Active only, Bangladeshi ৳ format, + New, Edit & Archive actions, view page accessible
        foreach ([$superAdmin, $admin] as $adminUser) {
            $this->flushSession();
            $this->actingAs($adminUser)
                ->get('/erp/product-catalogs')
                ->assertOk()
                ->assertSee('Product Models')
                ->assertSee('Royal 3-Seater Sofa')
                ->assertSee('SOFA-101')
                ->assertSee('৳ 49,500')
                ->assertDontSee('Archived Classic Bed')
                ->assertSee('erp-mod-new-btn')
                ->assertSee('erp-mod-kebab-btn')
                ->assertSee('Archive');

            $this->actingAs($adminUser)
                ->get("/erp/product-catalogs/{$activeModel->id}")
                ->assertOk()
                ->assertSee('Royal 3-Seater Sofa');
        }

        // Showroom Manager & Sales Manager: Active only, sees price, + New, NO row actions, view page accessible, toggleActive 403
        foreach ([$showroom, $sales] as $staffUser) {
            $this->flushSession();
            $this->actingAs($staffUser)
                ->get('/erp/product-catalogs')
                ->assertOk()
                ->assertSee('Product Models')
                ->assertSee('Royal 3-Seater Sofa')
                ->assertSee('৳ 49,500')
                ->assertDontSee('Archived Classic Bed')
                ->assertSee('erp-mod-new-btn')
                ->assertDontSee('erp-mod-kebab-btn')
                ->assertDontSee('erp-mod-td-actions');

            $this->actingAs($staffUser)
                ->get("/erp/product-catalogs/{$activeModel->id}")
                ->assertOk()
                ->assertSee('Royal 3-Seater Sofa');

            Livewire::actingAs($staffUser)
                ->test(ListProductCatalogs::class)
                ->call('toggleActive', $activeModel->id)
                ->assertForbidden();
        }
    }

    public function test_search_sort_category_chips_status_filter_archive_and_empty_states(): void
    {
        $this->seed(RoleAndAdminSeeder::class);

        $admin = $this->makeUser(UserRole::Admin, 'mod-ops@example.com');

        ProductCategory::query()->delete();
        ProductCatalog::query()->delete();

        ProductCategory::query()->create(['name' => 'Sofa', 'is_active' => true]);
        ProductCategory::query()->create(['name' => 'Bed', 'is_active' => true]);

        // Empty database shows "No models found" + "+ New Model"
        Livewire::actingAs($admin)
            ->test(ListProductCatalogs::class)
            ->assertSee('No models found')
            ->assertSee('+ New Model');

        $alpha = ProductCatalog::query()->create([
            'model_code' => 'BED-10',
            'model_name' => 'Alpha Bed',
            'category' => 'Bed',
            'standard_price' => 108000,
            'is_active' => true,
        ]);
        $zeta = ProductCatalog::query()->create([
            'model_code' => 'SOF-20',
            'model_name' => 'Zeta Sofa',
            'category' => 'Sofa',
            'standard_price' => 35000,
            'is_active' => true,
        ]);
        ProductCatalog::query()->create([
            'model_code' => 'SOF-OLD',
            'model_name' => 'Old Sofa',
            'category' => 'Sofa',
            'standard_price' => 20000,
            'is_active' => false,
        ]);

        Livewire::actingAs($admin)
            ->test(ListProductCatalogs::class)
            // Default: Active only, Name A-Z, Bangladeshi formatting
            ->assertSeeInOrder(['Alpha Bed', 'Zeta Sofa'])
            ->assertSee('৳ 1,08,000')
            ->assertSee('৳ 35,000')
            ->assertDontSee('Old Sofa')
            // Sort Price low-high
            ->call('setSort', 'price_asc')
            ->assertSeeInOrder(['Zeta Sofa', 'Alpha Bed'])
            // Sort Price high-low
            ->call('setSort', 'price_desc')
            ->assertSeeInOrder(['Alpha Bed', 'Zeta Sofa'])
            // Category chip filter
            ->call('setCategory', 'Sofa')
            ->assertSee('Zeta Sofa')
            ->assertDontSee('Alpha Bed')
            ->call('setCategory', '')
            // Search by code
            ->set('search', 'BED-10')
            ->assertSee('Alpha Bed')
            ->assertDontSee('Zeta Sofa')
            // No search results shows "No models match your search" + "Clear filters"
            ->set('search', 'DOES-NOT-EXIST')
            ->assertSee('No models match your search')
            ->assertSee('Clear filters')
            ->call('clearFilters')
            ->assertSee('Alpha Bed')
            // Filter sheet: Archived status
            ->call('setStatusFilter', 'archived')
            ->assertSee('Old Sofa')
            ->assertDontSee('Alpha Bed')
            ->assertSee('erp-mod-filter-badge')
            // Archive an active model
            ->call('toggleActive', $alpha->id);

        $this->assertFalse($alpha->fresh()->is_active);
    }
}
