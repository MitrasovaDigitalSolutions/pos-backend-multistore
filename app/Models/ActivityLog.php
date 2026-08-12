<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    // Disabled default updated_at since it's an immutable log
    const UPDATED_AT = null;

    protected $fillable = [
        'user_uid',
        'action',
        'module',
        'model_type',
        'model_uid',
        'description',
        'ip_address',
        'user_agent',
        'properties',
    ];

    public const MODEL_MODULES = [
        'Sale' => ['penjualan'],
        'CashDrawerSession' => ['penjualan','kas'],
        'PurchaseOrder' => ['pembelian'],
        'StockReceiving' => ['pembelian'],
        'PurchaseReturn' => ['pembelian'],
        'Supplier' => ['pembelian'],
        'SupplierPayment' => ['pembelian','hutang'],
        'MemberPayment' => ['hutang','penjualan'],
        'Product' => ['inventori'],
        'Category' => ['inventori'],
        'Brand' => ['inventori'],
        'StockMovement' => ['inventori'],
        'StockOpname' => ['inventori'],
        'StockTransfer' => ['transfer','inventori'],
        'ConsignmentReceiving' => ['pembelian','hutang'],
        'ConsignmentPayment' => ['pembelian','hutang'],
        'Expense' => ['pengeluaran'],
        'CashAccount' => ['kas'],
        'ManualJournal' => ['akuntansi'],
        'User' => ['pengguna'],
        'Role' => ['pengguna'],
        'Permission' => ['pengguna'],
    ];

    public static function resolveModules(string $action, ?string $modelType): array {
        $type = $modelType ? class_basename($modelType) : null;
        if ($type && isset(self::MODEL_MODULES[$type])) return self::MODEL_MODULES[$type];
        if (str_contains($action,'permission') || str_contains($action,'role')) return ['pengguna'];
        if (in_array($action, ['login','logout'], true)) return ['pengguna'];
        return [];
    }

    public function getModuleAttribute($value): array {
        if ($value === null) return [];
        return array_values(array_filter(explode(',', (string)$value), fn($v) => trim($v) !== ''));
    }

    protected $casts = [
        'properties' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    /**
     * Helper to log an activity.
     */
    public static function log(
        string $action,
        string $description,
        ?Model $subject = null,
        ?array $properties = null
    ): self {
        $userId = auth()->id() ?? auth('sanctum')->id();
        $request = request();
        $modules = self::resolveModules($action, $subject ? get_class($subject) : null);
        $moduleStr = empty($modules) ? '' : ',' . implode(',', $modules) . ',';

        $modelKey = $subject ? $subject->getKey() : null;
        // Spatie Role/Permission models use integer PKs — only store UUID keys in the uuid column
        $modelUid = $modelKey && str($modelKey)->isUuid() ? $modelKey : null;
        if ($modelKey && !$modelUid) {
            $properties = array_merge($properties ?? [], ['_model_key' => $modelKey]);
        }

        return self::create([
            'user_uid' => $userId,
            'action' => $action,
            'module' => $moduleStr,
            'model_type' => $subject ? get_class($subject) : null,
            'model_uid' => $modelUid,
            'description' => $description,
            'ip_address' => $request ? $request->ip() : null,
            'user_agent' => $request ? $request->userAgent() : null,
            'properties' => $properties,
        ]);
    }
}

