<?php

namespace App\Observers;

use App\Models\Asset;
use App\Models\AssetPenyusutan;
use App\Models\CashLedger;
use App\Models\ConsignmentPayment;
use App\Models\Expense;
use App\Models\MemberPayment;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\StoreRemittance;
use App\Models\SupplierPayment;
use App\Services\LedgerPostingService;
use Illuminate\Database\Eloquent\Model;

class GeneralLedgerObserver
{
    public function __construct(private LedgerPostingService $ledger)
    {
    }

    public function created(Model $model): void
    {
        $this->dispatch($model);
    }

    public function updated(Model $model): void
    {
        // ponytail: models with void CashLedger reversal (member_payment → debt_payment_void,
        // supplier_payment → supplier_payment_void) skip re-post on void transition.
        // The CashLedger's own created event handles the reversal GL lines;
        // clearing the originals would lose the audit trail.
        if (($model instanceof Sale || $model instanceof Expense || $model instanceof MemberPayment || $model instanceof SupplierPayment || $model instanceof Asset)
            && $model->getAttribute('status') === 'void'
            && $model->getOriginal('status') !== 'void'
        ) {
            return;
        }

        $this->dispatch($model);
    }

    public function deleted(Model $model): void
    {
        try {
            $this->ledger->clear($this->type($model), $model->uid);
            if ($model instanceof Asset) {
                $this->ledger->clear('asset_sale', $model->uid);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // GL posting must never abort the parent business transaction.
    private function dispatch(Model $model): void
    {
        try {
            $this->ledger->post($model);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function type(Model $model): string
    {
        return match (true) {
            $model instanceof Sale => 'sale',
            $model instanceof Expense => 'expense',
            $model instanceof StockReceiving => 'stock_receiving',
            $model instanceof SupplierPayment => 'supplier_payment',
            $model instanceof ConsignmentPayment => 'consignment_payment',
            $model instanceof MemberPayment => 'member_payment',
            $model instanceof PurchaseReturn => 'purchase_return',
            $model instanceof CashLedger => 'cash_ledger',
            $model instanceof StockMovement => 'stock_movement',
            $model instanceof StoreRemittance => 'store_remittance',
            $model instanceof Asset => 'asset_acquisition',
            $model instanceof AssetPenyusutan => 'asset_penyusutan',
        };
    }
}
