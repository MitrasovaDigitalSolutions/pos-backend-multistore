<?php

use App\Models\ChartOfAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_coa_mappings', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('transaction_type');
            $table->string('slot');
            $table->uuid('chart_of_account_uid');
            $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['transaction_type', 'slot']);
        });

        $this->seedDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_coa_mappings');
    }

    // ponytail: seed the current hardcoded CoA choices so behavior is unchanged until the user remaps.
    private function seedDefaults(): void
    {
        $uidOf = fn (string $kode) => ChartOfAccount::where('kode', $kode)->value('uid');

        $rows = [
            ['sale', 'sale_cash', '1-1000'],
            ['sale', 'sale_card', '1-1100'],
            ['sale', 'sale_receivable', '1-1200'],
            ['sale', 'sale_revenue', '4-1000'],
            ['sale', 'sale_residual', '4-1200'],
            ['sale', 'sale_cogs', '5-1800'],
            ['sale', 'sale_inventory', '1-1300'],
            ['stock_receiving', 'receiving_inventory', '1-1300'],
            ['stock_receiving', 'receiving_ap', '2-1000'],
            ['supplier_payment', 'payment_ap', '2-1000'],
            ['supplier_payment', 'payment_cash', '1-1000'],
            ['supplier_payment', 'payment_bank', '1-1100'],
            ['expense', 'expense_account', '5-1000'],
            ['expense', 'expense_cash', '1-1000'],
            ['expense', 'expense_bank', '1-1100'],
            ['member_payment', 'memberpayment_receivable', '1-1200'],
            ['purchase_return', 'return_ap', '2-1000'],
            ['purchase_return', 'return_inventory', '1-1300'],
            ['cash_ledger', 'cashledger_cash', '1-1000'],
            ['cash_ledger', 'cashledger_bank', '1-1100'],
        ];

        $now = now();
        $insert = [];
        foreach ($rows as [$type, $slot, $kode]) {
            $coaUid = $uidOf($kode);
            if (!$coaUid) {
                continue;
            }
            $insert[] = [
                'uid' => (string) Str::uuid(),
                'transaction_type' => $type,
                'slot' => $slot,
                'chart_of_account_uid' => $coaUid,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (!empty($insert)) {
            DB::table('transaction_coa_mappings')->insert($insert);
        }
    }
};
