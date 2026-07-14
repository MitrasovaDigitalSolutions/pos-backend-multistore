<?php

namespace App\Observers;

use App\Models\SupplierPayment;
use App\Models\AppSetting;
use App\Models\CashDrawerSession;
use App\Models\CashDrawerMovement;
use App\Models\CashLedger;

class SupplierPaymentObserver
{
    /**
     * Handle the SupplierPayment "created" event.
     */
    public function created(SupplierPayment $payment): void
    {
        if ($payment->status !== 'void') {
            $sessionUid = null;
            $registerAccountUid = null;
            try {
                $registerAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
            } catch (\Exception $e) {}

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
                        'note' => 'Pembayaran supplier ' . $payment->nomor_pembayaran,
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
                'kategori' => 'supplier_payment',
                'supplier_payment_uid' => $payment->uid,
                'stock_receiving_uid' => $payment->stock_receiving_uid,
                'cash_drawer_session_uid' => $sessionUid,
            ]);
        }
        SupplierPayment::recalculateReceivingPayment($payment->stock_receiving_uid);
    }

    /**
     * Handle the SupplierPayment "updating" event.
     */
    public function updating(SupplierPayment $payment): void
    {
        $oldStatus = $payment->getOriginal('status');
        $newStatus = $payment->status;

        if ($oldStatus !== 'void' && $newStatus === 'void') {
            $registerAccountUid = null;
            $mainAccountUid = null;
            try {
                $registerAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
                $mainAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_MAIN_UID);
            } catch (\Exception $e) {}

            $isRegisterAccount = $registerAccountUid && $payment->cash_account_uid === $registerAccountUid;
            $targetAccountUid = $payment->cash_account_uid;

            if ($isRegisterAccount) {
                $originalLedger = CashLedger::where('supplier_payment_uid', $payment->uid)->first();
                $originalSession = $originalLedger && $originalLedger->cash_drawer_session_uid
                    ? CashDrawerSession::find($originalLedger->cash_drawer_session_uid)
                    : null;

                if ($originalSession && $originalSession->status === 'closed') {
                    $targetAccountUid = $mainAccountUid ?? $payment->cash_account_uid;
                } elseif ($originalSession && $originalSession->status === 'open') {
                    CashDrawerMovement::create([
                        'cash_drawer_session_uid' => $originalSession->uid,
                        'type' => 'cash_in',
                        'amount' => $payment->jumlah_bayar,
                        'balance_before' => $originalSession->expected_cash,
                        'balance_after' => $originalSession->expected_cash + $payment->jumlah_bayar,
                        'note' => 'Pembatalan pembayaran supplier ' . $payment->nomor_pembayaran,
                        'user_uid' => $payment->void_by_uid ?? $payment->user_uid,
                    ]);
                    $originalSession->increment('expected_cash', $payment->jumlah_bayar);
                    $originalSession->decrement('cash_out_total', $payment->jumlah_bayar);
                }
            }

            // Insert reversing entry (positive amount to offset the negative outflow)
            CashLedger::create([
                'cash_account_uid' => $targetAccountUid,
                'amount' => $payment->jumlah_bayar,
                'tipe' => 'inflow',
                'kategori' => 'supplier_payment_void',
                'supplier_payment_uid' => $payment->uid,
                'stock_receiving_uid' => $payment->stock_receiving_uid,
            ]);
        } elseif ($newStatus !== 'void') {
            // If not void, update existing ledger entries if amount or account changed
            $ledger = CashLedger::where('supplier_payment_uid', $payment->uid)
                ->where('kategori', 'supplier_payment')
                ->first();

            if ($ledger) {
                $ledger->update([
                    'cash_account_uid' => $payment->cash_account_uid,
                    'amount' => -$payment->jumlah_bayar,
                ]);
            }
        }
    }

    /**
     * Handle the SupplierPayment "updated" event.
     */
    public function updated(SupplierPayment $payment): void
    {
        SupplierPayment::recalculateReceivingPayment($payment->stock_receiving_uid);
    }

    /**
     * Handle the SupplierPayment "deleted" event.
     */
    public function deleted(SupplierPayment $payment): void
    {
        CashLedger::where('supplier_payment_uid', $payment->uid)->delete();
        SupplierPayment::recalculateReceivingPayment($payment->stock_receiving_uid);
    }
}
