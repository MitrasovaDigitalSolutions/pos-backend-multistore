<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    // Disabled default updated_at since it's an immutable log
    const UPDATED_AT = null;

    protected $fillable = [
        'user_uid',
        'action',
        'model_type',
        'model_uid',
        'description',
        'ip_address',
        'user_agent',
        'properties',
    ];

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

        return self::create([
            'user_uid' => $userId,
            'action' => $action,
            'model_type' => $subject ? get_class($subject) : null,
            'model_uid' => $subject ? $subject->getKey() : null,
            'description' => $description,
            'ip_address' => $request ? $request->ip() : null,
            'user_agent' => $request ? $request->userAgent() : null,
            'properties' => $properties,
        ]);
    }
}
