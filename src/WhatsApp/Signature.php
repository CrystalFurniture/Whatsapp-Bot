<?php
declare(strict_types=1);

/** Meta webhook signature: X-Hub-Signature-256 = "sha256=" . HMAC-SHA256(raw body, App Secret). */
final class Signature
{
    public static function sign(string $rawBody, string $appSecret): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);
    }

    public static function isValid(string $rawBody, ?string $header, string $appSecret): bool
    {
        if ($appSecret === '' || $header === null || !str_starts_with($header, 'sha256=')) {
            return false;
        }
        return hash_equals(self::sign($rawBody, $appSecret), strtolower(trim($header)));
    }
}
