<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashAccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $accounts = CashAccount::all();
        return $this->responseSuccess($accounts, 'Daftar akun kas berhasil dimuat.');
    }
}
