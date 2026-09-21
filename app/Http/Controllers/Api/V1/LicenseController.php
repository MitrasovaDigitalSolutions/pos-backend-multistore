<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\LicenseClientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LicenseController extends Controller
{
    public function __construct(
        protected LicenseClientService $licenseService
    ) {}

    /**
     * Get current license status and active modules/addons.
     */
    public function status(): JsonResponse
    {
        $status = $this->licenseService->getStatus();

        return response()->json([
            'status' => 'success',
            'message' => 'Status lisensi berhasil diambil.',
            'data' => $status,
        ]);
    }

    /**
     * Activate a license key provided by store owner/technician.
     */
    public function activate(Request $request): JsonResponse
    {
        $request->validate([
            'license_key' => 'required|string|min:6|max:64',
            'instance_name' => 'nullable|string|max:100',
        ]);

        $licenseKey = trim($request->input('license_key'));
        $instanceName = $request->input('instance_name');
        $domain = $request->getHost();

        $result = $this->licenseService->activate($licenseKey, $domain, $instanceName);

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Sync license state, expiry, and addons with central portal.
     */
    public function sync(): JsonResponse
    {
        $result = $this->licenseService->sync();

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }
}
