<?php

namespace App\Http\Middleware;

use App\Services\LicenseClientService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckLicenseAddon
{
    public function __construct(
        protected LicenseClientService $licenseService
    ) {}

    /**
     * Handle an incoming request and check if specific addon is licensed.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  $addonCode
     */
    public function handle(Request $request, Closure $next, string $addonCode): Response
    {
        // Bypass if licensing bypass is active
        if ($this->licenseService->isBypassed()) {
            return $next($request);
        }

        if (!$this->licenseService->hasAddon($addonCode)) {
            return response()->json([
                'message' => "Fitur ini membutuhkan add-on '{$addonCode}' yang belum aktif pada lisensi Anda.",
                'required_addon' => $addonCode,
                'status' => 'addon_not_purchased',
            ], Response::HTTP_FORBIDDEN); // 403
        }

        return $next($request);
    }
}
