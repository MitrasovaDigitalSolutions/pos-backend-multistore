<?php

namespace App\Observers;

use App\Models\AppSetting;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\CashLedger;
use App\Models\ConsignmentPayment;

class ConsignmentPaymentObserver
{
    /**
     * Handle the ConsignmentPayment "created" event.
     * Void payment sengaja DIBLOKIR di service, jadi observer hanya mencatat
     * CashLedger + CashDrawerMovement untuk payment yang baru dibuat.
     */
    public function created(ConsignmentPayment $payment): void
    {
        // Pembayaran 0 (pelunasan tanpa bayar) tidak menyentuh kas/ledger.
        if ($payment->status === 'void' || (float) $payment->jumlah_bayar <= 0) {
            return;
        }

        $sessionUid = null;
        $registerAccountUid = null;
        try {
            $registerAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
        } catch (\Exception $e) {
        }

        $isRegisterAccount = $registerAccountUid && $payment->cash_account_uid === $registerAccountUid;

        if ($isRegisterAccount) {
            $activeSession = CashDrawerSession::where('user_uid', $payment->user_uid)
                ->where('status', 'open')
                ->first();

            if ($activeSession) {
                $sessionUid = $activeSession->uid;
                CashDrawerMovement::create([
                    'cash_drawer_session_uid' => $activeSession->uid,
                    'type' => 'cash_out',
                    'amount' => $payment->jumlah_bayar,
                    'balance_before' => $activeSession->expected_cash,
                    'balance_after' => $activeSession->expected_cash - $payment->jumlah_bayar,
                    'note' => 'Pembayaran konsinyasi '.$payment->nomor_pembayaran,
                    'user_uid' => $payment->user_uid,
                ]);
                $activeSession->decrement('expected_cash', $payment->jumlah_bayar);
                $activeSession->increment('cash_out_total', $payment->jumlah_bayar);
            }
        }

        CashLedger::create([
            'cash_account_uid' => $payment->cash_account_uid,
            'amount' => -$payment->jumlah_bayar,
            'tipe' => 'outflow',
            'kategori' => 'consignment_payment',
            'consignment_payment_uid' => $payment->uid,
            'cash_drawer_session_uid' => $sessionUid,
        ]);
    }
}
