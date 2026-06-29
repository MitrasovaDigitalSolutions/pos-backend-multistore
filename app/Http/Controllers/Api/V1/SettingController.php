<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function index(): JsonResponse
    {
        $settings = AppSetting::query()
            ->orderBy('group_name')
            ->orderBy('label')
            ->get();

        return $this->responseSuccess($settings, 'System settings berhasil dimuat.');
    }

    public function show(string $key): JsonResponse
    {
        $setting = $this->findEditableSettingOrFail($key);

        return $this->responseSuccess($setting, 'System setting berhasil dimuat.');
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $setting = $this->findEditableSettingOrFail($key);

        $valueRules = ['required', 'string', 'max:255'];
        if (array_key_exists($key, AppSetting::cashAccountSettings())) {
            $valueRules[] = 'exists:cash_accounts,uid';
        }

        $validated = $request->validate([
            'value' => $valueRules,
        ]);

        $setting->update([
            'value' => $validated['value'],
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

        return AppSetting::query()->firstOrCreate(
            ['key' => $key],
            array_merge($definition, [
                'value_type' => 'string',
                'value' => $definition['default'] ?? null,
            ])
        );
    }
}
