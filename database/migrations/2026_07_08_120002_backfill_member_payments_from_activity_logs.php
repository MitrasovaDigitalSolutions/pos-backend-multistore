<?php

use App\Models\MemberPayment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Migrate existing debt payments from activity_logs → member_payments
        $logs = DB::table('activity_logs')
            ->where('action', 'member_debt_payment')
            ->orderBy('created_at')
            ->get();

        foreach ($logs as $log) {
            $props = json_decode($log->properties, true);
            if (!$props) {
                continue;
            }

            // Find matching cash_ledger entry by timestamp + amount
            $ledger = DB::table('cash_ledger')
                ->where('kategori', 'debt_payment')
                ->where('amount', $props['amount'])
                ->where('created_at', $log->created_at)
                ->first();

            $memberUid = $props['member_id'] ?? $log->model_uid;
            $metode = $props['payment_method'] ?? 'cash';

            // Determine cash_account_uid from ledger or fallback
            $cashAccountUid = $ledger->cash_account_uid ?? null;
            if (!$cashAccountUid) {
                // Fallback: register for cash, bank for card
                if ($metode === 'card') {
                    $cashAccountUid = DB::table('cash_accounts')->where('tipe', 'bank')->value('uid');
                } else {
                    $cashAccountUid = DB::table('cash_accounts')->where('tipe', 'register')->value('uid');
                }
            }

            $nomor = 'TRX-DEBT-' . date('Ymd', strtotime($log->created_at)) . '-' . strtoupper(substr(md5($log->uid), 0, 4));

            $paymentUid = (string) \Illuminate\Support\Str::uuid();

            DB::table('member_payments')->insert([
                'uid' => $paymentUid,
                'member_uid' => $memberUid,
                'user_uid' => $log->user_uid,
                'cash_account_uid' => $cashAccountUid,
                'cash_drawer_session_uid' => $props['cash_drawer_session_uid'] ?? ($ledger->cash_drawer_session_uid ?? null),
                'cash_drawer_movement_uid' => $ledger->cash_drawer_movement_uid ?? null,
                'nomor_pembayaran' => $nomor,
                'jumlah_bayar' => $props['amount'],
                'metode_pembayaran' => $metode,
                'cash_received' => $props['cash_received'] ?? null,
                'kembalian' => $props['kembalian'] ?? null,
                'jenis_kartu' => $props['jenis_kartu'] ?? null,
                'nomor_kartu_akhir' => $props['nomor_kartu_akhir'] ?? null,
                'referensi_edc' => $props['referensi_edc'] ?? null,
                'hutang_sebelum' => $props['hutang_sebelum'] ?? 0,
                'hutang_sesudah' => $props['hutang_sesudah'] ?? 0,
                'tanggal_bayar' => date('Y-m-d', strtotime($log->created_at)),
                'catatan' => $props['catatan'] ?? null,
                'status' => 'completed',
                'created_at' => $log->created_at,
                'updated_at' => $log->created_at,
            ]);

            // Link the cash_ledger entry to this member_payment
            if ($ledger) {
                DB::table('cash_ledger')
                    ->where('uid', $ledger->uid)
                    ->update(['member_payment_uid' => $paymentUid]);
            }
        }
    }

    public function down(): void
    {
        DB::table('cash_ledger')->whereNotNull('member_payment_uid')->update(['member_payment_uid' => null]);
        DB::table('member_payments')->truncate();
    }
};
