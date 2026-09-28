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
            return $this->responseError($result['message'], $result['status'], null, $result['data'] ?? null);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Get pricing catalog of base products and addons.
     */
    public function catalog(): JsonResponse
    {
        $result = $this->licenseService->getCatalog();

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Check coupon code and preview discount calculation.
     */
    public function checkCoupon(Request $request): JsonResponse
    {
        $request->validate([
            'coupon_code' => 'required|string',
            'billing_period' => 'required|in:monthly,annual',
            'include_base_product' => 'nullable|boolean',
            'include_server' => 'nullable|boolean',
            'server_package_id' => 'nullable|string',
            'addon_ids' => 'nullable|array',
            'addon_ids.*' => 'string',
        ]);

        $result = $this->licenseService->checkCoupon($request->only([
            'coupon_code',
            'billing_period',
            'include_base_product',
            'include_server',
            'server_package_id',
            'addon_ids',
        ]));

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Calculate prorate addon preview.
     */
    public function calculateProrate(Request $request): JsonResponse
    {
        $request->validate([
            'addon_ids' => 'nullable|array',
            'addons' => 'nullable|array',
            'custom_days' => 'nullable|integer|min:1',
            'with_renewal' => 'nullable|boolean',
            'renewal_period' => 'nullable|in:monthly,annual',
        ]);

        $addons = $request->input('addons') ?? $request->input('addon_ids', []);
        if (empty($addons)) {
            return $this->responseError('Pilih setidaknya 1 add-on untuk kalkulasi prorate', 422);
        }

        $result = $this->licenseService->calculateProrate(
            $addons,
            $request->input('custom_days'),
            $request->boolean('with_renewal'),
            $request->input('renewal_period', 'monthly')
        );

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Submit an order for subscription renewal or addons.
     */
    public function orders(Request $request): JsonResponse
    {
        $request->validate([
            'billing_period' => 'required|in:monthly,annual',
            'include_base_product' => 'nullable|boolean',
            'include_server' => 'nullable|boolean',
            'server_package_id' => 'nullable|string',
            'addon_ids' => 'nullable|array',
            'addon_ids.*' => 'string',
            'addons' => 'nullable|array',
            'coupon_code' => 'nullable|string',
            'prorate' => 'nullable|boolean',
            'custom_days' => 'nullable|integer|min:1',
        ]);

        $result = $this->licenseService->createOrder($request->only([
            'billing_period',
            'include_base_product',
            'include_server',
            'server_package_id',
            'addon_ids',
            'addons',
            'coupon_code',
            'prorate',
            'custom_days',
        ]));

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Get invoice history for the current store license.
     */
    public function invoices(Request $request): JsonResponse
    {
        $request->validate([
            'status' => 'nullable|in:unpaid,paid,cancelled,expired',
            'year' => 'nullable|integer|min:2020|max:2099',
        ]);

        $result = $this->licenseService->getInvoices($request->only(['status', 'year']));

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return $this->responseSuccess($result['data'], $result['message'], $result['status']);
    }

    /**
     * Download or stream invoice PDF.
     */
    public function invoicePdf(string $invoiceNumber)
    {
        $result = $this->licenseService->getInvoicePdf($invoiceNumber);

        if (!$result['success']) {
            return $this->responseError($result['message'], $result['status']);
        }

        return response($result['content'], 200, [
            'Content-Type' => $result['content_type'],
            'Content-Disposition' => 'inline; filename="' . $result['filename'] . '"',
        ]);
    }
}
