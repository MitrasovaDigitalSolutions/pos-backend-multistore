<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\ExpenseCategory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ExpenseCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $managerUser;
    protected User $supervisorUser;
    protected User $cashierUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        // Create Cash Accounts needed by seeder or tests
        CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 1000000]);
        CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 5000000]);

        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->managerUser = User::create([
            'name' => 'Manager Store',
            'username' => 'manager_store',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->managerUser->assignRole('manajer_toko');

        $this->supervisorUser = User::create([
            'name' => 'Supervisor POS',
            'username' => 'spv_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->supervisorUser->assignRole('supervisor');

        $this->cashierUser = User::create([
            'name' => 'Cashier POS',
            'username' => 'cashier_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_authorized_users_can_list_and_view_categories(): void
    {
        $category = ExpenseCategory::create([
            'nama' => 'Listrik',
            'keterangan' => 'Tagihan listrik bulanan',
            'is_recurring' => true,
            'hari_jatuh_tempo' => 15,
        ]);

        // Admin can list
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/expense-categories');
        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama', 'Listrik');

        // Manager can list
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/expense-categories')
            ->assertOk();

        // Supervisor can list
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/expense-categories')
            ->assertOk();

        // Cashier cannot list
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/expense-categories')
            ->assertStatus(403);

        // View single detail
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/expense-categories/{$category->uid}")
            ->assertOk()
            ->assertJsonPath('data.nama', 'Listrik');
    }

    public function test_manager_and_above_can_create_categories(): void
    {
        $payload = [
            'nama' => 'Wifi',
            'keterangan' => 'Tagihan internet bulanan',
            'is_recurring' => true,
            'hari_jatuh_tempo' => 20,
        ];

        // Cashier fails
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/expense-categories', $payload)
            ->assertStatus(403);

        // Supervisor fails
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->postJson('/api/v1/expense-categories', $payload)
            ->assertStatus(403);

        // Manager succeeds
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/expense-categories', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('data.nama', 'Wifi')
            ->assertJsonPath('data.is_recurring', true)
            ->assertJsonPath('data.hari_jatuh_tempo', 20);

        $this->assertDatabaseHas('expense_categories', [
            'nama' => 'Wifi',
        ]);
    }

    public function test_categories_validation_rules(): void
    {
        ExpenseCategory::create([
            'nama' => 'Listrik',
        ]);

        // Duplicate name fails
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/expense-categories', [
                'nama' => 'Listrik',
            ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['nama']);

        // Invalid due date fails
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/expense-categories', [
                'nama' => 'Air',
                'hari_jatuh_tempo' => 32, // maximum 31
            ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['hari_jatuh_tempo']);
    }

    public function test_manager_and_above_can_update_categories(): void
    {
        $category = ExpenseCategory::create([
            'nama' => 'Listrik',
            'is_recurring' => true,
            'hari_jatuh_tempo' => 15,
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/expense-categories/{$category->uid}", [
                'nama' => 'Tagihan Listrik PLN',
                'hari_jatuh_tempo' => 10,
            ]);

        $response->assertOk()
            ->assertJsonPath('data.nama', 'Tagihan Listrik PLN')
            ->assertJsonPath('data.hari_jatuh_tempo', 10);
    }

    public function test_manager_and_above_can_delete_categories(): void
    {
        $category = ExpenseCategory::create([
            'nama' => 'Listrik',
        ]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/expense-categories/{$category->uid}")
            ->assertOk();

        $this->assertDatabaseMissing('expense_categories', [
            'uid' => $category->uid,
        ]);
    }
}
