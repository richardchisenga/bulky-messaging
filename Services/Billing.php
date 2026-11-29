<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

/**
 * Wallet engine. Every balance change is one INSERT into the append-only ledger plus the cached wallet row, done in a
 * single transaction under a row lock. A (tenant, reference) pair can only be applied once, which makes every
 * operation safe to retry. The internal wallet is NOT money held at Zambox.
 */
final class Billing
{
    /** Pure invariant check. @return ?string error */
    public static function check(int $balance, int $reserved): ?string
    {
        if ($balance < 0) { return 'Insufficient wallet balance.'; }
        if ($reserved < 0) { return 'Reservation would go negative.'; }
        if ($reserved > $balance) { return 'Insufficient available balance (funds are reserved for campaigns).'; }
        return null;
    }

    public static function wallet(int $tid): array
    {
        Database::run("INSERT IGNORE INTO wallets (tenant_id) VALUES (?)", [$tid]);
        $w = Database::one("SELECT * FROM wallets WHERE tenant_id=?", [$tid]);
        $w['available'] = (int) $w['balance_units'] - (int) $w['reserved_units'];
        return $w;
    }

    /** @return array{ok:bool,duplicate?:bool,error?:string} */
    public static function apply(int $tid, string $type, int $dBal, int $dRes, string $ref, string $desc = '', ?int $uid = null, ?int $cid = null, ?int $rid = null): array
    {
        return Database::tx(function () use ($tid, $type, $dBal, $dRes, $ref, $desc, $uid, $cid, $rid) {
            Database::run("INSERT IGNORE INTO wallets (tenant_id) VALUES (?)", [$tid]);
            $w = Database::one("SELECT balance_units,reserved_units FROM wallets WHERE tenant_id=? FOR UPDATE", [$tid]);
            if (Database::one("SELECT id FROM wallet_transactions WHERE tenant_id=? AND reference=?", [$tid, $ref])) { return ['ok' => true, 'duplicate' => true]; }
            $nb = (int) $w['balance_units'] + $dBal; $nr = (int) $w['reserved_units'] + $dRes;
            if ($err = self::check($nb, $nr)) { return ['ok' => false, 'error' => $err]; }
            Database::run("INSERT INTO wallet_transactions (tenant_id,type,balance_delta,reserved_delta,balance_after,reserved_after,reference,description,campaign_id,recipient_id,created_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)", [$tid, $type, $dBal, $dRes, $nb, $nr, $ref, mb_substr($desc, 0, 255), $cid, $rid, $uid]);
            Database::run("UPDATE wallets SET balance_units=?, reserved_units=? WHERE tenant_id=?", [$nb, $nr, $tid]);
            return ['ok' => true, 'duplicate' => false];
        });
    }

    public static function credit(int $tid, string $type, int $units, string $ref, string $desc, ?int $uid = null): array
    {
        return $units > 0 ? self::apply($tid, $type, $units, 0, $ref, $desc, $uid) : ['ok' => false, 'error' => 'Amount must be positive.'];
    }

    public static function debit(int $tid, string $type, int $units, string $ref, string $desc, ?int $uid = null): array
    {
        return $units > 0 ? self::apply($tid, $type, -$units, 0, $ref, $desc, $uid) : ['ok' => false, 'error' => 'Amount must be positive.'];
    }

    /** Hold funds for a campaign. Call inside the launch transaction. */
    public static function reserve(int $tid, int $cid, int $units): ?string
    {
        if ($units <= 0) { return null; }
        $r = self::apply($tid, 'campaign_reservation', 0, $units, 'resv:' . $cid, 'Funds reserved for campaign #' . $cid, null, $cid);
        if (!$r['ok']) { return $r['error']; }
        Database::run("INSERT IGNORE INTO wallet_reservations (tenant_id,campaign_id,amount_units) VALUES (?,?,?)", [$tid, $cid, $units]);
        return null;
    }

    public static function hasReservation(int $cid): bool
    {
        return Database::one("SELECT 1 FROM wallet_reservations WHERE campaign_id=? AND status='held'", [$cid]) !== null;
    }

    /** Release whatever was not consumed. Safe to call repeatedly. */
    public static function release(int $cid): void
    {
        Database::tx(function () use ($cid) {
            $r = Database::one("SELECT * FROM wallet_reservations WHERE campaign_id=? AND status='held' FOR UPDATE", [$cid]);
            if (!$r) { return; }
            $left = (int) $r['amount_units'] - (int) $r['consumed_units'];
            if ($left > 0) { self::apply((int) $r['tenant_id'], 'campaign_release', 0, -$left, 'rel:' . $cid, 'Unused reservation released for campaign #' . $cid, null, $cid); }
            Database::run("UPDATE wallet_reservations SET status=? WHERE id=?", [$left > 0 ? 'released' : 'settled', $r['id']]);
        });
    }

    public static function releaseIfTerminal(int $cid): void
    {
        if (Database::one("SELECT 1 FROM campaigns WHERE id=? AND status IN ('completed','partially_completed','failed','cancelled')", [$cid])) { self::release($cid); }
    }

    /** Charge one provider-accepted message from the campaign reservation (platform-managed billing only). */
    public static function settleMessage(int $rid): void
    {
        $r = Database::one("SELECT r.id,r.tenant_id,r.campaign_id,r.segments,r.billing_state,c.unit_price_units,c.billing_mode
            FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id WHERE r.id=?", [$rid]);
        if (!$r || $r['billing_mode'] !== 'platform' || $r['billing_state'] !== 'none') { return; }
        $units = (int) $r['segments'] * (int) $r['unit_price_units'];
        $ok = true;
        if ($units > 0) {
            $res = self::apply((int) $r['tenant_id'], 'sms_usage', -$units, -$units, 'msg:' . $rid, 'SMS ' . $r['segments'] . ' segment(s), campaign #' . $r['campaign_id'], null, (int) $r['campaign_id'], $rid);
            $ok = $res['ok'];
            if ($ok && empty($res['duplicate'])) { Database::run("UPDATE wallet_reservations SET consumed_units=consumed_units+? WHERE campaign_id=?", [$units, $r['campaign_id']]); }
        }
        Database::run("UPDATE campaign_recipients SET billing_state=?, cost_units=? WHERE id=? AND billing_state='none'", [$ok ? 'charged' : 'unbilled', $ok ? $units : null, $rid]);
        if (!$ok) { error_log("[billing] message $rid accepted by provider but could not be charged: " . ($res['error'] ?? '?')); }
    }

    /** Credit back a charged message only after the provider itself reported a terminal failure. */
    public static function refundMessage(int $rid): void
    {
        if (Settings::get('refund_on_provider_failure', '1') !== '1') { return; }
        $r = Database::one("SELECT id,tenant_id,campaign_id,cost_units,billing_state FROM campaign_recipients WHERE id=?", [$rid]);
        if (!$r || $r['billing_state'] !== 'charged' || (int) $r['cost_units'] <= 0) { return; }
        $res = self::apply((int) $r['tenant_id'], 'refund', (int) $r['cost_units'], 0, 'refund:' . $rid, 'Refund: provider reported failure', null, (int) $r['campaign_id'], $rid);
        if ($res['ok']) { Database::run("UPDATE campaign_recipients SET billing_state='refunded' WHERE id=?", [$rid]); }
    }
}
