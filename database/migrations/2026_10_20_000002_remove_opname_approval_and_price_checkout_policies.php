<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        AppSetting::withoutGlobalScope('store')
            ->whereIn('key', [
                'branch_opname_requires_approval',
                'branch_can_edit_price_at_checkout',
            ])
            ->delete();
    }

    public function down(): void
    {
        // No-op
    }
};
