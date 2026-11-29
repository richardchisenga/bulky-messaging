<?php
declare(strict_types=1);
namespace App\Integrations;

final class ZamboxProvider implements ProviderInterface
{
    public function __construct(private ZamboxClient $client) {}

    public function name(): string { return 'zambox'; }

    public function sendSms(string $to, string $body, string $idempotencyKey, array $meta = []): SendResult
    {
        $r = $this->client->sendSms($to, $body, $idempotencyKey);
        return self::classify($r['status'], $r['json'], $r['errno']);
    }

    /**
     * Map an HTTP outcome to a safe action.
     *  - Only a 201 with an id counts as accepted ("queued" at Zambox, NOT delivered).
     *  - Failures that provably never reached Zambox (DNS/connect errors, 429) are retryable.
     *  - Anything that may have been processed (timeouts, 5xx, odd 409/201) is AMBIGUOUS -> reconcile, never blind resend.
     */
    public static function classify(int $status, ?array $json, int $errno): SendResult
    {
        $err = ZamboxClient::safeError($json, $status);
        if ($status === 0) {
            return in_array($errno, [5, 6, 7, 35], true) // proxy/DNS/connect/TLS-connect failure: nothing was sent
                ? new SendResult(SendResult::TEMP_FAIL, null, 'network', 'Could not connect to Zambox.')
                : new SendResult(SendResult::AMBIGUOUS, null, 'timeout', 'No response from Zambox; the request may have been processed.');
        }
        if ($status === 201) {
            $id = is_array($json) && isset($json['id']) && is_string($json['id']) && ZamboxClient::validId($json['id']) ? $json['id'] : null;
            return $id ? new SendResult(SendResult::ACCEPTED, $id) : new SendResult(SendResult::AMBIGUOUS, null, 'no_id', 'Zambox returned 201 without a message id.');
        }
        $code = is_array($json) && isset($json['code']) && is_string($json['code']) ? mb_substr($json['code'], 0, 60) : null;
        return match (true) {
            $status === 400, $status === 422 => new SendResult(SendResult::PERM_FAIL, null, $code ?? 'rejected', $err),
            $status === 401 => new SendResult(SendResult::TEMP_FAIL, null, 'auth_failed', 'Zambox rejected the API key.'),
            $status === 402 => new SendResult(SendResult::TEMP_FAIL, null, 'insufficient_provider_balance', $err),
            $status === 403 => new SendResult(SendResult::TEMP_FAIL, null, 'forbidden', $err),
            $status === 409 => $code === 'idempotency_conflict'
                ? new SendResult(SendResult::PERM_FAIL, null, $code, $err)
                : new SendResult(SendResult::AMBIGUOUS, null, $code ?? 'in_progress', 'Zambox reports this request is still in progress.'),
            $status === 429, $status === 408 => new SendResult(SendResult::TEMP_FAIL, null, 'rate_limited', 'Zambox rate limit reached.'),
            $status >= 500 => new SendResult(SendResult::AMBIGUOUS, null, 'server_error', 'Zambox server error; delivery of the request is unconfirmed.'),
            default => new SendResult(SendResult::PERM_FAIL, null, $code ?? ('http_' . $status), $err),
        };
    }
}
