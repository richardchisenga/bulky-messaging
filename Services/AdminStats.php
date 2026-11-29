<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class AdminStats
{
    /** Pure: heartbeat age -> state. */
    public static function workerState(?int $ageSeconds, int $maxAge): string
    {
        return $ageSeconds === null ? 'never' : ($ageSeconds <= $maxAge ? 'ok' : 'stale');
    }

    public static function heartbeats(): array
    {
        $out = [];
        foreach (['worker' => 30, 'poller' => 120] as $name => $max) {
            $r = Database::one("SELECT TIMESTAMPDIFF(SECOND,last_seen,NOW()) age, processed FROM worker_heartbeats WHERE name=?", [$name]);
            $age = $r ? (int) $r['age'] : null;
            $out[$name] = ['age' => $age, 'processed' => $r ? (int) $r['processed'] : 0, 'state' => self::workerState($age, $max)];
        }
        return $out;
    }

    public static function queue(): array
    {
        $q = ['pending' => 0, 'processing' => 0, 'reconcile' => 0, 'failed' => 0];
        foreach (Database::all("SELECT status, COUNT(*) n FROM message_queue WHERE status IN ('pending','processing','reconcile','failed') GROUP BY status") as $r) { $q[$r['status']] = (int) $r['n']; }
        $o = Database::one("SELECT TIMESTAMPDIFF(SECOND, MIN(available_at), NOW()) s FROM message_queue WHERE status='pending' AND available_at <= NOW()");
        $q['oldest_wait_s'] = $o && $o['s'] !== null ? (int) $o['s'] : 0;
        return $q;
    }

    public static function overview(): array
    {
        $c = fn(string $sql) => (int) (Database::one($sql)['c'] ?? 0);
        return [
            'tenants' => $c("SELECT COUNT(*) c FROM tenants"), 'active' => $c("SELECT COUNT(*) c FROM tenants WHERE status='active'"), 'suspended' => $c("SELECT COUNT(*) c FROM tenants WHERE status='suspended'"),
            'users' => $c("SELECT COUNT(*) c FROM users WHERE tenant_id IS NOT NULL"), 'campaigns' => $c("SELECT COUNT(*) c FROM campaigns WHERE status<>'draft'"),
            'processed' => $c("SELECT COUNT(*) c FROM campaign_recipients WHERE status IN ('submitted','sent','delivered','read','failed','rejected')"),
            'delivered' => $c("SELECT COUNT(*) c FROM campaign_recipients WHERE status IN ('delivered','read')"),
            'sms_segments_month' => $c("SELECT COALESCE(SUM(segments),0) c FROM campaign_recipients WHERE channel='sms' AND status<>'cancelled' AND COALESCE(provider,'')<>'test' AND created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')"),
            'topups' => $c("SELECT COALESCE(SUM(amount_units),0) c FROM payment_requests WHERE status='approved'"),
            'subs_revenue' => $c("SELECT COALESCE(SUM(total_units),0) c FROM invoices WHERE type='subscription' AND status='paid'"),
            'usage_gross' => $c("SELECT COALESCE(SUM(-balance_delta),0) c FROM wallet_transactions WHERE type='sms_usage'"),
            'refunds' => $c("SELECT COALESCE(SUM(balance_delta),0) c FROM wallet_transactions WHERE type='refund'"),
            'outstanding' => $c("SELECT COALESCE(SUM(balance_units),0) c FROM wallets"), 'reserved' => $c("SELECT COALESCE(SUM(reserved_units),0) c FROM wallets"),
            'pending_payments' => $c("SELECT COUNT(*) c FROM payment_requests WHERE status='pending'"),
            'open_tickets' => $c("SELECT COUNT(*) c FROM support_tickets WHERE status<>'closed'"),
            'byok_errors' => $c("SELECT COUNT(*) c FROM provider_accounts WHERE tenant_id IS NOT NULL AND status='error'"),
            'platform_account' => Database::one("SELECT status,key_hint,last_test_ok_at,verified_send_at,last_error FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1"),
        ];
    }
}
