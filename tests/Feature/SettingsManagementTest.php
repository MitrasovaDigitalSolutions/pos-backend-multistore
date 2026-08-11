<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class SettingsManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $cashierUser;
    protected CashAccount $registerAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->registerAccount = CashAccount::create([
            'nama' => 'Kas Kasir',
            'tipe' => 'register',
            'saldo' => 0,
        ]);

        $mainAccount = CashAccount::create([
            'nama' => 'Kas Utama',
            'tipe' => 'cash',
            'saldo' => 0,
        ]);

        $bankAccount = CashAccount::create([
            'nama' => 'Saldo Bank',
            'tipe' => 'bank',
            'saldo' => 0,
        ]);

        AppSetting::setValue(AppSetting::CASH_ACCOUNT_REGISTER_UID, $this->registerAccount->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_REGISTER_UID]);
        AppSetting::setValue(AppSetting::CASH_ACCOUNT_MAIN_UID, $mainAccount->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_MAIN_UID]);
        AppSetting::setValue(AppSetting::CASH_ACCOUNT_BANK_UID, $bankAccount->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_BANK_UID]);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'username' => 'admin_user',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_user',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_admin_can_list_system_settings(): void
    {
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonFragment(['key' => AppSetting::CASH_ACCOUNT_REGISTER_UID])
            ->assertJsonFragment(['key' => AppSetting::CASH_ACCOUNT_MAIN_UID])
            ->assertJsonFragment(['key' => AppSetting::CASH_ACCOUNT_BANK_UID]);
    }

    public function test_admin_can_update_system_setting(): void
    {
        $newRegisterAccount = CashAccount::create([
            'nama' => 'Kas Register Baru',
            'tipe' => 'register',
            'saldo' => 0,
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson('/api/v1/settings/' . AppSetting::CASH_ACCOUNT_REGISTER_UID, [
                'value' => $newRegisterAccount->uid,
            ])
            ->assertOk()
            ->assertJsonPath('data.key', AppSetting::CASH_ACCOUNT_REGISTER_UID)
            ->assertJsonPath('data.value', $newRegisterAccount->uid);

        $this->assertSame($newRegisterAccount->uid, AppSetting::getValue(AppSetting::CASH_ACCOUNT_REGISTER_UID));
    }

    public function test_non_admin_cannot_access_settings(): void
    {
        // Kasir boleh fetch settings general
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonFragment(['key' => AppSetting::APP_NAME])
            ->assertJsonMissing(['key' => AppSetting::CASH_ACCOUNT_REGISTER_UID]);

        // Kasir ditolak saat get key sensitif (cash_accounts)
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/settings/' . AppSetting::CASH_ACCOUNT_REGISTER_UID)
            ->assertStatus(403);

        // Kasir diperbolehkan melihat general key individu
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/settings/' . AppSetting::APP_NAME)
            ->assertOk();
    }

    public function test_global_setting_legacy_row_is_normalized_and_not_duplicated(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true, 'is_central' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->adminUser->stores()->attach($store->uid);

        // Simulasi row global yang terlanjur tersimpan dengan store_uid terisi
        // (dulu dibuat oleh creating hook BelongsToStore saat firstOrCreate).
        AppSetting::withoutGlobalScope('store')->create([
            'key' => AppSetting::BRANCH_CAN_CREATE_PRODUCT,
            'store_uid' => $store->uid,
            'label' => 'Pembuatan Barang di Toko Cabang',
            'description' => 'desc',
            'group_name' => 'general',
            'value_type' => 'string',
            'value' => 'true',
        ]);

        // Panggilan ganda (auto-seed di index) tidak boleh duplicate key violation.
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonFragment(['key' => AppSetting::BRANCH_CAN_CREATE_PRODUCT]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk();

        // Harusnya tersisa 1 row global (store_uid null).
        $rows = AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::BRANCH_CAN_CREATE_PRODUCT)
            ->get();
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->store_uid);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_update_global_setting_when_store_context_enabled(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true, 'is_central' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->adminUser->stores()->attach($store->uid);

        $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson('/api/v1/settings/' . AppSetting::BRANCH_CAN_CREATE_PRODUCT, [
                'value' => 'false',
            ])
            ->assertOk()
            ->assertJsonPath('data.value', 'false');

        $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson('/api/v1/settings/' . AppSetting::BRANCH_CAN_CREATE_PRODUCT, [
                'value' => 'true',
            ])
            ->assertOk()
            ->assertJsonPath('data.value', 'true');

        $rows = AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::BRANCH_CAN_CREATE_PRODUCT)
            ->get();
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->store_uid);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }
}
