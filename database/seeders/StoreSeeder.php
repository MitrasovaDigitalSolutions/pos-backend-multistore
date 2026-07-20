<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

class StoreSeeder extends Seeder
{
    /**
     * Seed one store's scoped data: COA tree, transaction COA mappings,
     * the three cash accounts, and default app settings. Idempotent.
     *
     * Call this whenever a store is created so it gets a working ledger.
     */
    public function seed(Store $store): void
    {
        // Bind the store context so the sub-seeders stamp/query store_uid.
        App::instance(StoreContext::class, new StoreContext($store));

        // ponytail: call run() directly (not $this->call) so this method is
        // reusable outside artisan, e.g. when a new store is created.
        (new ChartOfAccountSeeder())->run();
        (new TransactionCoaMappingSeeder())->run();

        $register = $this->stamp($store, CashAccount::firstOrCreate(
            ['tipe' => 'register'],
            ['nama' => 'Kas Kasir', 'saldo' => 0],
        ));
        $main = $this->stamp($store, CashAccount::firstOrCreate(
            ['tipe' => 'cash'],
            ['nama' => 'Kas Utama', 'saldo' => 0],
        ));
        $bank = $this->stamp($store, CashAccount::firstOrCreate(
            ['tipe' => 'bank'],
            ['nama' => 'Saldo Bank', 'saldo' => 0],
        ));

        AppSetting::setValue(AppSetting::CASH_ACCOUNT_REGISTER_UID, $register->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_REGISTER_UID]);
        AppSetting::setValue(AppSetting::CASH_ACCOUNT_MAIN_UID, $main->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_MAIN_UID]);
        AppSetting::setValue(AppSetting::CASH_ACCOUNT_BANK_UID, $bank->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_BANK_UID]);

        foreach (AppSetting::generalSettings() as $key => $definition) {
            // ponytail: 'default' is the seed value, not a column; strip it
            // from the metadata attributes passed to setValue.
            $meta = collect($definition)->except('default')->all();
            AppSetting::setValue($key, $definition['default'] ?? null, $meta);
        }

        // Override with actual store info so APP_NAME/ADDRESS/PHONE match
        AppSetting::setValue(AppSetting::APP_NAME, $store->nama);
        AppSetting::setValue(AppSetting::APP_ADDRESS, $store->alamat);
        AppSetting::setValue(AppSetting::APP_PHONE, $store->telepon);
    }

    /**
     * Default run: seed every existing store.
     */
    public function run(): void
    {
        foreach (Store::all() as $store) {
            $this->seed($store);
        }
    }

    /**
     * ponytail: WithoutModelEvents disables the BelongsToStore creating stamp
     * during seeding, so stamp store_uid explicitly.
     */
    private function stamp(Store $store, CashAccount $account): CashAccount
    {
        if ($account->store_uid !== $store->uid) {
            $account->store_uid = $store->uid;
            $account->saveQuietly();
        }

        return $account;
    }
}
