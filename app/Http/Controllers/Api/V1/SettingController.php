<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\ProductPriceRecommendation;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SettingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cashAccountSettings = AppSetting::cashAccountSettings();
        $generalSettings = AppSetting::generalSettings();

        $allowed = array_merge(
            array_keys($cashAccountSettings),
            array_keys($generalSettings)
        );

        // Auto-seed yang belum ada: 1 query cek + 1 bulk insert (bukan firstOrCreate per key).
        $globalKeys = AppSetting::globalSettingKeys();

        // Normalisasi row global legacy → TEPAT 1 row store_uid null per key.
        // Menghapus row per-store DAN duplikat global (Postgres mengizinkan NULL duplikat).
        foreach ($globalKeys as $key) {
            AppSetting::normalizeGlobalKey($key);
        }

        $existing = AppSetting::withoutGlobalScope('store')->whereIn('key', $allowed)->pluck('key')->all();
        $missing = array_diff($allowed, $existing);
        if ($missing) {
            $definitions = $cashAccountSettings + $generalSettings;
            $storeUid = StoreContext::enabled() ? StoreContext::uid() : null;
            $now = now();

            AppSetting::withoutGlobalScope('store')->insert(array_map(
                fn (string $key) => [
                    'uid' => (string) Str::uuid(),
                    'key' => $key,
                    'value' => $definitions[$key]['default'] ?? null,
                    'label' => $definitions[$key]['label'] ?? null,
                    'description' => $definitions[$key]['description'] ?? null,
                    'group_name' => $definitions[$key]['group_name'] ?? 'general',
                    'value_type' => 'string',
                    'store_uid' => in_array($key, $globalKeys, true) ? null : $storeUid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $missing
            ));
        }

        // Jika bukan admin, hanya kembalikan pengaturan grup 'general'
        $query = AppSetting::query()->withoutGlobalScope('store');
        if (! $request->user() || ! $request->user()->hasRole('admin')) {
            $query->where('group_name', 'general');
        }

        $query->where(function ($q) {
            $q->whereNull('store_uid');
            if (StoreContext::enabled()) {
                $q->orWhere('store_uid', StoreContext::uid());
            }
        });

        $settings = $query
            ->orderBy('group_name')
            ->orderBy('label')
            ->get();

        return $this->responseSuccess($settings, 'System settings berhasil dimuat.');
    }

    public function show(string $key): JsonResponse
    {
        $setting = $this->findEditableSettingOrFail($key);

        // Hanya ijinkan kasir/non-admin membaca group 'general'
        if ($setting->group_name !== 'general') {
            $user = auth('sanctum')->user();
            abort_unless($user && $user->hasRole('admin'), 403, 'Unauthorized access to system setting.');
        }

        return $this->responseSuccess($setting, 'System setting berhasil dimuat.');
    }

    public function update(Request $request, string $key): JsonResponse
    {
        if ($key !== AppSetting::PRINTER_ID && ! $request->user()->can('manage_settings')) {
            abort(403, 'You do not have permission to manage this setting.');
        }

        $setting = $this->findEditableSettingOrFail($key);
        if (! in_array($key, AppSetting::globalSettingKeys(), true)) {
            StoreContext::assertOwns($setting);
        }

        if ($request->hasFile('value')) {
            abort_unless($key === AppSetting::APP_LOGO_URL, 422, 'This setting does not accept file uploads.');

            $request->validate([
                'value' => ['image', 'max:2048'],
            ]);
            $path = $request->file('value')->store('settings', 'public');
            $value = Storage::url($path);
        } else {
            $valueRules = ['required', 'string', 'max:255'];
            if (array_key_exists($key, AppSetting::cashAccountSettings())) {
                $valueRules[] = 'exists:cash_accounts,uid';
            } elseif (in_array($key, [
                AppSetting::POINT_SYSTEM_ENABLED,
                AppSetting::BRANCH_CAN_CREATE_PRODUCT,
                AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE,
                AppSetting::BRANCH_CAN_EDIT_MASTER_DATA,
                AppSetting::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT,
                AppSetting::BRANCH_CAN_STOCK_OPNAME,
                AppSetting::BRANCH_CAN_DIRECT_PURCHASE,
                AppSetting::BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH,
                AppSetting::BRANCH_CAN_APPLY_MANUAL_DISCOUNT,
                AppSetting::CASH_IN_OUT_ENABLED,
            ], true)) {
                $valueRules[] = Rule::in(['true', 'false']);
            } elseif ($key === AppSetting::CONSIGNMENT_COMMISSION_MODE) {
                $valueRules[] = Rule::in(['cut_revenue', 'markup_price']);
            } elseif ($key === AppSetting::PRICING_DEFAULT_MARGIN_MODE) {
                $valueRules[] = Rule::in(['preserve_net_margin', 'apply_master_margin']);
            } elseif ($key === AppSetting::PRICING_MIN_CHANGE_THRESHOLD) {
                $valueRules = ['required', 'numeric', 'min:0'];
            } elseif ($key === AppSetting::PRICING_DEFAULT_ROUNDING_STEP) {
                $valueRules = ['required', Rule::in(['1', '100', '500', '1000', 1, 100, 500, 1000])];
            } elseif ($key === AppSetting::PRICING_LOOKBACK_DAYS) {
                $valueRules = ['required', 'integer', 'min:7', 'max:365'];
            } elseif ($key === AppSetting::HPP_ADJUSTMENT_METHOD) {
                $valueRules[] = Rule::in(['latest', 'average']);
            }
            $validated = $request->validate([
                'value' => $valueRules,
            ]);
            $value = (string) $validated['value'];
        }

        $setting->update([
            'value' => $value,
        ]);

        // Expire open calculated price recommendation snapshots when a global pricing default changes.
        if (in_array($key, [
            AppSetting::PRICING_DEFAULT_MARGIN_MODE,
            AppSetting::PRICING_MIN_CHANGE_THRESHOLD,
            AppSetting::PRICING_DEFAULT_ROUNDING_STEP,
            AppSetting::PRICING_LOOKBACK_DAYS,
        ], true)) {
            ProductPriceRecommendation::withoutGlobalScope('store')
                ->where('status', ProductPriceRecommendation::STATUS_CALCULATED)
                ->where('expires_at', '>', now())
                ->update(['expires_at' => now()]);
        }

        // Sync balik ke tabel stores: nama/alamat/telepon toko aktif
        // (arah sebaliknya dari StoreController::update yang menulis AppSetting).
        $storeColumn = match ($key) {
            AppSetting::APP_NAME => 'nama',
            AppSetting::APP_ADDRESS => 'alamat',
            AppSetting::APP_PHONE => 'telepon',
            default => null,
        };
        if ($storeColumn !== null && StoreContext::enabled()) {
            Store::where('uid', StoreContext::uid())->update([$storeColumn => $value]);
        }

        return $this->responseSuccess($setting->fresh(), 'System setting berhasil diperbarui.');
    }

    private function findEditableSettingOrFail(string $key): AppSetting
    {
        $cashAccountSettings = AppSetting::cashAccountSettings();
        $generalSettings = AppSetting::generalSettings();

        $allowed = array_merge(
            array_keys($cashAccountSettings),
            array_keys($generalSettings)
        );

        abort_unless(in_array($key, $allowed, true), 404, 'System setting tidak ditemukan.');

        $definition = $cashAccountSettings[$key] ?? $generalSettings[$key];

        // Setting global (tanpa store_uid) hidup di row store_uid=null,
        // supaya berlaku untuk semua toko dan bisa dibaca semua user.
        if (in_array($key, AppSetting::globalSettingKeys(), true)) {
            return $this->findOrCreateGlobalSetting($key, $definition);
        }

        // Setting per-toko: scope ke store aktif, supaya assertOwns di update()
        // selalu lolos dan tidak salah mengambil/menimpa row milik toko lain.
        $storeUid = StoreContext::enabled() ? StoreContext::uid() : null;

        return AppSetting::query()->withoutGlobalScope('store')
            ->where('store_uid', $storeUid)
            ->firstOrCreate(
                ['key' => $key],
                array_merge($definition, [
                    'value_type' => 'string',
                    'value' => $definition['default'] ?? null,
                    'store_uid' => $storeUid,
                ])
            );
    }

    /**
     * Ponytail: creating hook BelongsToStore mengisi store_uid dari StoreContext,
     * sehingga firstOrCreate biasa menyimpan row "global" sebagai (key, store_uid).
     * Pemanggilan berikutnya (query whereNull tidak ketemu) → duplicate key violation.
     * Di sini: normalisasi row yang terlanjur terisi store_uid jadi null, atau buat
     * via saveQuietly supaya creating hook tidak ikut jalan.
     */
    private function findOrCreateGlobalSetting(string $key, array $definition): AppSetting
    {
        // Normalisasi dulu: tepat 1 row global (store_uid null) tersisa.
        AppSetting::normalizeGlobalKey($key);

        $existing = AppSetting::withoutGlobalScope('store')
            ->where('key', $key)
            ->whereNull('store_uid')
            ->first();

        if ($existing) {
            return $existing;
        }

        $setting = new AppSetting(array_merge($definition, [
            'value_type' => 'string',
            'value' => $definition['default'] ?? null,
        ]));
        $setting->key = $key;
        $setting->store_uid = null;
        $setting->saveQuietly();

        return $setting;
    }
}
