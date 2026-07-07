<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderBulkTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_bulk_create_purchase_order()
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $user = User::factory()->create([
            'username' => 'testmanager'
        ]);
        $user->assignRole('manajer_toko');

        $product1 = Product::create([
            'nama' => 'Product 1',
            'harga_beli' => 5000,
            'harga_jual' => 10000,
        ]);
        
        $product2 = Product::create([
            'nama' => 'Product 2',
            'harga_beli' => 10000,
            'harga_jual' => 20000,
        ]);

        $payload = [
            'tanggal_po' => now()->format('Y-m-d'),
            'supplier_name' => 'Supplier Bulk Test',
            'catatan' => 'Test bulk create PO',
            'items' => [
                [
                    'product_uid' => $product1->uid,
                    'kuantitas' => 10,
                    'harga_estimasi' => 5000,
                ],
                [
                    'product_uid' => $product2->uid,
                    'kuantitas' => 5,
                    'harga_estimasi' => 10000,
                ]
            ]
        ];

        $response = $this->actingAs($user)->postJson('/api/v1/purchase/order/bulk', $payload);

        $response->assertStatus(201)
                 ->assertJsonPath('data.status', 'ordered')
                 ->assertJsonPath('data.nilai_estimasi', 100000)
                 ->assertJsonPath('data.supplier_name', 'Supplier Bulk Test');

        $this->assertDatabaseHas('purchase_orders', [
            'status' => 'ordered',
            'nilai_estimasi' => 100000,
            'supplier_name' => 'Supplier Bulk Test',
        ]);

        $poUid = $response->json('data.uid');

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_uid' => $poUid,
            'product_uid' => $product1->uid,
            'kuantitas' => 10,
            'harga_estimasi' => 5000,
        ]);

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_uid' => $poUid,
            'product_uid' => $product2->uid,
            'kuantitas' => 5,
            'harga_estimasi' => 10000,
        ]);
    }
}
