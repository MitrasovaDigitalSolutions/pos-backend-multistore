<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppLicense extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'uid',
        'license_key',
        'license_secret',
        'instance_name',
        'domain_instance',
        'subscription_type',
        'business_type',
        'status',
        'expires_at',
        'grace_period_days',
        'active_addons',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'grace_period_days' => 'integer',
            'active_addons' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => \Illuminate\Support\Facades\Cache::forget('app_license_singleton'));
        static::deleted(fn () => \Illuminate\Support\Facades\Cache::forget('app_license_singleton'));
    }

    /**
     * Check if expiration date has passed.
     */
    public function isExpired(): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        return $this->expires_at->isPast();
    }

    /**
     * Check if currently within grace period (after expires_at but within grace_period_days).
     */
    public function isWithinGracePeriod(): bool
    {
        if (!$this->isExpired()) {
            return false;
        }

        $graceEnd = $this->expires_at->copy()->addDays($this->grace_period_days);
        return now()->lessThanOrEqualTo($graceEnd);
    }

    /**
     * Check if store operations (POS, sales, inventory, etc.) can proceed.
     */
    public function canOperate(): bool
    {
        if ($this->status === 'suspended') {
            return false;
        }

        // Active or within grace period
        return !$this->isExpired() || $this->isWithinGracePeriod();
    }

    /**
     * Alias for canOperate to check active status.
     */
    public function isActive(): bool
    {
        return $this->canOperate();
    }

    /**
     * Compute effective status dynamically.
     */
    public function getEffectiveStatus(): string
    {
        if ($this->status === 'suspended') {
            return 'suspended';
        }

        if (!$this->isExpired()) {
            return 'active';
        }

        if ($this->isWithinGracePeriod()) {
            return 'grace_period';
        }

        return 'expired';
    }

    /**
     * Check if a specific addon code is active.
     */
    public function hasAddon(string $addonCode): bool
    {
        $addons = $this->active_addons ?? [];
        return in_array(strtolower($addonCode), array_map('strtolower', $addons), true);
    }

    /**
     * Days remaining until expiry (null if perpetual, negative if expired).
     */
    public function getDaysUntilExpiration(): ?int
    {
        if ($this->expires_at === null) {
            return null;
        }

        return (int) now()->diffInDays($this->expires_at, false);
    }

    /**
     * Days remaining in grace period (0 if outside grace period).
     */
    public function getGraceDaysRemaining(): int
    {
        if (!$this->isExpired() || !$this->isWithinGracePeriod()) {
            return 0;
        }

        $graceEnd = $this->expires_at->copy()->addDays($this->grace_period_days);
        return max(0, (int) ceil(now()->floatDiffInDays($graceEnd, false)));
    }
}
