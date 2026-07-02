<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Http\Controllers\Controller;

class QzTrayController extends Controller
{
    public function certificate()
    {
        return response()->file(
            storage_path('qz/digital-certificate.txt'),
            [
                'Content-Type' => 'text/plain',
            ]
        );
    }

    public function sign(Request $request)
    {
        $request->validate([
            'toSign' => ['required', 'string'],
        ]);

        $privateKey = file_get_contents(
            storage_path('qz/private-key.pem')
        );

        if (!$privateKey) {
            return response()->json([
                'message' => 'Private key tidak ditemukan.',
            ], 500);
        }

        $signature = null;

        $success = openssl_sign(
            $request->toSign,
            $signature,
            $privateKey,
            OPENSSL_ALGO_SHA256
        );

        if (!$success) {
            return response()->json([
                'message' => 'Gagal membuat signature.',
            ], 500);
        }

        return response(base64_encode($signature), 200)
            ->header('Content-Type', 'text/plain');
    }
}