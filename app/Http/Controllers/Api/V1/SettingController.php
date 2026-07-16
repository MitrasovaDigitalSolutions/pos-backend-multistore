<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    // ponytail: app-level branding keys are global (store_uid null), not per-store
    private const GLOBAL_KEYS = [
        AppSetting::APP_NAME,
        AppSetting::APP_LOGO_URL,
    ];

    private function isGlobalKey(string $key): bool
    {
        return in_array($key, self::GLOBAL_KEYS, true);
    }

    public function index(Request $request): JsonResponse
    {
        $cashAccountSettings = AppSetting::cashAccountSettings();
        $generalSettings = AppSetting::generalSettings();

        $allowed = array_merge(
            array_keys($cashAccountSettings),
            array_keys($generalSettings)
        );

        // Auto-seed if not exists
        foreach ($allowed as $key) {
            $this->findEditableSettingOrFail($key);
        }

        // Jika bukan admin, hanya kembalikan pengaturan grup 'general'
        $query = AppSetting::query()->withoutGlobalScope('store');
        if (!$request->user() || !$request->user()->hasRole('admin')) {
            $query->where('group_name', 'general');
        }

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
        if ($key !== AppSetting::PRINTER_ID && !$request->user()->can('manage_settings')) {
            abort(403, 'You do not have permission to manage this setting.');
        }

        $setting = $this->findEditableSettingOrFail($key);

        // Global keys have no store_uid, so skip the ownership guard
        if (!$this->isGlobalKey($key)) {
            StoreContext::assertOwns($setting);
        }

        if ($request->hasFile('value')) {
            abort_unless($key === AppSetting::APP_LOGO_URL, 422, 'This setting does not accept file uploads.');

            $request->validate([
                'value' => ['image', 'max:2048']
            ]);
            $path = $request->file('value')->store('settings', 'public');
            $value = \Illuminate\Support\Facades\Storage::url($path);
        } else {
            $valueRules = ['required', 'string', 'max:255'];
            if (array_key_exists($key, AppSetting::cashAccountSettings())) {
                $valueRules[] = 'exists:cash_accounts,uid';
            } elseif ($key === AppSetting::POINT_SYSTEM_ENABLED) {
                $valueRules[] = \Illuminate\Validation\Rule::in(['true', 'false']);
            }
            $validated = $request->validate([
                'value' => $valueRules,
            ]);
            $value = $validated['value'];
        }

        $setting->update([
            'value' => $value,
        ]);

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

        // Global keys: query without store scope, match store_uid null
        if ($this->isGlobalKey($key)) {
            return AppSetting::withoutGlobalScope('store')->firstOrCreate(
                ['key' => $key, 'store_uid' => null],
                array_merge($definition, [
                    'value_type' => 'string',
                    'value' => $definition['default'] ?? null,
                ])
            );
        }

        // Per-store keys: respect the global scope (store_uid = active store)
        return AppSetting::query()->firstOrCreate(
            ['key' => $key],
            array_merge($definition, [
                'value_type' => 'string',
                'value' => $definition['default'] ?? null,
            ])
        );
    }
}
