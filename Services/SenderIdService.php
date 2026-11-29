<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;
use App\Integrations\ZamboxClient;

final class SenderIdService
{
    /** @return array{0:bool,1:string} */
    public static function sync(int $tid, ZamboxClient $c): array
    {
        $r = $c->senderIds();
        if ($r['status'] !== 200 || !is_array($r['json']['items'] ?? null)) { return [false, self::explain($r)]; }
        $n = 0;
        foreach ($r['json']['items'] as $i) {
            if (!is_array($i) || !isset($i['id'], $i['senderId'], $i['status'])) { continue; }
            Database::run("INSERT INTO sender_ids (tenant_id,provider,provider_ref,sender_id,status,rejection_reason,signing_url,synced_at) VALUES (?, 'zambox', ?,?,?,?,?, NOW())
                ON DUPLICATE KEY UPDATE sender_id=VALUES(sender_id), status=VALUES(status), rejection_reason=VALUES(rejection_reason), signing_url=VALUES(signing_url), synced_at=NOW()",
                [$tid, mb_substr((string) $i['id'], 0, 64), mb_substr((string) $i['senderId'], 0, 20), mb_substr((string) $i['status'], 0, 30),
                 isset($i['rejectionReason']) ? mb_substr((string) $i['rejectionReason'], 0, 255) : null, self::https($i['esignSigningUrl'] ?? null)]);
            $n++;
        }
        return [true, "Synced $n sender ID(s) from Zambox."];
    }

    private static function https($u): ?string
    {
        return is_string($u) && str_starts_with($u, 'https://') && strlen($u) <= 500 ? $u : null;
    }

    public static function explain(array $r): string
    {
        return match (true) {
            $r['status'] === 0 => 'Could not reach Zambox.',
            in_array($r['status'], [401, 403], true) => 'Zambox refused this request. The API key may lack sender ID permissions.',
            default => 'Zambox: ' . ZamboxClient::safeError($r['json'], $r['status']),
        };
    }

    /** @return array{0:?array,1:array} [payload, errors] */
    public static function validate(array $in): array
    {
        $e = []; $sid = trim((string) ($in['sender_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9]{3,11}$/', $sid)) { $e['sender_id'] = '3–11 letters/numbers, no spaces.'; }
        $co = trim((string) ($in['company_name'] ?? ''));
        if ($co === '' || mb_strlen($co) > 150) { $e['company_name'] = 'Enter your registered company name.'; }
        $samples = array_slice(array_values(array_filter(array_map(fn($l) => mb_substr(trim($l), 0, 320), preg_split('/\R/', (string) ($in['samples'] ?? '')) ?: []))), 0, 5);
        if (!$samples) { $e['samples'] = 'Give at least one sample message (one per line).'; }
        $url = trim((string) ($in['brand_url'] ?? ''));
        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) { $e['brand_url'] = 'Enter a valid URL.'; }
        if ($e) { return [null, $e]; }
        return [['senderId' => $sid, 'companyName' => $co, 'purpose' => mb_substr(trim((string) ($in['purpose'] ?? '')) ?: 'Transactional alerts, OTPs, and notifications', 0, 300),
                 'sampleMessages' => $samples, 'brandUrl' => $url ?: null, 'contactDetails' => mb_substr(trim((string) ($in['contact'] ?? '')), 0, 300) ?: null], []];
    }
}
