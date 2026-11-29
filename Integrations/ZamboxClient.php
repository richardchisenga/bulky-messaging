<?php
declare(strict_types=1);
namespace App\Integrations;

use App\Core\Env;

/** Thin HTTPS client for Zambox. The API key lives only in memory and is never logged or returned. */
final class ZamboxClient
{
    private string $base;
    private \Closure $transport;

    public function __construct(private string $apiKey, ?\Closure $transport = null)
    {
        $this->base = rtrim(Env::get('ZAMBOX_BASE_URL') ?: 'https://zambox.zambrite.com', '/');
        if (!str_starts_with($this->base, 'https://')) { throw new \RuntimeException('ZAMBOX_BASE_URL must be https.'); }
        $this->transport = $transport ?? self::curl(...);
    }

    /** @return array{status:int,json:?array,errno:int} */
    public function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $h = array_merge(['Accept: application/json', 'Authorization: Bearer ' . $this->apiKey], $headers);
        $raw = null;
        if ($body !== null) { $h[] = 'Content-Type: application/json'; $raw = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        [$status, $resp, $errno] = ($this->transport)($method, $this->base . $path, $h, $raw);
        $json = null;
        if ($resp !== '' && strlen($resp) < 1_000_000) { $d = json_decode($resp, true); $json = is_array($d) ? $d : null; }
        return ['status' => (int) $status, 'json' => $json, 'errno' => (int) $errno];
    }

    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        $resp = curl_exec($ch);
        $out = [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), is_string($resp) ? $resp : '', curl_errno($ch)];
        curl_close($ch);
        return $out;
    }

    /** Short, control-character-free error text from a provider response. Never includes request headers. */
    public static function safeError(?array $json, int $status): string
    {
        $m = is_array($json) && isset($json['error']) && is_string($json['error']) ? $json['error'] : 'HTTP ' . $status;
        return mb_substr(preg_replace('/[^\P{C}\n]+/u', '', $m) ?? '', 0, 200);
    }

    public static function validId(string $id): bool { return (bool) preg_match('/^[A-Za-z0-9-]{8,64}$/', $id); }

    public function wallet(): array { return $this->request('GET', '/api/billing/v1/wallet'); }

    public function message(string $id): array
    {
        if (!self::validId($id)) { return ['status' => 400, 'json' => null, 'errno' => 0]; }
        return $this->request('GET', '/api/messaging/v1/messages/' . $id);
    }

    /**
     * Request body is the minimal {to, body} shape. Zambox's OpenAPI (v0.4.4) does not publish the SMS request
     * schema, so no optional fields are sent. Idempotency-Key is documented for this endpoint.
     */
    public function sendSms(string $to, string $text, string $idempotencyKey): array
    {
        return $this->request('POST', '/api/messaging/v1/sms/send', ['to' => $to, 'body' => $text], ['Idempotency-Key: ' . $idempotencyKey]);
    }

    public function senderIds(): array { return $this->request('GET', '/api/providers/sender-ids?pageSize=50'); }

    public function requestSenderId(array $payload): array { return $this->request('POST', '/api/providers/sender-ids', $payload); }

    public function withdrawSenderId(string $ref): array
    {
        return self::validId($ref) ? $this->request('DELETE', '/api/providers/sender-ids/' . $ref) : ['status' => 400, 'json' => null, 'errno' => 0];
    }
}
