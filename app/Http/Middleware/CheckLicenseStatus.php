<?php

namespace App\Http\Middleware;

use App\Services\LicenseClientService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckLicenseStatus
{
    public function __construct(
        protected LicenseClientService $licenseService
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Bypass if licensing bypass is active (e.g. testing or local dev)
        if ($this->licenseService->isBypassed()) {
            return $next($request);
        }

        // Whitelist routes that should never be blocked by license check
        if ($this->isWhitelisted($request)) {
            return $next($request);
        }

        $license = $this->licenseService->getLicense();

        // 1. Not activated
        if (!$license) {
            return response()->json([
                'message' => 'Aplikasi POS belum diaktivasi. Silakan masukkan License Key dari portal admin.',
                'license_status' => 'not_activated',
                'can_operate' => false,
            ], Response::HTTP_PAYMENT_REQUIRED); // 402
        }

        // 2. Suspended
        if ($license->status === 'suspended') {
            return response()->json([
                'message' => 'Lisensi aplikasi ditangguhkan (Suspended). Silakan hubungi tim Mitrasova.',
                'license_status' => 'suspended',
                'can_operate' => false,
            ], Response::HTTP_FORBIDDEN); // 403
        }

        // 3. Expired beyond grace period
        if ($license->isExpired() && !$license->isWithinGracePeriod()) {
            return response()->json([
                'message' => 'Masa aktif lisensi dan batas toleransi (grace period) telah habis. Silakan perpanjang langganan.',
                'license_status' => 'expired',
                'expires_at' => $license->expires_at?->toIso8601String(),
                'can_operate' => false,
            ], Response::HTTP_PAYMENT_REQUIRED); // 402
        }

        // License is active or within grace period: allow request
        return $next($request);
    }

    /**
     * Determine if the request path matches whitelisted routes.
     */
    protected function isWhitelisted(Request $request): bool
    {
        $whitelistPatterns = [
            'up',
            'api/v1/auth/*',
            'api/v1/license/*',
            'api/v1/public/*',
            'api/documentation',
            'docs/*',
        ];

        foreach ($whitelistPatterns as $pattern) {
            if ($request->is($pattern)) {
                return true;
            }
        }

        return false;
    }
}
