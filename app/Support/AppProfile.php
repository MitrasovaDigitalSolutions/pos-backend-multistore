<?php

namespace App\Support;

use App\Services\LicenseClientService;

class AppProfile
{
    public const TYPE_RETAIL = 'retail';
    public const TYPE_CONFECTIONERY = 'confectionery';
    public const TYPE_PHARMACY = 'pharmacy';

    /**
     * Get the active business preset type for this instance.
     */
    public static function type(): string
    {
        /** @var LicenseClientService $licenseService */
        $licenseService = app(LicenseClientService::class);
        $license = $licenseService->getLicense();

        if ($license && !empty($license->business_type)) {
            return $license->business_type;
        }

        return config('licensing.default_business_type', env('DEFAULT_BUSINESS_TYPE', self::TYPE_RETAIL));
    }

    public static function isRetail(): bool
    {
        return self::type() === self::TYPE_RETAIL;
    }

    public static function isConfectionery(): bool
    {
        return self::type() === self::TYPE_CONFECTIONERY;
    }

    public static function isPharmacy(): bool
    {
        return self::type() === self::TYPE_PHARMACY;
    }

    /**
     * @return array<int, string>
     */
    public static function allowedTypes(): array
    {
        return [
            self::TYPE_RETAIL,
            self::TYPE_CONFECTIONERY,
            self::TYPE_PHARMACY,
        ];
    }
}
