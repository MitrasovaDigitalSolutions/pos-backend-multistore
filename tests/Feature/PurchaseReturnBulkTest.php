<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockReceiving;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Database\Seeders\DatabaseSeeder;

class PurchaseReturnBulkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_bulk_purchase_return_creates_and_finalizes_return()
    {
        $manager = User::first();
        if (!$manager) {
            $manager = User::factory()->create();
        }
        $supplier = Supplier::create([
            'store_uid' => $manager->store_uid,
            'nama' => 'Test Supplier',
            'no_telepon' => '08123456789'
        ]);
        
        $product = Product::create([
            'store_uid' => $manager->store_uid,
            'nama' => 'Test Product',
            'tipe' => 'product',
            'stok' => 50,
            'harga_beli' => 1000,
            'harga_jual' => 1500
        ]);

        // Create a completed stock receiving
        $receiving = StockReceiving::create([
            'status' => 'completed',
            'supplier_uid' => $supplier->uid,
            'supplier' => $supplier->nama,
            'status_pembayaran' => 'unpaid',
            'store_uid' => $manager->store_uid,
            'nomor_penerimaan' => 'RCV-TEST-123',
            'tanggal_terima' => now(),
            'user_uid' => $manager->uid
        ]);
        $receiving->items()->create([
            'product_uid' => $product->uid,
            'kuantitas' => 10,
            'harga_beli' => 1000,
        ]);

        $payload = [
            'stock_receiving_uid' => $receiving->uid,
            'supplier_uid' => $supplier->uid,
            'tanggal_retur' => now()->toDateString(),
            'catatan' => 'Test bulk return',
            'items' => [
                [
                    'product_uid' => $product->uid,
                    'kuantitas' => 5,
                    'harga_beli' => 1000,
                    'alasan' => 'Defective',
                ]
            ],
            'resolution_type' => 'credit_note', // Safe option for unpaid
        ];

        $response = $this->actingAs($manager)->postJson('/api/v1/purchase/return/bulk', $payload);

        $response->assertStatus(201)
                 ->assertJsonPath('data.status', 'completed')
                 ->assertJsonPath('data.resolution_type', 'credit_note');

        $this->assertDatabaseHas('purchase_returns', [
            'stock_receiving_uid' => $receiving->uid,
            'status' => 'completed',
        ]);

        // Stock should be reduced
        $this->assertEquals(45, $product->fresh()->stok);
    }
}
