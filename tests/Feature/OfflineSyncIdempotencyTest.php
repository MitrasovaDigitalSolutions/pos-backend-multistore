<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\Member;
use App\Models\MemberPayment;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSyncIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashierUser;
    protected User $managerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 10000000]);

        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->cashierUser->assignRole('kasir');

        $this->managerUser = User::create([
            'name' => 'Manager User',
            'username' => 'manager_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->managerUser->assignRole('manajer_toko');
    }

    public function test_pay_debt_retry_with_same_uid_is_idempotent(): void
    {
        $member = Member::create([
            'kode' => 'MBR000001',
            'nama' => 'Budi',
            'status' => 'active',
            'hutang' => 50000,
        ]);

        $payload = [
            'uid' => (string) Str::uuid(),
            'amount' => 20000,
            'metode_pembayaran' => 'cash',
            'cash_received' => 20000,
        ];

        $first = $this->actingAs($this->cashierUser, 'sanctum')
            ->patchJson("/api/v1/members/pay-debt/{$member->uid}", $payload);

        $first->assertOk()->assertJsonPath('data.member.hutang', 30000);

        // Retry dengan uid yang sama (simulasi response hilang saat offline sync).
        $retry = $this->actingAs($this->cashierUser, 'sanctum')
            ->patchJson("/api/v1/members/pay-debt/{$member->uid}", $payload);

        $retry->assertOk()->assertJsonPath('data.member.hutang', 30000);

        $this->assertSame(1, MemberPayment::count());
        $this->assertSame(30000, (int) $member->fresh()->hutang);
    }

    public function test_cash_in_retry_with_same_uid_is_idempotent(): void
    {
        $open = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', ['opening_balance' => 100000]);
        $open->assertCreated();
        $sessionId = $open->json('data.uid');

        $payload = ['uid' => (string) Str::uuid(), 'amount' => 20000, 'note' => 'Tambahan'];

        $first = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-in", $payload);
        $first->assertOk()->assertJsonPath('data.expected_cash', 120000);

        $retry = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-in", $payload);
        $retry->assertOk()->assertJsonPath('data.expected_cash', 120000);

        $this->assertSame(2, CashDrawerMovement::count()); // opening + cash_in
        $this->assertSame(120000, (int) CashDrawerSession::find($sessionId)->expected_cash);
    }

    public function test_products_index_updated_after_uses_gte_boundary(): void
    {
        Product::create([
            'nama' => 'Lama', 'barcode' => 'L1', 'stok' => 5, 'harga' => 1000,
            'status' => 'active', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        Product::create([
            'nama' => 'Baru', 'barcode' => 'B1', 'stok' => 5, 'harga' => 1000,
            'status' => 'active', 'updated_at' => '2026-02-01 00:00:00',
        ]);

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/products?updated_after=2026-01-01 00:00:00&per_page=100');

        $response->assertOk();
        $names = collect($response->json('data'))->pluck('nama');
        $this->assertTrue($names->contains('Lama'), 'item dengan timestamp sama dengan watermark harus ikut (>=)');
        $this->assertTrue($names->contains('Baru'));
    }

    public function test_members_index_updated_after_uses_gte_boundary(): void
    {
        Member::create([
            'kode' => 'MBR000001', 'nama' => 'Lama', 'status' => 'active',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        Member::create([
            'kode' => 'MBR000002', 'nama' => 'Baru', 'status' => 'active',
            'updated_at' => '2026-02-01 00:00:00',
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/members?updated_after=2026-01-01 00:00:00&per_page=100');

        $response->assertOk();
        $names = collect($response->json('data'))->pluck('nama');
        $this->assertTrue($names->contains('Lama'));
        $this->assertTrue($names->contains('Baru'));
    }
}