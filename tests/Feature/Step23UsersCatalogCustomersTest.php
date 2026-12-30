<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\ProductCatalogResource\Pages\CreateProductCatalog;
use App\Filament\Resources\ProductCategoryResource\Pages\CreateProductCategory;
use App\Filament\Resources\ProductCategoryResource\Pages\ViewProductCategory;
use App\Filament\Resources\ProductCategoryResource\RelationManagers\ProductsRelationManager;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\User;
use Database\Seeders\RoleAndAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class Step23UsersCatalogCustomersTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(UserRole $role): User
    {
        $this->seed(RoleAndAdminSeeder::class);

        $user = User::query()->create([
            'name' => $role->label(),
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => $role->value.'.'.uniqid().'@rahima.test',
            'password' => Hash::make('StrongPass!123'),
            'role' => $role,
            'status' => UserStatus::Active,
            'must_change_password' => false,
        ]);

        $user->syncRoles([$role->value]);

        return $user;
    }

    public function test_only_super_admin_can_manage_users_and_nobody_can_delete_them(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $this->actingAs($sales)->get('/erp/users')->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/users')->assertForbidden();
        $this->flushSession();
        $this->actingAs($factory)->get('/erp/users')->assertForbidden();
        $this->flushSession();

        $this->actingAs($admin)->get('/erp/users')->assertOk();

        Livewire::actingAs($admin)
            ->test(CreateUser::class)
            ->fillForm([
                'name' => 'New Sales Staff',
                'phone' => '01812345678',
                'email' => 'newsales@rahima.test',
                'role' => UserRole::SalesManager->value,
                'designation' => 'Executive',
                'status' => UserStatus::Active->value,
                'password' => 'StaffPass!123',
                'password_confirmation' => 'StaffPass!123',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::query()->where('email', 'newsales@rahima.test')->firstOrFail();
        $this->assertFalse($created->must_change_password);
        $this->assertTrue($created->hasRole(UserRole::SalesManager->value));
        $this->assertFalse(Gate::forUser($admin)->allows('delete', $created));

        // Newly created user can access ERP directly without forced temporary-password change
        $this->flushSession();
        $this->actingAs($created)->get('/erp/orders')->assertOk();

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action_code' => 'USER_CREATED',
            'entity_id' => $created->id,
        ]);
    }

    public function test_deactivating_user_revokes_their_sessions(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);

        DB::table('sessions')->insert([
            'id' => 'fake-session-123',
            'user_id' => $sales->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'payload' => base64_encode('test'),
            'last_activity' => now()->timestamp,
        ]);

        Livewire::actingAs($admin)
            ->test(ListUsers::class)
            ->callTableAction('toggle_status', $sales);

        $sales->refresh();
        $this->assertSame(UserStatus::Inactive, $sales->status);
        $this->assertDatabaseMissing('sessions', ['id' => 'fake-session-123']);
    }

    public function test_super_admin_and_sales_can_create_catalog_while_only_super_admin_can_edit(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $this->actingAs($sales)->get('/erp/product-catalogs/create')->assertOk();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/product-catalogs/create')->assertOk();
        $this->flushSession();
        $this->actingAs($factory)->get('/erp/product-catalogs')->assertForbidden();
        $this->flushSession();

        Livewire::actingAs($sales)
            ->test(CreateProductCategory::class)
            ->fillForm([
                'name' => 'Book Shelf',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('product_categories', ['name' => 'Book Shelf', 'is_active' => true]);

        Livewire::actingAs($admin)
            ->test(CreateProductCatalog::class)
            ->assertFormFieldDoesNotExist('model_name')
            ->fillForm([
                'model_code' => 'sofa-101',
                'category' => 'Sofa',
                'standard_price' => '45000.00',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::actingAs($sales)
            ->test(CreateProductCatalog::class)
            ->assertFormFieldDoesNotExist('model_name')
            ->fillForm([
                'model_code' => 'chair-202',
                'category' => 'Book Shelf',
                'standard_price' => '13500.00',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = ProductCatalog::query()->where('model_code', 'SOFA-101')->firstOrFail();
        $this->assertSame('SOFA-101', $product->model_name);
        $this->assertSame('45000.00', $product->standard_price);
        $this->assertFalse(Gate::forUser($admin)->allows('delete', $product));
        $this->assertFalse(Gate::forUser($sales)->allows('update', $product));
        $this->assertFalse(Gate::forUser($showroom)->allows('update', $product));
        $this->assertTrue(Gate::forUser($admin)->allows('update', $product));

        $this->actingAs($sales)->get('/erp/product-catalogs')->assertOk()->assertSee('SOFA-101')->assertSee('CHAIR-202');
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/product-catalogs/create')->assertOk();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/product-categories/create')->assertOk();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/product-catalogs')->assertOk()->assertSee('SOFA-101');
        $this->flushSession();

        $bookShelfCategory = ProductCategory::query()->where('name', 'Book Shelf')->firstOrFail();
        $this->actingAs($sales)->get('/erp/product-categories')->assertOk()->assertSee('Book Shelf')->assertSee('1 model');
        $this->flushSession();
        $this->actingAs($sales)->get("/erp/product-categories/{$bookShelfCategory->id}")->assertOk();

        Livewire::actingAs($sales)
            ->test(ProductsRelationManager::class, [
                'ownerRecord' => $bookShelfCategory,
                'pageClass' => ViewProductCategory::class,
            ])
            ->assertCanSeeTableRecords([$salesChair = ProductCatalog::query()->where('model_code', 'CHAIR-202')->firstOrFail()]);
        $this->assertNotNull($salesChair);
    }

    public function test_only_sales_manager_creates_customers_with_atomic_code_and_unique_bd_phone(): void
    {
        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        $this->actingAs($admin)->get('/erp/customers/create')->assertForbidden();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/customers/create')->assertOk();
        $this->flushSession();
        $this->actingAs($factory)->get('/erp/customers')->assertForbidden();
        $this->flushSession();

        $this->actingAs($admin)->get('/erp/customers')->assertOk();
        $this->flushSession();
        $this->actingAs($showroom)->get('/erp/customers')->assertOk();
        $this->flushSession();

        // Reject invalid BD phone
        Livewire::actingAs($sales)
            ->test(CreateCustomer::class)
            ->fillForm([
                'full_name' => 'Bad Phone Customer',
                'primary_phone' => '02812345678',
            ])
            ->call('create')
            ->assertHasFormErrors(['primary_phone']);

        // Valid creation generates CUST-0001 with only Name, Phone/WhatsApp, Secondary Phone, Email
        Livewire::actingAs($sales)
            ->test(CreateCustomer::class)
            ->fillForm([
                'full_name' => 'Karim Uddin',
                'primary_phone' => '01712345678',
                'alt_phone' => '01812345678',
                'email' => 'karim@example.com',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $customer1 = Customer::query()->where('primary_phone', '01712345678')->firstOrFail();
        $this->assertSame('CUST-0001', $customer1->customer_code);
        $this->assertSame('karim@example.com', $customer1->email);
        $this->assertSame($sales->id, $customer1->created_by_id);

        // Duplicate primary_phone is rejected
        Livewire::actingAs($sales)
            ->test(CreateCustomer::class)
            ->fillForm([
                'full_name' => 'Duplicate Phone',
                'primary_phone' => '01712345678',
            ])
            ->call('create')
            ->assertHasFormErrors(['primary_phone']);
    }

    public function test_all_roles_can_edit_own_profile_name_email_and_avatar(): void
    {
        Storage::fake('public');

        $this->seed(RoleAndAdminSeeder::class);
        $admin = User::query()->where('role', UserRole::SuperAdmin->value)->firstOrFail();
        $sales = $this->createStaff(UserRole::SalesManager);
        $showroom = $this->createStaff(UserRole::ShowroomManager);
        $factory = $this->createStaff(UserRole::FactoryManager);

        foreach ([$admin, $sales, $showroom, $factory] as $staff) {
            $this->actingAs($staff)
                ->get('/erp/profile')
                ->assertOk()
                ->assertSee('Profile Information')
                ->assertSee('Profile Photo');
            $this->flushSession();
        }

        // Duplicate email belonging to another user is rejected
        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->fillForm([
                'name' => 'Updated Sales',
                'email' => $admin->email,
            ])
            ->call('save')
            ->assertHasFormErrors(['email']);

        // Sales Manager can update name, email, and upload profile photo without changing password
        $avatarFile = UploadedFile::fake()->image('sales-avatar.jpg', 200, 200);

        Livewire::actingAs($sales)
            ->test(EditProfile::class)
            ->fillForm([
                'name' => 'Mahmudul Hasan',
                'email' => 'mahmudul.sales@rahima.test',
                'avatar_url' => $avatarFile,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sales->refresh();
        $this->assertSame('Mahmudul Hasan', $sales->name);
        $this->assertSame('mahmudul.sales@rahima.test', $sales->email);
        $this->assertNotNull($sales->avatar_url);
        $this->assertStringStartsWith('/storage/avatars/', (string) $sales->getFilamentAvatarUrl());
        Storage::disk('public')->assertExists($sales->avatar_url);
    }
}
