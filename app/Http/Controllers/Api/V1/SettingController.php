<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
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

        // Normalisasi row global legacy (store_uid terisi) → 1 row store_uid null per key.
        // Kalau row global sudah ada: hapus semua row per-store (update jadi null
        // akan tabrakan unique key,store_uid). Kalau belum ada: keep 1 jadi null, hapus sisanya.
        AppSetting::withoutGlobalScope('store')
            ->whereIn('key', $globalKeys)
            ->whereNotNull('store_uid')
            ->get()
            ->groupBy('key')
            ->each(function ($rows) {
                $hasGlobal = AppSetting::withoutGlobalScope('store')
                    ->where('key', $rows->first()->key)
                    ->whereNull('store_uid')
                    ->exists();

                if ($hasGlobal) {
                    AppSetting::withoutGlobalScope('store')
                        ->whereIn('uid', $rows->pluck('uid'))
                        ->delete();
                    return;
                }

                $keep = $rows->shift();
                AppSetting::withoutGlobalScope('store')
                    ->where('uid', $keep->uid)
                    ->update(['store_uid' => null]);
                if ($rows->isNotEmpty()) {
                    AppSetting::withoutGlobalScope('store')
                        ->whereIn('uid', $rows->pluck('uid'))
                        ->delete();
                }
            });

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
            } elseif (in_array($key, [AppSetting::POINT_SYSTEM_ENABLED, AppSetting::BRANCH_CAN_CREATE_PRODUCT, AppSetting::CASH_IN_OUT_ENABLED], true)) {
                $valueRules[] = Rule::in(['true', 'false']);
            }
            $validated = $request->validate([
                'value' => $valueRules,
            ]);
            $value = $validated['value'];
        }

        $setting->update([
            'value' => $value,
        ]);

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
        // Prefer row global yang sudah ada; kalau tidak ada, ambil row per-store
        // pertama untuk dinormalisasi jadi null (sisanya dihapus).
        $existing = AppSetting::withoutGlobalScope('store')
            ->where('key', $key)
            ->orderByRaw('store_uid IS NULL DESC')
            ->first();

        if ($existing) {
            if ($existing->store_uid !== null) {
                AppSetting::withoutGlobalScope('store')
                    ->where('uid', $existing->uid)
                    ->update(['store_uid' => null]);
                AppSetting::withoutGlobalScope('store')
                    ->where('key', $key)
                    ->whereNotNull('store_uid')
                    ->delete();
            }

            return $existing->fresh();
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
