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

    public function test_update_setting_scopes_to_active_store_when_store_context_enabled(): void
    {
        $storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true, 'is_central' => false]);
        $storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko B', 'is_active' => true, 'is_central' => true]);

        // Row app_name milik store A sudah ada (dari context sebelumnya)
        $rowA = new AppSetting([
            'key' => AppSetting::APP_NAME,
            'value' => 'Nama Toko A',
            'label' => 'Nama Toko',
        ]);
        $rowA->store_uid = $storeA->uid;
        $rowA->save();

        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($storeB));

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/settings/' . AppSetting::APP_NAME, [
                'value' => 'Nama Toko B',
            ])
            ->assertOk()
            ->assertJsonPath('data.value', 'Nama Toko B')
            ->assertJsonPath('data.store_uid', $storeB->uid);

        // Row milik store A tidak berubah
        $this->assertSame('Nama Toko A', AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::APP_NAME)
            ->where('store_uid', $storeA->uid)
            ->value('value'));

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_tax_and_point_settings_are_global_and_normalize_legacy_rows(): void
    {
        $storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true, 'is_central' => false]);
        $storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko B', 'is_active' => true, 'is_central' => true]);

        // Legacy: tiap toko punya row tax_rate_ppn sendiri (dari era per-store)
        foreach ([$storeA, $storeB] as $store) {
            $row = new AppSetting([
                'key' => AppSetting::TAX_RATE_PPN,
                'value' => '11',
                'label' => 'Pajak',
            ]);
            $row->store_uid = $store->uid;
            $row->save();
        }

        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($storeB));

        // GET memicu normalisasi: 1 row global, row per-store lain dihapus
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk();

        $rows = AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::TAX_RATE_PPN)
            ->get();
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->store_uid);

        // Update global dari store context → tidak 403, tersimpan store_uid null
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/settings/' . AppSetting::TAX_RATE_PPN, [
                'value' => '12',
            ])
            ->assertOk()
            ->assertJsonPath('data.store_uid', null)
            ->assertJsonPath('data.value', '12');

        foreach ([AppSetting::POINT_RATE, AppSetting::POINT_SYSTEM_ENABLED] as $key) {
            $this->actingAs($this->adminUser, 'sanctum')
                ->postJson('/api/v1/settings/' . $key, [
                    'value' => $key === AppSetting::POINT_SYSTEM_ENABLED ? 'true' : '5000',
                ])
                ->assertOk()
                ->assertJsonPath('data.store_uid', null);
        }

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_update_store_info_setting_syncs_back_to_store(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Lama', 'alamat' => 'Jl. Lama', 'telepon' => '0811', 'is_active' => true, 'is_central' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->adminUser->stores()->attach($store->uid);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/settings/' . AppSetting::APP_NAME, ['value' => 'Toko Baru'])
            ->assertOk();

        $this->assertSame('Toko Baru', $store->fresh()->nama);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/settings/' . AppSetting::APP_ADDRESS, ['value' => 'Jl. Baru'])
            ->assertOk();
        $this->assertSame('Jl. Baru', $store->fresh()->alamat);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/settings/' . AppSetting::APP_PHONE, ['value' => '0822'])
            ->assertOk();
        $this->assertSame('0822', $store->fresh()->telepon);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_global_setting_normalization_keeps_existing_global_row(): void
    {
        $storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true, 'is_central' => false]);
        $storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko B', 'is_active' => true, 'is_central' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($storeB));

        // Row global sudah ada (store_uid null) + row per-store legacy.
        // Buat via update (bukan create) supaya creating hook BelongsToStore
        // tidak mengisi store_uid dari StoreContext.
        AppSetting::withoutGlobalScope('store')->create([
            'key' => AppSetting::CASH_IN_OUT_ENABLED,
            'value' => 'true',
            'label' => 'Cash In/Out',
        ]);
        AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::CASH_IN_OUT_ENABLED)
            ->update(['store_uid' => null]);
        foreach ([$storeA, $storeB] as $store) {
            $row = new AppSetting([
                'key' => AppSetting::CASH_IN_OUT_ENABLED,
                'value' => 'false',
                'label' => 'Cash In/Out',
            ]);
            $row->store_uid = $store->uid;
            $row->save();
        }

        // GET tidak boleh duplicate key violation; row per-store harus dihapus
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/settings')
            ->assertOk();

        $rows = AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::CASH_IN_OUT_ENABLED)
            ->get();
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->store_uid);
        $this->assertSame('true', $rows->first()->value);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_normalization_dedupes_duplicate_null_global_rows(): void
    {
        // Postgres unique (key, store_uid) tidak mengunci NULL duplikat,
        // jadi bisa ada banyak row store_uid=null untuk key yang sama.
        foreach (['true', 'true', 'false', 'false'] as $i => $value) {
            $row = new AppSetting([
                'key' => AppSetting::CASH_IN_OUT_ENABLED,
                'value' => $value,
                'label' => 'Cash In/Out',
                'updated_at' => now()->addMinutes($i),
            ]);
            // i=0,2 → row global (null); i=1,3 → row per-store uid beda-beda
            $row->store_uid = $i % 2 === 0 ? null : (string) Str::uuid();
            $row->save();
        }

        $deleted = AppSetting::normalizeGlobalKey(AppSetting::CASH_IN_OUT_ENABLED);

        $this->assertSame(3, $deleted);
        $rows = AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::CASH_IN_OUT_ENABLED)
            ->get();
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->store_uid);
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
