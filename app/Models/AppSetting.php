<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\StoreContext;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use RuntimeException;

class AppSetting extends Model
{
    use BelongsToStore;
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    // Cash Accounts Constants
    public const CASH_ACCOUNT_REGISTER_UID = 'cash_account_register_uid';
    public const CASH_ACCOUNT_MAIN_UID = 'cash_account_main_uid';
    public const CASH_ACCOUNT_BANK_UID = 'cash_account_bank_uid';

    // General App Settings Constants
    public const APP_NAME = 'app_name';
    public const APP_ADDRESS = 'app_address';
    public const APP_PHONE = 'app_phone';
    public const APP_LOGO_URL = 'app_logo_url';
    public const TAX_RATE_PPN = 'tax_rate_ppn';
    public const POINT_RATE = 'point_rate';
    public const POINT_SYSTEM_ENABLED = 'point_system_enabled';
    public const PRINTER_ID = 'printer_id';
    public const HPP_ADJUSTMENT_METHOD = 'hpp_adjustment_method';
    public const BRANCH_CAN_CREATE_PRODUCT = 'branch_can_create_product';
    public const BRANCH_CAN_EDIT_PRODUCT_PRICE = 'branch_can_edit_product_price';
    public const BRANCH_CAN_EDIT_MASTER_DATA = 'branch_can_edit_master_data';
    public const BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT = 'branch_can_manual_stock_adjustment';
    public const BRANCH_CAN_STOCK_OPNAME = 'branch_can_stock_opname';
    public const BRANCH_CAN_DIRECT_PURCHASE = 'branch_can_direct_purchase';
    public const BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH = 'branch_can_transfer_to_other_branch';
    public const BRANCH_CAN_APPLY_MANUAL_DISCOUNT = 'branch_can_apply_manual_discount';
    public const CASH_IN_OUT_ENABLED = 'cash_in_out_enabled';
    public const CONSIGNMENT_COMMISSION_MODE = 'consignment_commission_mode';
    public const PRICING_DEFAULT_MARGIN_MODE = 'pricing_default_margin_mode';
    public const PRICING_MIN_CHANGE_THRESHOLD = 'pricing_min_change_threshold';
    public const PRICING_DEFAULT_ROUNDING_STEP = 'pricing_default_rounding_step';
    public const PRICING_LOOKBACK_DAYS = 'pricing_lookback_days';

    /**
     * Key yang berlaku untuk semua toko (store_uid = null),
     * dipakai bersama oleh SettingController (seed, normalisasi, update).
     */
    public static function globalSettingKeys(): array
    {
        return [
            self::BRANCH_CAN_CREATE_PRODUCT,
            self::BRANCH_CAN_EDIT_PRODUCT_PRICE,
            self::BRANCH_CAN_EDIT_MASTER_DATA,
            self::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT,
            self::BRANCH_CAN_STOCK_OPNAME,
            self::BRANCH_CAN_DIRECT_PURCHASE,
            self::BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH,
            self::BRANCH_CAN_APPLY_MANUAL_DISCOUNT,
            self::CASH_IN_OUT_ENABLED,
            self::CONSIGNMENT_COMMISSION_MODE,
            self::TAX_RATE_PPN,
            self::POINT_RATE,
            self::POINT_SYSTEM_ENABLED,
            self::HPP_ADJUSTMENT_METHOD,
            self::PRICING_DEFAULT_MARGIN_MODE,
            self::PRICING_MIN_CHANGE_THRESHOLD,
            self::PRICING_DEFAULT_ROUNDING_STEP,
            self::PRICING_LOOKBACK_DAYS,
        ];
    }

