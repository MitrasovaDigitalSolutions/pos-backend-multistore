<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Http\Controllers\Controller;

class QzTrayController extends Controller
{
    public function certificate()
    {
        $path = storage_path('qz/qz-tray.crt');

        if (!file_exists($path)) {
            return response()->json([
                'message' => 'QZ certificate not found'
            ], 404);
        }

        if (!is_readable($path)) {
            return response()->json([
                'message' => 'QZ certificate not readable'
            ], 500);
        }

        return response(file_get_contents($path), 200)
            ->header('Content-Type', 'text/plain; charset=utf-8');
    }

    public function sign(Request $request)
    {
        $request->validate([
            'toSign' => ['required', 'string'],
        ]);

        $privateKey = openssl_pkey_get_private(
            file_get_contents(storage_path('qz/private-key.pem'))
        );

        if (!$privateKey) {
            return response()->json([
                'message' => 'Private key tidak valid'
            ], 500);
        }

        $success = openssl_sign(
            $request->toSign,
            $signature,
            $privateKey,
            OPENSSL_ALGO_SHA1
        );

        \Log::info([
            'toSign' => $request->toSign,
            'signature' => base64_encode($signature),
        ]);

        if (!$success) {
            while ($msg = openssl_error_string()) {
                \Log::error($msg);
            }

            return response()->json([
                'message' => 'Signing gagal'
            ], 500);
        }

        return response(base64_encode($signature), 200)
            ->header('Content-Type', 'text/plain');
    }
}