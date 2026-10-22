<?php

namespace App\Services;

use App\Models\AppLicense;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LicenseClientService
{
    protected ?AppLicense $inMemoryLicense = null;
    protected bool $hasLoadedInMemory = false;

    /**
     * Get currently active or stored license record.
     * Uses in-memory request memoization and persistent cache to eliminate DB query overhead on everyday API requests.
     */
    public function getLicense(): ?AppLicense
    {
        if ($this->hasLoadedInMemory) {
            return $this->inMemoryLicense;
        }

        $this->inMemoryLicense = Cache::remember('app_license_singleton', 3600, function () {
            return AppLicense::latest()->first();
        });
        $this->hasLoadedInMemory = true;

        return $this->inMemoryLicense;
    }

    /**
     * Invalidate license caches.
     */
    public function clearLicenseCache(): void
    {
        $this->inMemoryLicense = null;
        $this->hasLoadedInMemory = false;
        Cache::forget('app_license_singleton');
    }

    /**
     * Check if licensing bypass is active (e.g. testing or local env flag).
     */
    public function isBypassed(): bool
    {
        return (bool) config('licensing.bypass', false);
    }

    /**
     * Activate a license key by handshaking with the central licensing portal.
     */
    public function activate(string $licenseKey, ?string $domain = null, ?string $instanceName = null): array
    {
        $portalUrl = rtrim(config('licensing.portal_url', 'https://portal.mitrasovapos.my.id'), '/');
        $timeout = (int) config('licensing.timeout', 10);
        $appCode = config('licensing.app_code', 'pos');

        $payload = [
            'license_key' => trim($licenseKey),
            'app_code' => $appCode,
            'domain' => $domain,
            'instance_name' => $instanceName,
            'version' => config('app.version', '1.0.0'),
        ];

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post("{$portalUrl}/api/v1/license/activate", $payload);
        } catch (\Throwable $e) {
            Log::error('License activation network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke server portal lisensi. Pastikan koneksi internet tersedia.',
            ];
        }

        $responseData = $response->json();

        if (!$response->successful()) {
            $errorMessage = $responseData['message'] ?? 'Aktivasi lisensi gagal diproses portal.';
            return [
                'success' => false,
                'status' => $response->status(),
                'message' => $errorMessage,
            ];
        }

        // Standardized envelope: { status: "success", message: "...", data: { ... } }
        $data = $responseData['data'] ?? $responseData;

        // Verify HMAC signature if returned
        if (!empty($data['signature']) && !empty($data['license_secret'])) {
            $payloadToVerify = $data;
            unset($payloadToVerify['signature']);
            if (!HmacService::verify($payloadToVerify, $data['license_secret'], $data['signature'])) {
                return [
                    'success' => false,
                    'status' => 401,
                    'message' => 'Respon portal gagal diverifikasi (HMAC Invalid). Aktivasi dibatalkan.',
                ];
            }
        }

        // Save or update singleton local license record (clean up old key if switching license)
        AppLicense::where('license_key', '!=', $data['license_key'])->delete();

        $license = AppLicense::updateOrCreate(
            ['license_key' => $data['license_key']],
            [
                'license_secret' => $data['license_secret'] ?? '',
                'instance_name' => $data['instance_name'] ?? $instanceName,
                'domain_instance' => $data['domain_instance'] ?? $domain,
                'subscription_type' => $data['subscription_type'] ?? 'starter',
                'business_type' => $data['business_type'] ?? 'retail',
                'status' => $data['status'] ?? 'active',
                'expires_at' => !empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
                'grace_period_days' => $data['grace_period_days'] ?? 7,
                'active_addons' => $data['active_addons'] ?? [],
                'last_synced_at' => now(),
            ]
        );

        $this->clearLicenseCache();

        return [
            'success' => true,
            'status' => 200,
            'message' => 'Aktivasi lisensi berhasil.',
            'data' => $this->formatStatusPayload($license),
        ];
    }

    /**
     * Synchronize license state and addons from portal.
     */
    public function sync(): array
    {
        $license = $this->getLicense();
        if (!$license) {
            // Check fallback from config
            $backupKey = config('licensing.backup_key');
            if ($backupKey) {
                return $this->activate($backupKey);
            }

            return [
                'success' => false,
                'status' => 404,
                'message' => 'Belum ada lisensi terdaftar untuk disinkronkan.',
            ];
        }

        $portalUrl = rtrim(config('licensing.portal_url', 'https://portal.mitrasovapos.my.id'), '/');
        $timeout = (int) config('licensing.timeout', 10);
        $appCode = config('licensing.app_code', 'pos');

        $payload = [
            'license_key' => $license->license_key,
            'app_code' => $appCode,
            'domain' => $license->domain_instance,
            'version' => config('app.version', '1.0.0'),
            'timestamp' => now()->timestamp,
        ];

        // Sign payload with stored secret
        $signature = HmacService::sign($payload, $license->license_secret);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'X-App-Code' => $appCode,
                    'X-License-Key' => $license->license_key,
                    'X-Signature' => $signature,
                ])
                ->acceptJson()
                ->post("{$portalUrl}/api/v1/license/verify", $payload);
        } catch (\Throwable $e) {
            Log::warning('License sync network failed: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Server portal lisensi tidak dapat dijangkau. Tetap menggunakan status lokal.',
                'data' => $this->formatStatusPayload($license),
            ];
        }

        $responseData = $response->json();

        // Khusus status 402 (Masa aktif lisensi telah berakhir), portal tetap mengirimkan data lisensi expired
        if ($response->status() === 402 && !empty($responseData['data'])) {
            $data = $responseData['data'];

            if (!empty($data['signature']) && !empty($license->license_secret)) {
                $payloadToVerify = $data;
                unset($payloadToVerify['signature']);
                HmacService::verify($payloadToVerify, $license->license_secret, $data['signature']);
            }

            $license->update([
                'status' => 'expired',
                'expires_at' => !empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : $license->expires_at,
                'last_synced_at' => now(),
            ]);

            $this->clearLicenseCache();

            return [
                'success' => false,
                'status' => 402,
                'message' => $responseData['message'] ?? 'Masa aktif lisensi telah berakhir.',
                'data' => $this->formatStatusPayload($license),
            ];
        }

        if (!$response->successful()) {
            $errorMessage = $responseData['message'] ?? 'Sinkronisasi lisensi gagal.';
            return [
                'success' => false,
                'status' => $response->status(),
                'message' => $errorMessage,
                'data' => !empty($responseData['data']) ? $responseData['data'] : $this->formatStatusPayload($license),
            ];
        }

        $data = $responseData['data'] ?? $responseData;

        // Verify response signature
        if (!empty($data['signature']) && !empty($license->license_secret)) {
            $payloadToVerify = $data;
            unset($payloadToVerify['signature']);
            if (!HmacService::verify($payloadToVerify, $license->license_secret, $data['signature'])) {
                return [
                    'success' => false,
                    'status' => 401,
                    'message' => 'Integritas respon portal tidak valid (HMAC Mismatch).',
                ];
            }
        }

        // Update local license state
        $license->update([
            'status' => $data['status'] ?? $license->status,
            'subscription_type' => $data['subscription_type'] ?? $license->subscription_type,
            'business_type' => $data['business_type'] ?? $license->business_type ?? 'retail',
            'expires_at' => !empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
            'grace_period_days' => $data['grace_period_days'] ?? $license->grace_period_days,
            'active_addons' => $data['active_addons'] ?? $license->active_addons,
            'last_synced_at' => now(),
        ]);

        $this->clearLicenseCache();

        return [
            'success' => true,
            'status' => 200,
            'message' => 'Lisensi berhasil disinkronkan.',
            'data' => $this->formatStatusPayload($license),
        ];
    }

    /**
     * Get pricing catalog of base products and addons from portal.
     */
    public function getCatalog(): array
    {
        $portalUrl = rtrim(config('licensing.portal_url'), '/');
        $timeout = (int) config('licensing.timeout', 10);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->get("{$portalUrl}/api/v1/license/pricing-catalog");

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'message' => $response->json('message') ?? 'Katalog harga berhasil diambil.',
                'data' => $response->json('data') ?? $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('License getCatalog network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke portal lisensi untuk memuat katalog harga.',
            ];
        }
    }

    /**
     * Validate and preview discount for a coupon code via portal.
     */
    public function checkCoupon(array $couponData): array
    {
        $license = $this->getLicense();
        if (!$license) {
            return [
                'success' => false,
                'status' => 400,
                'message' => 'Aplikasi belum memiliki lisensi terdaftar.',
            ];
        }

        $portalUrl = rtrim(config('licensing.portal_url'), '/');
        $timeout = (int) config('licensing.timeout', 10);

        $payload = array_merge($couponData, [
            'license_key' => $license->license_key,
        ]);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post("{$portalUrl}/api/v1/license/coupons/check", $payload);

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'message' => $response->json('message') ?? 'Pengecekan kupon berhasil diproses.',
                'data' => $response->json('data') ?? $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('License checkCoupon network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke portal lisensi untuk memeriksa kupon.',
            ];
        }
    }

    /**
     * Calculate prorated add-on pricing from licensing portal.
     * Supports $addons array (strings or per-addon objects: [['id' => ..., 'custom_days' => ...]])
     */
    public function calculateProrate(
        array $addons,
        ?int $customDays = null,
        bool $withRenewal = false,
        string $renewalPeriod = 'monthly'
    ): array {
        $license = $this->getLicense();
        if (!$license) {
            return [
                'success' => false,
                'status' => 400,
                'message' => 'Aplikasi belum memiliki lisensi terdaftar.',
            ];
        }

        $portalUrl = rtrim(config('licensing.portal_url'), '/');
        $timeout = (int) config('licensing.timeout', 10);

        $payload = [
            'license_key' => $license->license_key,
            'with_renewal' => $withRenewal,
            'renewal_period' => $renewalPeriod,
        ];

        // Format per-addon object vs array of IDs
        if (!empty($addons) && is_array($addons[0] ?? null)) {
            $payload['addons'] = $addons;
        } else {
            $payload['addon_ids'] = $addons;
        }

        if ($customDays !== null) {
            $payload['custom_days'] = $customDays;
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post("{$portalUrl}/api/v1/license/prorate/calculate", $payload);

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'message' => $response->json('message') ?? 'Kalkulasi prorate berhasil didapatkan.',
                'data' => $response->json('data') ?? $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('License calculateProrate network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke portal lisensi untuk menghitung prorate.',
            ];
        }
    }

    /**
     * Submit an order for base subscription or addons to portal.
     */
    public function createOrder(array $orderData): array
    {
        $license = $this->getLicense();
        if (!$license) {
            return [
                'success' => false,
                'status' => 400,
                'message' => 'Aplikasi belum memiliki lisensi terdaftar. Silakan aktivasi lisensi terlebih dahulu.',
            ];
        }

        $portalUrl = rtrim(config('licensing.portal_url'), '/');
        $timeout = (int) config('licensing.timeout', 10);

        $payload = array_merge($orderData, [
            'license_key' => $license->license_key,
        ]);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post("{$portalUrl}/api/v1/license/orders", $payload);

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'message' => $response->json('message') ?? 'Pesanan lisensi/add-on berhasil diproses.',
                'data' => $response->json('data') ?? $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('License createOrder network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke portal lisensi untuk membuat pesanan.',
            ];
        }
    }

    /**
     * Get list of invoices for current license from portal.
     */
    public function getInvoices(array $filters = []): array
    {
        $license = $this->getLicense();
        if (!$license) {
            return [
                'success' => false,
                'status' => 400,
                'message' => 'Aplikasi belum memiliki lisensi terdaftar.',
            ];
        }

        $portalUrl = rtrim(config('licensing.portal_url'), '/');
        $timeout = (int) config('licensing.timeout', 10);

        $queryParams = array_filter(array_merge([
            'license_key' => $license->license_key,
        ], $filters), fn ($value) => !is_null($value) && $value !== '');

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->get("{$portalUrl}/api/v1/license/invoices", $queryParams);

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'message' => $response->json('message') ?? 'Daftar invoice berhasil dimuat.',
                'data' => $response->json('data') ?? $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('License getInvoices network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke portal lisensi untuk mengambil daftar invoice.',
            ];
        }
    }

    /**
     * Download or stream PDF invoice from portal.
     */
    public function getInvoicePdf(string $invoiceNumber): array
    {
        $license = $this->getLicense();
        if (!$license) {
            return [
                'success' => false,
                'status' => 400,
                'message' => 'Aplikasi belum memiliki lisensi terdaftar.',
            ];
        }

        $portalUrl = rtrim(config('licensing.portal_url'), '/');
        $timeout = (int) config('licensing.timeout', 15);
        $safeNumber = str_replace('/', '-', $invoiceNumber);

        try {
            $response = Http::timeout($timeout)
                ->get("{$portalUrl}/api/v1/license/invoices/{$safeNumber}/pdf", [
                    'license_key' => $license->license_key,
                ]);

            if (!$response->successful()) {
                return [
                    'success' => false,
                    'status' => $response->status(),
                    'message' => 'Gagal mengunduh invoice PDF dari portal.',
                ];
            }

            return [
                'success' => true,
                'status' => 200,
                'content' => $response->body(),
                'content_type' => $response->header('Content-Type') ?: 'application/pdf',
                'filename' => "Invoice-{$safeNumber}.pdf",
            ];
        } catch (\Throwable $e) {
            Log::error('License getInvoicePdf network error: ' . $e->getMessage());
            return [
                'success' => false,
                'status' => 503,
                'message' => 'Gagal terhubung ke portal lisensi untuk mengunduh invoice PDF.',
            ];
        }
    }

    /**
     * Get current status payload for frontend consumption.
     */
    public function getStatus(): array
    {
        if ($this->isBypassed()) {
            return [
                'has_license' => true,
                'status' => 'active',
                'subscription_type' => 'enterprise',
                'business_type' => config('licensing.default_business_type', 'retail'),
                'instance_name' => 'Development / Test Instance',
                'domain_instance' => 'localhost',
                'expires_at' => null,
                'days_remaining' => null,
                'is_grace_period' => false,
                'grace_days_remaining' => 0,
                'can_operate' => true,
                'active_addons' => [
                    'purchasing', 'debts', 'expenses', 'members',
                    'stock_opname', 'reports', 'accounting', 'consignment',
                    'production', 'assets', 'multi_store'
                ],
                'last_synced_at' => now()->toIso8601String(),
            ];
        }

        $license = $this->getLicense();
        if (!$license) {
            return [
                'has_license' => false,
                'status' => 'not_activated',
                'subscription_type' => null,
                'business_type' => config('licensing.default_business_type', 'retail'),
                'instance_name' => null,
                'domain_instance' => null,
                'expires_at' => null,
                'days_remaining' => null,
                'is_grace_period' => false,
                'grace_days_remaining' => 0,
                'can_operate' => false,
                'active_addons' => [],
                'last_synced_at' => null,
            ];
        }

        return $this->formatStatusPayload($license);
    }

    /**
     * Check if a specific addon is enabled on current license.
     */
    public function hasAddon(string $addonCode): bool
    {
        if ($this->isBypassed()) {
            return true;
        }

        $license = $this->getLicense();
        if (!$license || !$license->canOperate()) {
            return false;
        }

        return $license->hasAddon($addonCode);
    }

    /**
     * Check if core store operations are currently allowed.
     */
    public function canOperate(): bool
    {
        if ($this->isBypassed()) {
            return true;
        }

        $license = $this->getLicense();
        if (!$license) {
            return false;
        }

        return $license->canOperate();
    }

    /**
     * Format license model into standardized response array.
     */
    protected function formatStatusPayload(AppLicense $license): array
    {
        $effectiveStatus = $license->getEffectiveStatus();

        return [
            'has_license' => true,
            'license_key' => $license->license_key,
            'status' => $effectiveStatus,
            'subscription_type' => $license->subscription_type,
            'business_type' => $license->business_type ?? config('licensing.default_business_type', 'retail'),
            'instance_name' => $license->instance_name,
            'domain_instance' => $license->domain_instance,
            'expires_at' => $license->expires_at?->toIso8601String(),
            'days_remaining' => $license->getDaysUntilExpiration(),
            'is_grace_period' => $effectiveStatus === 'grace_period',
            'grace_days_remaining' => $license->getGraceDaysRemaining(),
            'can_operate' => $license->canOperate(),
            'active_addons' => $license->active_addons ?? [],
            'last_synced_at' => $license->last_synced_at?->toIso8601String(),
        ];
    }
}
