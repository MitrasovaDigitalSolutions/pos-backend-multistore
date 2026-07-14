<?php

namespace App\Observers;

use App\Models\AppSetting;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\CashLedger;
use App\Models\Member;
use App\Models\MemberPayment;

class MemberPaymentObserver
{
    /**
     * Handle the MemberPayment "updating" event. When a payment is voided we must
     * reverse its cash side (compensating CashLedger entry) and restore the member's
     * outstanding debt (AR). The GL AR rows are cleared automatically by
     * LedgerPostingService's isVoided() guard via the GeneralLedgerObserver.
     */
    public function updating(MemberPayment $payment): void
    {
        $oldStatus = $payment->getOriginal('status');
        $newStatus = $payment->status;

        if ($oldStatus !== 'void' && $newStatus === 'void') {
            $registerAccountUid = null;
            $mainAccountUid = null;
            try {
                $registerAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
                $mainAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_MAIN_UID);
            } catch (\Exception $e) {
            }

            $isRegisterAccount = $registerAccountUid && $payment->cash_account_uid === $registerAccountUid;
            $targetAccountUid = $payment->cash_account_uid;

            if ($isRegisterAccount) {
                $originalLedger = CashLedger::where('member_payment_uid', $payment->uid)->first();
                $originalSession = $originalLedger && $originalLedger->cash_drawer_session_uid
                    ? CashDrawerSession::find($originalLedger->cash_drawer_session_uid)
                    : null;

                if ($originalSession && $originalSession->status === 'closed') {
                    // ponytail: a closed drawer cannot be reopened; route the reversal to the main cash account.
                    $targetAccountUid = $mainAccountUid ?? $payment->cash_account_uid;
                } elseif ($originalSession && $originalSession->status === 'open') {
                    CashDrawerMovement::create([
                        'cash_drawer_session_uid' => $originalSession->uid,
                        'type' => 'cash_in',
                        'amount' => $payment->jumlah_bayar,
                        'balance_before' => $originalSession->expected_cash,
                        'balance_after' => $originalSession->expected_cash + $payment->jumlah_bayar,
                        'note' => 'Pembatalan pembayaran hutang member ' . $payment->nomor_pembayaran,
                        'user_uid' => $payment->void_by_uid ?? $payment->user_uid,
                    ]);
                    $originalSession->increment('expected_cash', $payment->jumlah_bayar);
                    $originalSession->increment('cash_in_total', $payment->jumlah_bayar);
                }
            }

            // Compensating cash ledger entry (negative amount to offset the original inflow).
            CashLedger::create([
                'cash_account_uid' => $targetAccountUid,
                'amount' => -$payment->jumlah_bayar,
                'tipe' => 'outflow',
                'kategori' => 'debt_payment_void',
                'member_payment_uid' => $payment->uid,
                'cash_drawer_session_uid' => $isRegisterAccount
                    ? ($originalSession && $originalSession->status === 'open' ? $originalSession->uid : null)
                    : $payment->cash_drawer_session_uid,
            ]);

            // Restore the member's outstanding debt (AR).
            if ($payment->member_uid) {
                Member::where('uid', $payment->member_uid)->increment('hutang', $payment->jumlah_bayar);
            }
        }
    }
}
