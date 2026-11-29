<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Database, Env};
use App\Integrations\Providers;

final class CampaignService
{
    public static function find(int $tid, int $id): ?array
    {
        return Database::one("SELECT * FROM campaigns WHERE id=? AND tenant_id=?", [$id, $tid]);
    }

    public static function monthSegments(int $tid): int
    {
        return (int) Database::one("SELECT COALESCE(SUM(segments),0) s FROM campaign_recipients
            WHERE tenant_id=? AND channel='sms' AND status<>'cancelled' AND created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')", [$tid])['s'];
    }

    /** Tier price per segment (integer units) for a projected monthly volume, or null. */
    public static function smsRate(int $projected): ?int
    {
        $r = Database::one("SELECT price_units FROM rate_cards WHERE provider='zambox' AND channel='sms' AND active=1
            AND min_units<=? AND (max_units IS NULL OR max_units>=?) ORDER BY effective_from DESC, id DESC LIMIT 1", [$projected, $projected]);
        return $r ? (int) $r['price_units'] : null;
    }

    public static function token(array $c, int $eligible, int $segments, int $price = 0): string
    {
        return hash_hmac('sha256', implode('|', [$c['id'], $c['tenant_id'], $eligible, $segments, $price, hash('sha256', $c['body']), $c['group_ids'], $c['scheduled_at']]),
            (string) Env::get('APP_KEY', 'dev'));
    }

    /** Full pre-send validation. Nothing is queued here. */
    public static function preflight(int $tid, array $c): array
    {
        $blockers = [];
        if (trim((string) $c['body']) === '') { $blockers[] = 'Message body is empty.'; }
        if ($bad = TemplateService::unknown((string) $c['body'])) { $blockers[] = 'Unsupported variables: ' . implode(', ', $bad); }
        if ($c['channel'] !== 'sms') { $blockers[] = 'Only SMS campaigns can be launched in this build.'; }
        if ($c['scheduled_at'] !== null && strtotime($c['scheduled_at'] . ' UTC') < time() + 60) { $blockers[] = 'Scheduled time must be at least 1 minute in the future.'; }
        $samples = [];
        $stats = AudienceService::scan($tid, $c, function ($contact, $text, $a) use (&$samples) {
            if (count($samples) < 5) { $samples[] = ['phone' => $contact['phone_e164'], 'text' => $text, 'a' => $a]; }
        });
        if ($stats['eligible'] === 0) { $blockers[] = 'No eligible recipients (opted-in, not suppressed, all variables resolved).'; }
        $prov = Providers::status($tid, 'sms');
        if (!$prov['ok']) { $blockers[] = $prov['message']; }
        if ($sb = SubscriptionService::launchBlocker($tid)) { $blockers[] = $sb; }
        $est = Pricing::sms($tid, $stats['segments']);
        $wallet = Billing::wallet($tid);
        if ($est === null) { $blockers[] = 'No active SMS rate card. Ask the platform administrator to configure pricing.'; }
        elseif ($est['charged'] && $est['total'] > $wallet['available']) {
            $blockers[] = 'Insufficient wallet balance: this campaign costs ' . Money::fmt($est['total']) . ' but only ' . Money::fmt(max(0, $wallet['available'])) . ' is available. Top up first.';
        }
        return ['blockers' => $blockers, 'stats' => $stats, 'samples' => $samples, 'provider' => $prov, 'est' => $est, 'wallet' => $wallet,
                'rate' => $est['unit_price'] ?? null, 'cost' => $est['total'] ?? null,
                'token' => self::token($c, $stats['eligible'], $stats['segments'], (int) ($est['unit_price'] ?? 0))];
    }

    /** Snapshot recipients and enqueue. Requires the preflight token the user confirmed. */
    public static function launch(int $tid, int $id, string $token, ?int $uid): ?string
    {
        $c = self::find($tid, $id);
        if (!$c || $c['status'] !== 'draft') { return 'Only draft campaigns can be launched.'; }
        $pf = self::preflight($tid, $c);
        if ($pf['blockers']) { return 'Cannot launch: ' . $pf['blockers'][0]; }
        if (!hash_equals($pf['token'], $token)) { return 'The audience or cost changed since you reviewed it. Review and confirm again.'; }
        $when = $c['scheduled_at'];
        try {
            Database::tx(function () use ($tid, $id, $c, $pf, $when, $uid) {
                $claim = Database::run("UPDATE campaigns SET status=?, launched_at=NOW(), total_recipients=?, total_segments=?, est_cost_units=?, excluded=?, unit_price_units=?, billing_mode=?
                    WHERE id=? AND tenant_id=? AND status='draft'",
                    [$when ? 'scheduled' : 'queued', $pf['stats']['eligible'], $pf['stats']['segments'], (int) $pf['cost'], json_encode($pf['stats']['excluded']),
                     (int) $pf['est']['unit_price'], $pf['est']['mode'], $id, $tid]);
                if ($claim !== 1) { throw new \RuntimeException('Campaign was already launched.'); }
                if ($pf['est']['charged'] && ($err = Billing::reserve($tid, $id, (int) $pf['est']['total']))) { throw new \RuntimeException($err); }
                $pdo = Database::pdo();
                $r = $pdo->prepare("INSERT INTO campaign_recipients (tenant_id,campaign_id,contact_id,phone_e164,channel,body,encoding,segments,status,provider) VALUES (?,?,?,?, 'sms',?,?,?, 'queued', ?)");
                $q = $pdo->prepare("INSERT INTO message_queue (tenant_id,campaign_id,recipient_id,channel,available_at,idempotency_key) VALUES (?,?,?, 'sms', COALESCE(?, NOW()), ?)");
                $provider = Providers::mode() === 'test' ? 'test' : 'zambox';
                AudienceService::scan($tid, $c, function ($contact, $text, $a) use ($r, $q, $tid, $id, $when, $provider) {
                    $r->execute([$tid, $id, $contact['id'], $contact['phone_e164'], $text, $a['encoding'], $a['segments'], $provider]);
                    $q->execute([$tid, $id, (int) Database::pdo()->lastInsertId(), $when, self::uuid()]);
                });
                Audit::log('campaign.launched', 'campaign', $id, ['recipients' => $pf['stats']['eligible'], 'segments' => $pf['stats']['segments']], $tid, $uid);
            });
        } catch (\Throwable $e) { return $e instanceof \RuntimeException ? $e->getMessage() : 'Launch failed; nothing was queued. ' . (Env::isLocal() ? $e->getMessage() : ''); }
        return null;
    }

    public static function uuid(): string
    {
        $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    public static function pause(int $tid, int $id): bool
    {
        return Database::run("UPDATE campaigns SET status='paused' WHERE id=? AND tenant_id=? AND status IN ('scheduled','queued','processing')", [$id, $tid]) === 1;
    }

    public static function resume(int $tid, int $id): bool
    {
        return Database::run("UPDATE campaigns SET status=IF(scheduled_at IS NOT NULL AND scheduled_at>NOW(),'scheduled','queued')
            WHERE id=? AND tenant_id=? AND status='paused'", [$id, $tid]) === 1;
    }

    /** Cancel everything not yet handed to a provider. Already-submitted messages cannot be recalled. */
    public static function cancel(int $tid, int $id): bool
    {
        return (bool) Database::tx(function () use ($tid, $id) {
            if (Database::run("UPDATE campaigns SET status='cancelled', completed_at=NOW() WHERE id=? AND tenant_id=? AND status IN ('scheduled','queued','processing','paused')", [$id, $tid]) !== 1) { return false; }
            Database::run("UPDATE campaign_recipients r JOIN message_queue q ON q.recipient_id=r.id SET r.status='cancelled', q.status='cancelled', q.processed_at=NOW()
                WHERE q.campaign_id=? AND q.status='pending'", [$id]);
            return true;
        }) && (QueueService::finalize($id) ?? true);
    }

    public static function duplicate(int $tid, int $id, ?int $uid): ?int
    {
        $c = self::find($tid, $id);
        if (!$c) { return null; }
        return Database::insert("INSERT INTO campaigns (tenant_id,name,channel,body,template_id,group_ids,created_by) VALUES (?,?,?,?,?,?,?)",
            [$tid, mb_substr('Copy of ' . $c['name'], 0, 150), $c['channel'], $c['body'], $c['template_id'], $c['group_ids'], $uid]);
    }

    public static function delete(int $tid, int $id): bool
    {
        return Database::run("DELETE FROM campaigns WHERE id=? AND tenant_id=? AND status='draft'", [$id, $tid]) === 1;
    }

    public static function counts(int $tid, int $id): array
    {
        $out = [];
        foreach (Database::all("SELECT status, COUNT(*) n, COALESCE(SUM(segments),0) seg FROM campaign_recipients WHERE campaign_id=? AND tenant_id=? GROUP BY status", [$id, $tid]) as $r) {
            $out[$r['status']] = ['n' => (int) $r['n'], 'seg' => (int) $r['seg']];
        }
        return $out;
    }
}
