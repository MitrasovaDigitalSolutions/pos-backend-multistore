<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnitTest extends TestCase
{
    use RefreshDatabase;

    private $store;
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(UnitSeeder::class);

        $this->store = \App\Models\Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Pusat Konveksi',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Konveksi',
            'username' => 'admin_unit',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');
    }

    public function test_unit_seeder_and_index(): void
    {
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/units?all=true');

        $res->assertStatus(200);
        $this->assertGreaterThanOrEqual(10, count($res->json('data')));

        $kg = collect($res->json('data'))->firstWhere('simbol', 'Kg');
        $this->assertNotNull($kg);
        $this->assertSame('Kilogram', $kg['nama']);
    }

    public function test_unit_crud_lifecycle(): void
    {
        // 1. Create Unit
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/units', [
                'nama' => 'Gulungan Besar',
                'simbol' => 'GB',
                'tipe' => 'lainnya',
                'deskripsi' => 'Satuan roll besar kain',
            ]);

        $createRes->assertStatus(201);
        $unitUid = $createRes->json('data.uid');

        // 2. Update Unit
        $updateRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/units/{$unitUid}", [
                'nama' => 'Gulungan Jumbo',
                'simbol' => 'GB-Jumbo',
                'tipe' => 'lainnya',
            ]);

        $updateRes->assertStatus(200);
        $updateRes->assertJsonPath('data.nama', 'Gulungan Jumbo');

        // 3. Attach to Product
        $prod = Product::create([
            'nama' => 'Kain Despo Jumbo',
            'barcode' => 'BRC-DESPO-01',
            'stok' => 10,
            'harga_beli' => 500000,
            'harga_jual' => 600000,
            'is_raw_material' => true,
            'unit_uid' => $unitUid,
            'satuan' => 'GB-Jumbo',
        ]);

        $this->assertSame($unitUid, $prod->fresh()->unit_uid);
        $this->assertSame('Gulungan Jumbo', $prod->fresh()->unit->nama);

        // 4. Delete blocked if used by product
        $deleteBlockedRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/units/{$unitUid}");

        $deleteBlockedRes->assertStatus(422);

        // 5. Delete success when detached
        $prod->update(['unit_uid' => null]);
        $deleteRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/units/{$unitUid}");

        $deleteRes->assertStatus(200);
        $this->assertDatabaseMissing('units', ['uid' => $unitUid]);
    }
}
