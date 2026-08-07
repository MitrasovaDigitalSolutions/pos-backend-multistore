<?php

namespace App\Services;

use App\Models\CashAccount;
use App\Models\CashDrawerSession;
use App\Models\StockReceiving;
use App\Models\SupplierPayment;
use App\Support\StoreContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ReceivingPaymentService
{
    public function createPayment(array $data, Authenticatable $user, bool $skipStatusGuard = false): SupplierPayment
    {
        $stockReceivingId = $data['receiving_uid'];
        $nominal = $data['jumlah_bayar'] ?? $data['nominal'];
        $cashAccountUid = $data['cash_account_uid'];

        $account = CashAccount::find($cashAccountUid);

        if ($account && $account->tipe === 'register') {
            $hasOpenSession = CashDrawerSession::where('user_uid', $user->uid)
                ->where('status', 'open')
                ->exists();
            if (!$hasOpenSession) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Akun Kas Kasir membutuhkan sesi kasir yang aktif. Buka kasir terlebih dahulu atau pilih akun kas lain.']
                ]);
            }
        }

        $receiving = clone StockReceiving::find($stockReceivingId);
        
        if (!$receiving) {
            throw new NotFoundHttpException('Penerimaan barang tidak ditemukan.');
        }

        if (!$skipStatusGuard && $receiving->status !== 'completed') {
            throw ValidationException::withMessages([
                'status' => ['Tidak dapat melakukan pembayaran pada penerimaan barang yang belum selesai.']
            ]);
        }

        $sisaHutang = $receiving->sisa_hutang;
        
        // When skipping status guard, it's an auto-payment during complete() where sisa_hutang is exactly nilai_faktur
        if ($skipStatusGuard) {
            $sisaHutang = $receiving->nilai_faktur ?? (int) $receiving->items->sum(fn ($i) => $i->kuantitas * $i->harga_beli);
        }

        if ($nominal > $sisaHutang) {
            throw ValidationException::withMessages([
                'jumlah_bayar' => ["Jumlah pembayaran (Rp {$nominal}) melebihi sisa hutang (Rp {$sisaHutang})."]
            ]);
        }

        return DB::transaction(function () use ($stockReceivingId, $nominal, $data, $user, $cashAccountUid) {
            $account = CashAccount::where('uid', $cashAccountUid)->lockForUpdate()->firstOrFail();
            
            if ($account->saldo < $nominal) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Saldo akun kas tidak mencukupi untuk pembayaran ini.']
                ]);
            }

            $nomorTransaksi = $this->generateNomorTransaksi();

            return SupplierPayment::create([
                'store_uid' => StoreContext::uid(),
                'user_uid' => $user->uid,
                'nomor_pembayaran' => $nomorTransaksi,
                'stock_receiving_uid' => $stockReceivingId,
                'jumlah_bayar' => $nominal,
                'metode_pembayaran' => $data['metode_pembayaran'],
                'cash_account_uid' => $cashAccountUid,
                'tanggal_bayar' => $data['tanggal_bayar'],
                'catatan' => $data['catatan'] ?? null,
                'status' => 'completed',
            ]);
        });
    }

    private function generateNomorTransaksi(): string
    {
        do {
            $number = 'TX-PAY-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (SupplierPayment::withoutGlobalScopes()->where('nomor_pembayaran', $number)->exists());

        return $number;
    }
}
