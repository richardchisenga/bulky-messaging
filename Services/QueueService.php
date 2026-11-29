<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;
use App\Integrations\{Providers, SendResult};

final class QueueService
{
    public const STALE_SECONDS = 300;

    /** Capped exponential backoff with jitter: 30s, 60s, 120s ... max 1h. */
    public static function backoff(int $attempt): int
    {
        return min(3600, 30 * (2 ** max(0, $attempt - 1))) + random_int(0, 10);
    }

    /** Locks stale jobs. If a provider call had started, we cannot know if it was accepted: reconcile, never resend. */
    public static function recoverStale(): int
    {
        $a = Database::run("UPDATE message_queue SET status='pending', locked_at=NULL, locked_by=NULL
            WHERE status='processing' AND locked_at < (NOW() - INTERVAL " . self::STALE_SECONDS . " SECOND) AND submit_started_at IS NULL");
        $b = Database::run("UPDATE message_queue SET status='reconcile', locked_at=NULL, last_error='worker died during provider call; verify with provider before any retry'
            WHERE status='processing' AND locked_at < (NOW() - INTERVAL " . self::STALE_SECONDS . " SECOND) AND submit_started_at IS NOT NULL");
        return $a + $b;
    }

    /**
     * Only when the operator has confirmed Zambox honours Idempotency-Key (ZAMBOX_IDEMPOTENCY_VERIFIED=1): resubmit
     * unconfirmed messages with the SAME key, so a replay returns the original message instead of creating a duplicate.
     * Otherwise 'reconcile' jobs wait for a person to decide (campaign page).
     */
    public static function autoReconcile(): int
    {
        if (\App\Core\Env::get('ZAMBOX_IDEMPOTENCY_VERIFIED') !== '1') { return 0; }
        return Database::run("UPDATE message_queue SET status='pending', available_at=NOW(), locked_at=NULL
            WHERE status='reconcile' AND channel='sms' AND attempts < max_attempts AND submit_started_at < (NOW() - INTERVAL 2 MINUTE)");
    }

    /** Make due scheduled campaigns visible as queued. */
    public static function promoteScheduled(): int
    {
        return Database::run("UPDATE campaigns SET status='queued' WHERE status='scheduled' AND scheduled_at <= NOW()");
    }

    /** @return int[] claimed queue ids */
    public static function claim(string $worker, int $limit = 25): array
    {
        $limit = max(1, min(200, $limit));
        return Database::tx(function () use ($worker, $limit) {
            // Subquery (not JOIN) so row locks apply only to queue rows and workers do not block on campaign rows.
            $ids = array_map('intval', array_column(Database::all(
                "SELECT q.id FROM message_queue q
                 WHERE q.status='pending' AND q.available_at <= NOW()
                   AND q.campaign_id IN (SELECT id FROM campaigns WHERE status IN ('scheduled','queued','processing'))
                 ORDER BY q.available_at, q.id LIMIT $limit FOR UPDATE SKIP LOCKED"), 'id'));
            if ($ids) {
                $in = implode(',', $ids);
                Database::run("UPDATE message_queue SET status='processing', locked_at=NOW(), locked_by=?, attempts=attempts+1, submit_started_at=NULL WHERE id IN ($in)", [$worker]);
            }
            return $ids;
        });
    }

    public static function process(int $queueId): string
    {
        $j = Database::one("SELECT q.*, r.body, r.phone_e164, r.contact_id, r.segments, c.status AS cstatus, c.billing_mode, t.status AS tstatus
            FROM message_queue q JOIN campaign_recipients r ON r.id=q.recipient_id JOIN campaigns c ON c.id=q.campaign_id JOIN tenants t ON t.id=q.tenant_id
            WHERE q.id=? AND q.status='processing'", [$queueId]);
        if (!$j) { return 'gone'; }
        $tid = (int) $j['tenant_id'];

        if ($j['cstatus'] === 'cancelled') { return self::finish($j, 'cancelled', 'cancelled', 'campaign_cancelled', 'Campaign cancelled.'); }
        if ($j['cstatus'] === 'paused' || $j['tstatus'] !== 'active') { return self::release($j, 60, false); }

        // Re-verify consent at send time, not just at launch.
        $ok = $j['contact_id'] !== null && Database::one(
            "SELECT 1 FROM contacts c WHERE c.id=? AND c.tenant_id=? AND c.consent_status='opted_in'
               AND NOT EXISTS (SELECT 1 FROM suppression_list s WHERE s.tenant_id=c.tenant_id AND s.phone_e164=c.phone_e164)", [$j['contact_id'], $tid]);
        if (!$ok) { return self::finish($j, 'cancelled', 'cancelled', 'consent_changed', 'Recipient no longer opted in or is suppressed.'); }

        if (preg_match('/\{\{\s*\w+\s*\}\}/', (string) $j['body'])) {
            return self::finish($j, 'failed', 'rejected', 'unresolved_variable', 'Message contains an unresolved variable.');
        }
        Database::run("UPDATE campaigns SET status='processing' WHERE id=? AND status IN ('queued','scheduled')", [$j['campaign_id']]);

        if ($j['billing_mode'] === 'platform' && !Billing::hasReservation((int) $j['campaign_id'])) {
            return self::finish($j, 'failed', 'failed', 'no_reservation', 'No wallet reservation for this campaign; message not sent.');
        }
        $provider = Providers::resolve($tid, (string) $j['channel']);
        if ($provider === null) { return self::retryOrFail($j, 'provider_not_configured', 'No provider configured for this channel.'); }

        Database::run("UPDATE message_queue SET submit_started_at=NOW() WHERE id=?", [$queueId]);
        try {
            $res = $provider->sendSms((string) $j['phone_e164'], (string) $j['body'], (string) $j['idempotency_key'], ['campaign_id' => (string) $j['campaign_id']]);
        } catch (\Throwable $e) {
            $res = new SendResult(SendResult::AMBIGUOUS, null, 'exception', 'Provider call raised an exception.'); // never log secrets
        }

        switch ($res->outcome) {
            case SendResult::ACCEPTED:
                Database::tx(function () use ($j, $res, $provider) {
                    Database::run("UPDATE campaign_recipients SET status='submitted', provider=?, provider_message_id=?, submitted_at=NOW(), error_code=NULL, error_message=NULL WHERE id=?",
                        [$provider->name(), $res->providerMessageId, $j['recipient_id']]);
                    Database::run("UPDATE message_queue SET status='done', provider_message_id=?, processed_at=NOW(), locked_at=NULL, last_error=NULL WHERE id=?", [$res->providerMessageId, $j['id']]);
                    Database::run("INSERT INTO message_events (tenant_id,recipient_id,status,detail) VALUES (?,?, 'submitted', ?)", [$j['tenant_id'], $j['recipient_id'], 'accepted by ' . $provider->name()]);
                });
                try { Billing::settleMessage((int) $j['recipient_id']); } catch (\Throwable $e) { error_log('[billing] settle ' . $j['recipient_id'] . ': ' . $e->getMessage()); }
                $r = 'submitted'; break;
            case SendResult::PERM_FAIL:
                $r = self::finish($j, 'failed', 'rejected', (string) $res->errorCode, (string) $res->errorMessage); break;
            case SendResult::TEMP_FAIL:
                $r = self::retryOrFail($j, (string) $res->errorCode, (string) $res->errorMessage); break;
            default:
                Database::run("UPDATE message_queue SET status='reconcile', locked_at=NULL, last_error=? WHERE id=?", [mb_substr((string) $res->errorMessage, 0, 255), $j['id']]);
                $r = 'reconcile';
        }
        self::finalize((int) $j['campaign_id']);
        return $r;
    }

    private static function finish(array $j, string $queueStatus, string $rcptStatus, string $code, string $msg): string
    {
        Database::tx(function () use ($j, $queueStatus, $rcptStatus, $code, $msg) {
            Database::run("UPDATE message_queue SET status=?, processed_at=NOW(), locked_at=NULL, last_error=? WHERE id=?", [$queueStatus, mb_substr($msg, 0, 255), $j['id']]);
            Database::run("UPDATE campaign_recipients SET status=?, error_code=?, error_message=? WHERE id=?", [$rcptStatus, mb_substr($code, 0, 60), mb_substr($msg, 0, 255), $j['recipient_id']]);
        });
        self::finalize((int) $j['campaign_id']);
        return $rcptStatus;
    }

    private static function release(array $j, int $delay, bool $countAttempt): string
    {
        Database::run("UPDATE message_queue SET status='pending', locked_at=NULL, available_at=NOW() + INTERVAL $delay SECOND, attempts=GREATEST(0, attempts-?) WHERE id=?", [$countAttempt ? 0 : 1, $j['id']]);
        return 'released';
    }

    private static function retryOrFail(array $j, string $code, string $msg): string
    {
        if ((int) $j['attempts'] >= (int) $j['max_attempts']) {
            return self::finish($j, 'failed', 'failed', $code ?: 'max_attempts', 'Gave up after ' . $j['attempts'] . ' attempts: ' . $msg);
        }
        Database::run("UPDATE message_queue SET status='pending', locked_at=NULL, submit_started_at=NULL, available_at=NOW() + INTERVAL ? SECOND, last_error=? WHERE id=?",
            [self::backoff((int) $j['attempts']), mb_substr($code . ': ' . $msg, 0, 255), $j['id']]);
        return 'retry';
    }

    /** Close a campaign once nothing is waiting. "completed" means all messages were SUBMITTED to the provider, not delivered. */
    public static function finalize(int $campaignId): void
    {
        $open = (int) Database::one("SELECT COUNT(*) c FROM message_queue WHERE campaign_id=? AND status IN ('pending','processing','reconcile')", [$campaignId])['c'];
        if ($open > 0) { return; }
        $r = Database::one("SELECT SUM(status IN ('failed','rejected')) bad, SUM(status IN ('submitted','sent','delivered','read')) good FROM campaign_recipients WHERE campaign_id=?", [$campaignId]);
        $bad = (int) $r['bad']; $good = (int) $r['good'];
        $new = $bad === 0 ? ($good > 0 ? 'completed' : null) : ($good === 0 ? 'failed' : 'partially_completed');
        if ($new) {
            $changed = Database::run("UPDATE campaigns SET status=?, completed_at=NOW() WHERE id=? AND status IN ('queued','processing','scheduled')", [$new, $campaignId]);
            if ($changed > 0) {
                $c = Database::one("SELECT tenant_id,created_by,name FROM campaigns WHERE id=?", [$campaignId]);
                if ($c) {
                    NotificationService::create((int)$c['tenant_id'], $c['created_by'] ? (int)$c['created_by'] : null,
                        'campaign_'.$new, 'Campaign '.str_replace('_',' ',$new),
                        'Campaign "'.$c['name'].'" has finished with status: '.$new.'.', '/campaigns/'.$campaignId);
                }
            }
        }
        Billing::releaseIfTerminal($campaignId);
    }

    public static function heartbeat(string $name, int $processed): void
    {
        Database::run("INSERT INTO worker_heartbeats (name,last_seen,processed,pid) VALUES (?,NOW(),?,?) ON DUPLICATE KEY UPDATE last_seen=NOW(), processed=processed+VALUES(processed), pid=VALUES(pid)",
            [$name, $processed, getmypid() ?: null]);
    }
}
