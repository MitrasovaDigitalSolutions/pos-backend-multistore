<?php

namespace Tests\Feature;

use App\Models\BomComponentType;
use App\Models\Product;
use App\Models\ProductBom;
use App\Models\User;
use Database\Seeders\BomComponentTypeSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class BomComponentTypeTest extends TestCase
{
    use RefreshDatabase;

    private $store;
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(BomComponentTypeSeeder::class);

        $this->store = \App\Models\Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Pusat Konveksi',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Konveksi',
            'username' => 'admin_bom_type',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');
    }

    public function test_bom_component_types_seeder_and_index(): void
    {
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/bom-component-types?all=true');

        $res->assertStatus(200);
        $this->assertGreaterThanOrEqual(10, count($res->json('data')));

        $kain = collect($res->json('data'))->firstWhere('kode', 'kain_utama');
        $this->assertNotNull($kain);
        $this->assertTrue((bool) $kain['is_main_driver']);
        $this->assertSame('konveksi', $kain['kategori_bisnis']);
    }

    public function test_bom_component_type_crud_lifecycle(): void
    {
        // 1. Create Type for Bakery
        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/bom-component-types', [
                'kode' => 'ragi_pengembang',
                'nama' => 'Ragi & Pengembang Roti',
                'kategori_bisnis' => 'fnb',
                'is_main_driver' => false,
                'deskripsi' => 'Bahan pengembang adonan',
            ]);

        $createRes->assertStatus(201);
        $typeUid = $createRes->json('data.uid');

        // 2. Update Type
        $updateRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/bom-component-types/{$typeUid}", [
                'nama' => 'Ragi Instan & Pengembang',
            ]);

        $updateRes->assertStatus(200);
        $updateRes->assertJsonPath('data.nama', 'Ragi Instan & Pengembang');

        // 3. Attach to Product BOM
        $flour = Product::create([
            'nama' => 'Tepung Terigu Cakra',
            'barcode' => 'BRC-TEPUNG-01',
            'stok' => 100,
            'harga_beli' => 12000,
            'harga_jual' => 15000,
            'is_raw_material' => true,
        ]);

        $roti = Product::create([
            'nama' => 'Roti Tawar Gandum',
            'barcode' => 'BRC-ROTI-01',
            'stok' => 0,
            'harga_beli' => 15000,
            'harga_jual' => 25000,
            'is_raw_material' => false,
        ]);

        $bom = ProductBom::create([
            'product_uid' => $roti->uid,
            'material_product_uid' => $flour->uid,
            'component_type_uid' => $typeUid,
            'kuantitas_standar' => 0.05,
            'tipe_komponen' => 'ragi_pengembang',
        ]);

        $this->assertSame($typeUid, $bom->fresh()->component_type_uid);
        $this->assertSame('Ragi Instan & Pengembang', $bom->fresh()->componentType->nama);

        // 4. Delete blocked if used in BOM
        $deleteBlockedRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/bom-component-types/{$typeUid}");

        $deleteBlockedRes->assertStatus(422);

        // 5. Delete success when detached
        $bom->delete();
        $deleteRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/bom-component-types/{$typeUid}");

        $deleteRes->assertStatus(200);
        $this->assertDatabaseMissing('bom_component_types', ['uid' => $typeUid]);
    }
}
