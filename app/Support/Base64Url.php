<?php

namespace App\Support;

/**
 * URL-safe base64 (RFC 4648 §5) without padding, used for values placed in URL path segments.
 */
final class Base64Url
{
    public static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Returns null when the input is not valid URL-safe base64.
     */
    public static function decode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9\-_]+$/', $value) !== 1) {
            return null;
        }

        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);

        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