    protected $fillable = [
        'key',
        'value',
        'label',
        'description',
        'group_name',
        'value_type',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'string',
        ];
    }

    public static function cashAccountSettings(): array
    {
        return [
            self::CASH_ACCOUNT_REGISTER_UID => [
                'label' => 'Kas Kasir',
                'description' => 'Akun kas yang dipakai untuk transaksi penjualan tunai dan split.',
                'group_name' => 'cash_accounts',
            ],
            self::CASH_ACCOUNT_MAIN_UID => [
                'label' => 'Kas Utama',
                'description' => 'Akun kas utama untuk penampungan saldo internal.',
                'group_name' => 'cash_accounts',
            ],
            self::CASH_ACCOUNT_BANK_UID => [
                'label' => 'Saldo Bank',
                'description' => 'Akun bank untuk dana yang sudah dipindahkan dari kas fisik.',
                'group_name' => 'cash_accounts',
            ],
        ];
    }

    public static function generalSettings(): array
    {
        return [
            self::APP_NAME => [
                'label' => 'Nama Toko',
                'description' => 'Nama aplikasi atau toko yang akan ditampilkan di struk dan aplikasi.',
                'group_name' => 'general',
                'default' => 'Mitrasova POS',
            ],
            self::APP_ADDRESS => [
                'label' => 'Alamat Toko',
                'description' => 'Alamat lengkap toko untuk dicetak di struk.',
                'group_name' => 'general',
                'default' => 'Jl. Raya Indah No. 45, Jakarta Selatan',
            ],
            self::APP_PHONE => [
                'label' => 'Nomor Telepon Toko',
                'description' => 'Nomor kontak toko untuk dicetak di struk.',
                'group_name' => 'general',
                'default' => '0812-3456-7890',
            ],
            self::APP_LOGO_URL => [
                'label' => 'Logo Toko (URL)',
                'description' => 'Tautan gambar logo toko.',
                'group_name' => 'general',
                'default' => '',
            ],
            self::TAX_RATE_PPN => [
                'label' => 'Pajak (PPN %)',
                'description' => 'Persentase pajak default yang dikenakan pada penjualan.',
                'group_name' => 'general',
                'default' => '11',
            ],
            self::POINT_RATE => [
                'label' => 'Point Rate (Rp per Poin)',
                'description' => 'Berapa Rupiah transaksi yang dibutuhkan untuk mendapatkan 1 poin.',
                'group_name' => 'general',
                'default' => '10000',
            ],
            self::POINT_SYSTEM_ENABLED => [
                'label' => 'Sistem Poin Aktif',
                'description' => 'Apakah sistem poin untuk member diaktifkan (true/false).',
                'group_name' => 'general',
                'default' => 'false',
            ],
            self::PRINTER_ID => [
                'label' => 'ID Printer Struk',
                'description' => 'ID Printer thermal default yang digunakan untuk mencetak struk.',
                'group_name' => 'general',
                'default' => '',
            ],
            self::HPP_ADJUSTMENT_METHOD => [
                'label' => 'Metode Penyesuaian HPP',
                'description' => 'Basis harga beli untuk saran harga jual saat penerimaan barang: latest (harga faktur) atau average (harga rata-rata tertimbang).',
                'group_name' => 'general',
                'default' => 'latest',
            ],
            self::BRANCH_CAN_CREATE_PRODUCT => [
                'label' => 'Pembuatan Barang di Cabang',
                'description' => 'Apakah cabang diizinkan membuat master produk baru (true/false). Toko pusat selalu diizinkan.',
                'group_name' => 'branch_policy',
                'default' => 'false',
            ],
            self::BRANCH_CAN_EDIT_PRODUCT_PRICE => [
                'label' => 'Ubah Harga Jual di Cabang',
                'description' => 'Apakah cabang diizinkan mengubah harga jual produk (true/false). Jika false, harga paten dari pusat.',
                'group_name' => 'branch_policy',
                'default' => 'false',
            ],
            self::BRANCH_CAN_EDIT_MASTER_DATA => [
                'label' => 'Ubah Data Master di Cabang',
                'description' => 'Apakah cabang diizinkan mengubah nama, barcode, satuan, atau kategori produk (true/false).',
                'group_name' => 'branch_policy',
                'default' => 'true',
            ],
            self::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT => [
                'label' => 'Penyesuaian Stok Manual di Cabang',
                'description' => 'Apakah cabang diizinkan melakukan penyesuaian stok manual bebas (true/false).',
                'group_name' => 'branch_policy',
                'default' => 'false',
            ],
            self::BRANCH_CAN_STOCK_OPNAME => [
                'label' => 'Stok Opname Mandiri di Cabang',
                'description' => 'Apakah cabang diizinkan membuka sesi stok opname mandiri (true/false).',
                'group_name' => 'branch_policy',
                'default' => 'true',
            ],
            self::BRANCH_CAN_DIRECT_PURCHASE => [
                'label' => 'Pembelian Langsung ke Supplier Luar',
                'description' => 'Apakah cabang diizinkan membuat PO / penerimaan barang langsung dari supplier luar (true/false).',
                'group_name' => 'branch_policy',
                'default' => 'false',
            ],
            self::BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH => [
                'label' => 'Transfer Antar-Cabang Langsung',
                'description' => 'Apakah cabang diizinkan mentransfer stok langsung ke cabang lain tanpa via pusat (true/false).',
                'group_name' => 'branch_policy',
                'default' => 'true',
            ],
            self::BRANCH_CAN_APPLY_MANUAL_DISCOUNT => [
                'label' => 'Diskon Manual Kasir di Cabang',
                'description' => 'Apakah kasir cabang diizinkan memberikan diskon manual saat checkout (true/false).',
                'group_name' => 'branch_policy',
                'default' => 'false',
            ],
            self::CASH_IN_OUT_ENABLED => [
                'label' => 'Cash In / Cash Out di Kasir',
                'description' => 'Apakah kasir dapat mencatat cash in / cash out pada sesi laci kas (true/false).',
                'group_name' => 'general',
                'default' => 'true',
            ],
            self::CONSIGNMENT_COMMISSION_MODE => [
                'label' => 'Perlakuan Komisi Konsinyasi Cabang',
                'description' => 'Mode perhitungan komisi cabang: cut_revenue (potong dari pendapatan/wajib setor, banderol konsumen tetap) atau markup_price (naikkan harga jual di cabang).',
                'group_name' => 'general',
                'default' => 'cut_revenue',
            ],
            self::PRICING_DEFAULT_MARGIN_MODE => [
                'label' => 'Mode Acuan Margin Rekomendasi Harga',
                'description' => 'preserve_net_margin (jaga net margin aktual di atas Full Cost) atau apply_master_margin (pakai margin master di atas Full Cost).',
                'group_name' => 'general',
                'default' => 'preserve_net_margin',
            ],
            self::PRICING_MIN_CHANGE_THRESHOLD => [
                'label' => 'Threshold Stabil Perubahan Harga (Rp)',
                'description' => 'Selisih perubahan harga minimal agar status tidak ditandai STABIL (mencegah harga jual berubah terlalu sering untuk selisih kecil).',
                'group_name' => 'general',
                'default' => '1000',
            ],
            self::PRICING_DEFAULT_ROUNDING_STEP => [
                'label' => 'Pembulatan Rekomendasi Harga (Rp)',
                'description' => 'Kelipatan pembulatan simetris rekomendasi harga jual: 1, 100, 500, atau 1000.',
                'group_name' => 'general',
                'default' => '500',
            ],
            self::PRICING_LOOKBACK_DAYS => [
                'label' => 'Rentang Hari Evaluasi Biaya Harga',
                'description' => 'Jumlah hari rolling window evaluasi biaya batch & bulanan untuk kalkulasi rekomendasi harga (default 30 hari).',
                'group_name' => 'general',
                'default' => '30',
            ],
        ];
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $scoped = static::query()->where('key', $key)->value('value');
        if ($scoped !== null) {
            return $scoped;
        }

        if (in_array($key, self::globalSettingKeys(), true)) {
            $global = static::withoutGlobalScope('store')
                ->where('key', $key)
                ->orderByRaw('store_uid IS NULL DESC')
                ->value('value');

            if ($global !== null) {
                return $global;
            }
        }

        return $default;
    }

    /**
     * Cek apakah aksi diizinkan untuk toko aktif.
     * Toko pusat selalu diizinkan (return true).
     * Jika toko cabang, cek nilai setting global (true/false).
     */
    public static function isBranchActionAllowed(string $key, bool $default = true): bool
    {
        if (! StoreContext::enabled()) {
            return true;
        }

        $store = StoreContext::current();
        if (! $store || $store->is_central) {
            return true;
        }

        $val = static::withoutGlobalScope('store')->where('key', $key)->value('value');
        if ($val === null) {
            return $default;
        }

        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Normalisasi row setting global: sisakan TEPAT 1 row (store_uid = null) per key,
     * hapus semua row lain — baik yang per-store (store_uid terisi) maupun duplikat
     * global (store_uid null; unique constraint Postgres tidak mengunci NULL duplikat).
     * Row yang dipertahankan: row global yang paling baru di-update, atau row
     * per-store terbaru yang dinull-kan. Return jumlah row yang dihapus.
     */
    public static function normalizeGlobalKey(string $key): int
    {
        $rows = static::withoutGlobalScope('store')
            ->where('key', $key)
            ->orderByRaw('store_uid IS NULL DESC')
            ->orderByDesc('updated_at')
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $keep = $rows->shift();
        if ($keep->store_uid !== null) {
            static::withoutGlobalScope('store')
                ->where('uid', $keep->uid)
                ->update(['store_uid' => null]);
        }

        return static::withoutGlobalScope('store')
            ->where('key', $key)
            ->where('uid', '!=', $keep->uid)
            ->delete();
    }

    public static function setValue(string $key, ?string $value, array $attributes = []): self
    {
        $storeUid = App::bound(StoreContext::class) && StoreContext::enabled() ? App::make(StoreContext::class)->uid() : null;

        return static::updateOrCreate(
            ['key' => $key, 'store_uid' => $storeUid],
            array_merge($attributes, [
                'value' => $value,
                'store_uid' => $storeUid,
            ])
        );
    }

    public static function resolveCashAccountUid(string $key): string
    {
        $definitions = static::cashAccountSettings();
        $definition = $definitions[$key] ?? null;

        if ($definition === null) {
            throw new RuntimeException("Unknown system setting: {$key}");
        }

        $storedUid = static::getValue($key);
        if (is_string($storedUid) && CashAccount::query()->where('uid', $storedUid)->exists()) {
            return $storedUid;
        }

        $account = CashAccount::query()
            ->where(function ($query) use ($key, $definition) {
                $query->where('tipe', match ($key) {
                    self::CASH_ACCOUNT_REGISTER_UID => 'register',
                    self::CASH_ACCOUNT_MAIN_UID => 'cash',
                    self::CASH_ACCOUNT_BANK_UID => 'bank',
                    default => null,
                });

                if (! empty($definition['label'])) {
                    $query->orWhere('nama', $definition['label']);
                }
            })
            ->first();
        if ($account) {
            static::setValue($key, $account->uid, $definition);
            return $account->uid;
        }

        throw new RuntimeException("System cash account not found for {$key}");
    }
}
