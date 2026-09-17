<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\Store;
use App\Models\TransactionCoaMapping;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CoaDeleteReassignedTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);

        $this->store = Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Toko Pusat Coa Test',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin Test',
            'username' => 'admin_coa_test',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');
    }

    public function test_delete_account_blocked_if_still_mapped(): void
    {
        $coaA = ChartOfAccount::create([
            'kode' => '5-9901',
            'nama' => 'Beban Lama Terpetakan',
            'tipe' => 'expense',
            'saldo_normal' => 'debit',
        ]);

        $mapping = TransactionCoaMapping::create([
            'transaction_type' => 'expense',
            'slot' => 'test_slot_1',
            'chart_of_account_uid' => $coaA->uid,
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/chart-of-accounts/{$coaA->uid}");

        $res->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'Akun tidak dapat dihapus karena masih digunakan sebagai pemetaan transaksi / kategori aktif. Ubah pemetaan ke akun lain terlebih dahulu.'
            ]);
    }

    public function test_delete_account_success_after_mapping_reassigned(): void
    {
        $coaA = ChartOfAccount::create([
            'kode' => '5-9902',
            'nama' => 'Beban Lama Siap Hapus',
            'tipe' => 'expense',
            'saldo_normal' => 'debit',
        ]);

        $coaB = ChartOfAccount::create([
            'kode' => '5-9903',
            'nama' => 'Beban Baru Pengganti',
            'tipe' => 'expense',
            'saldo_normal' => 'debit',
        ]);

        $mapping = TransactionCoaMapping::create([
            'transaction_type' => 'expense',
            'slot' => 'test_slot_2',
            'chart_of_account_uid' => $coaA->uid,
        ]);

        // Catat transaksi historis di GL yang mereferensikan akun lama & mapping
        $gl = GeneralLedger::create([
            'store_uid' => $this->store->uid,
            'chart_of_account_uid' => $coaA->uid,
            'transaction_coa_mapping_uid' => $mapping->uid,
            'transaction_date' => now()->toDateString(),
            'debit' => 50000,
            'credit' => 0,
            'reference_type' => 'expense',
            'description' => 'Test historical expense',
        ]);

        // Ubah mapping ke Akun Baru (COA B)
        $mapping->update(['chart_of_account_uid' => $coaB->uid]);

        // Hapus akun lama (COA A)
        $res = $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/chart-of-accounts/{$coaA->uid}");

        $res->assertOk()
            ->assertJson(['message' => 'Akun berhasil dihapus.']);

        // Pastikan akun lama terhapus dari tabel chart_of_accounts
        $this->assertDatabaseMissing('chart_of_accounts', ['uid' => $coaA->uid]);

        // Pastikan baris GL historis otomatis dialihkan ke Akun Baru (COA B)
        $gl->refresh();
        $this->assertEquals($coaB->uid, $gl->chart_of_account_uid);
    }
}
