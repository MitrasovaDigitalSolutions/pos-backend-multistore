<?php

namespace App\Http\Middleware;

use App\Services\LicenseClientService;
use App\Support\AppProfile;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBusinessType
{
    public function __construct(
        protected LicenseClientService $licenseService
    ) {}

    /**
     * Handle an incoming request and ensure active business preset matches allowed types.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  ...$types
     */
    public function handle(Request $request, Closure $next, string ...$types): Response
    {
        if ($this->licenseService->isBypassed()) {
            return $next($request);
        }

        $currentType = AppProfile::type();

        if (!in_array($currentType, $types, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Modul ini hanya tersedia untuk jenis usaha: ' . implode(', ', $types) . " (Tipe saat ini: {$currentType}).",
                'required_business_types' => $types,
                'current_business_type' => $currentType,
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
