<?php
declare(strict_types=1);
namespace App\Integrations;

/**
 * Verifies webhooks that follow the public "Standard Webhooks" scheme (webhook-id / webhook-timestamp /
 * webhook-signature, HMAC-SHA256 over "{id}.{timestamp}.{body}"). The Zambox documents we could reach publish the
 * header names but NOT the algorithm, so this is only used when the operator sets ZAMBOX_WEBHOOK_SCHEME=standard-webhooks
 * after confirming that scheme with Zambox. Otherwise events are stored as unverified and never trusted.
 */
final class WebhookVerifier
{
    public static function verify(string $secret, string $id, string $timestamp, string $sigHeader, string $rawBody, int $now, int $tolerance = 300): bool
    {
        if ($id === '' || !ctype_digit($timestamp) || abs($now - (int) $timestamp) > $tolerance) { return false; }
        $key = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : $secret;
        if ($key === false || $key === '') { return false; }
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, $key, true));
        foreach (preg_split('/\s+/', trim($sigHeader)) ?: [] as $part) {
            if (str_starts_with($part, 'v1,') && hash_equals($expected, substr($part, 3))) { return true; }
        }
        return false;
    }
}
