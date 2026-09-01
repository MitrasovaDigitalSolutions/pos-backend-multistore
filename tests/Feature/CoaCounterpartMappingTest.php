<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\CoaCounterpartMapping;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CoaCounterpartMappingTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;
    protected User $admin;
    protected User $cashier;
    protected ChartOfAccount $coa1;
    protected ChartOfAccount $coa2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolePermissionSeeder::class,
            ChartOfAccountSeeder::class,
            TransactionCoaMappingSeeder::class,
        ]);

        $this->store = Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Toko Pusat',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_coa',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');

        $this->cashier = User::create([
            'name' => 'Cashier POS',
            'username' => 'cashier_coa',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->cashier->assignRole('kasir');

        $this->coa1 = ChartOfAccount::where('kode', '1-1000')->first();
        $this->coa2 = ChartOfAccount::where('kode', '4-1000')->first();
    }

    private function headers(): array
    {
        return ['X-Store-UID' => $this->store->uid];
    }

    public function test_admin_can_crud_coa_counterpart_mapping(): void
    {
        Sanctum::actingAs($this->admin);

        // 1. Create
        $response = $this->postJson('/api/v1/coa-counterpart-mappings', [
            'coa_uid' => $this->coa1->uid,
            'counterpart_coa_uid' => $this->coa2->uid,
            'keterangan' => 'Penjualan tunai vs Kas',
        ], $this->headers());

        $response->assertStatus(201);
        $uid = $response->json('data.uid');

        $this->assertDatabaseHas('coa_counterpart_mappings', [
            'uid' => $uid,
            'coa_uid' => $this->coa1->uid,
            'counterpart_coa_uid' => $this->coa2->uid,
        ]);

        // 2. List
        $listResponse = $this->getJson('/api/v1/coa-counterpart-mappings', $this->headers());
        $listResponse->assertStatus(200);
        $this->assertCount(1, $listResponse->json('data'));

        // 3. Update
        $coa3 = ChartOfAccount::where('kode', '1-1100')->first();
        $updateResponse = $this->putJson("/api/v1/coa-counterpart-mappings/{$uid}", [
            'coa_uid' => $this->coa1->uid,
            'counterpart_coa_uid' => $coa3->uid,
            'keterangan' => 'Transfer bank',
        ], $this->headers());
        $updateResponse->assertStatus(200);

        $this->assertDatabaseHas('coa_counterpart_mappings', [
            'uid' => $uid,
            'counterpart_coa_uid' => $coa3->uid,
        ]);

        // 4. Delete
        $deleteResponse = $this->deleteJson("/api/v1/coa-counterpart-mappings/{$uid}", [], $this->headers());
        $deleteResponse->assertStatus(200);
        $this->assertDatabaseMissing('coa_counterpart_mappings', ['uid' => $uid]);
    }

    public function test_cashier_cannot_access_coa_counterpart_mappings(): void
    {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/coa-counterpart-mappings', $this->headers())->assertStatus(403);
        $this->postJson('/api/v1/coa-counterpart-mappings', [
            'coa_uid' => $this->coa1->uid,
            'counterpart_coa_uid' => $this->coa2->uid,
        ], $this->headers())->assertStatus(403);
    }
}
