<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $keys = [
            AppSetting::BRANCH_CAN_CREATE_PRODUCT,
            AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE,
            AppSetting::BRANCH_CAN_EDIT_MASTER_DATA,
            AppSetting::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT,
            AppSetting::BRANCH_CAN_STOCK_OPNAME,
            AppSetting::BRANCH_OPNAME_REQUIRES_APPROVAL,
            AppSetting::BRANCH_CAN_DIRECT_PURCHASE,
            AppSetting::BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH,
            AppSetting::BRANCH_CAN_APPLY_MANUAL_DISCOUNT,
            AppSetting::BRANCH_CAN_EDIT_PRICE_AT_CHECKOUT,
        ];

        $general = AppSetting::generalSettings();

        foreach ($keys as $key) {
            $def = $general[$key] ?? null;
            if ($def) {
                AppSetting::withoutGlobalScope('store')->firstOrCreate(
                    ['key' => $key, 'store_uid' => null],
                    [
                        'uid' => (string) Str::uuid(),
                        'value' => $def['default'] ?? 'false',
                        'label' => $def['label'] ?? $key,
                        'description' => $def['description'] ?? '',
                        'group_name' => $def['group_name'] ?? 'branch_policy',
                        'value_type' => 'boolean',
                    ]
                );
            }
        }
    }

    public function down(): void
    {
        $keys = [
            AppSetting::BRANCH_CAN_CREATE_PRODUCT,
            AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE,
            AppSetting::BRANCH_CAN_EDIT_MASTER_DATA,
            AppSetting::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT,
            AppSetting::BRANCH_CAN_STOCK_OPNAME,
            AppSetting::BRANCH_OPNAME_REQUIRES_APPROVAL,
            AppSetting::BRANCH_CAN_DIRECT_PURCHASE,
            AppSetting::BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH,
            AppSetting::BRANCH_CAN_APPLY_MANUAL_DISCOUNT,
            AppSetting::BRANCH_CAN_EDIT_PRICE_AT_CHECKOUT,
        ];

        AppSetting::withoutGlobalScope('store')
            ->whereIn('key', $keys)
            ->whereNull('store_uid')
            ->delete();
    }
};
