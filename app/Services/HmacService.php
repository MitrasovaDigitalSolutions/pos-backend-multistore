<?php

namespace App\Services;

class HmacService
{
    /**
     * Generate an HMAC SHA-256 signature from payload array and secret key.
     */
    public static function sign(array $payload, string $secret): string
    {
        ksort($payload);
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $encoded, $secret);
    }

    /**
     * Verify an HMAC signature against payload array and secret key.
     */
    public static function verify(array $payload, string $secret, string $signature): bool
    {
        $expected = self::sign($payload, $secret);

        return hash_equals($expected, $signature);
    }
}
