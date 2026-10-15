<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $key = AppSetting::CONSIGNMENT_COMMISSION_MODE;
        $def = AppSetting::generalSettings()[$key] ?? null;

        if ($def) {
            AppSetting::withoutGlobalScope('store')->firstOrCreate(
                ['key' => $key, 'store_uid' => null],
                [
                    'uid' => (string) Str::uuid(),
                    'value' => $def['default'] ?? 'cut_revenue',
                    'label' => $def['label'] ?? 'Perlakuan Komisi Konsinyasi Cabang',
                    'description' => $def['description'] ?? '',
                    'group_name' => $def['group_name'] ?? 'general',
                    'value_type' => 'string',
                ]
            );
        }
    }

    public function down(): void
    {
        AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::CONSIGNMENT_COMMISSION_MODE)
            ->whereNull('store_uid')
            ->delete();
    }
};
