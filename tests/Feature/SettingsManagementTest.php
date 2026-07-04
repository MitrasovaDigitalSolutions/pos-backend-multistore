<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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
}
