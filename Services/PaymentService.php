<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

/** Manual Mobile Money top-ups. A human admin confirms the payment; nothing is auto-credited. A gateway adapter can replace this later. */
final class PaymentService
{
    public const METHODS = ['mtn_momo' => 'MTN Mobile Money', 'airtel_money' => 'Airtel Money'];

    public static function proofDir(int $tid): string
    {
        $d = dirname(__DIR__, 2) . '/storage/proofs/' . $tid;
        if (!is_dir($d)) { mkdir($d, 0750, true); }
        return $d;
    }

    /** @return array{0:?string,1:?string} [relative path, error] */
    public static function storeProof(int $tid, ?array $f): array
    {
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) { return [null, null]; }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) { return [null, 'Proof upload failed.']; }
        if ($f['size'] > 3_145_728) { return [null, 'Proof must be 3 MB or smaller.']; }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'][$mime] ?? null;
        if (!$ext) { return [null, 'Proof must be a JPG, PNG or PDF.']; }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        move_uploaded_file($f['tmp_name'], self::proofDir($tid) . '/' . $name);
        return [$tid . '/' . $name, null];
    }

    public static function create(int $tid, array $in, ?array $file, ?int $uid): ?string
    {
        $method = (string) ($in['method'] ?? '');
        if (!isset(self::METHODS[$method])) { return 'Choose MTN or Airtel.'; }
        $amount = Money::parse((string) ($in['amount'] ?? ''));
        if ($amount === null || $amount < 10000) { return 'Enter an amount of at least K1.'; }
        $phone = Phone::normalize((string) ($in['payer_phone'] ?? ''), ContactService::countryCode($tid));
        if ($phone === null) { return 'Enter the phone number you paid from.'; }
        $ref = trim((string) ($in['transaction_ref'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{4,60}$/', $ref)) { return 'Enter the transaction reference from your payment SMS (letters/numbers, 4–60 characters).'; }
        if (Database::one("SELECT 1 FROM payment_requests WHERE method=? AND transaction_ref=?", [$method, $ref])) { return 'That transaction reference has already been submitted.'; }
        [$path, $err] = self::storeProof($tid, $file);
        if ($err) { return $err; }
        Database::insert("INSERT INTO payment_requests (tenant_id,method,amount_units,payer_phone,transaction_ref,proof_path,created_by) VALUES (?,?,?,?,?,?,?)", [$tid, $method, $amount, $phone, $ref, $path, $uid]);
        Audit::log('payment.requested', 'payment_request', null, ['method' => $method, 'amount_units' => $amount], $tid, $uid);
        return null;
    }

    public static function approve(int $id, int $adminId, string $note): ?string
    {
        try {
            return Database::tx(function () use ($id, $adminId, $note) {
                $p = Database::one("SELECT * FROM payment_requests WHERE id=? FOR UPDATE", [$id]);
                if (!$p || $p['status'] !== 'pending') { return 'Request is not pending.'; }
                $r = Billing::credit((int) $p['tenant_id'], 'manual_topup', (int) $p['amount_units'], 'topup:' . $id, self::METHODS[$p['method']] . ' ref ' . $p['transaction_ref'], $adminId);
                if (!$r['ok']) { throw new \RuntimeException($r['error']); }
                $inv = InvoiceService::issuePaid((int) $p['tenant_id'], 'topup', [['Wallet top-up via ' . self::METHODS[$p['method']] . ' (ref ' . $p['transaction_ref'] . ')', (int) $p['amount_units']]]);
                Database::run("UPDATE payment_requests SET status='approved', reviewed_by=?, reviewed_at=NOW(), review_note=?, invoice_id=? WHERE id=?", [$adminId, mb_substr($note, 0, 255) ?: null, $inv, $id]);
                Audit::log('payment.approved', 'payment_request', $id, ['amount_units' => (int) $p['amount_units']], (int) $p['tenant_id'], $adminId);
                return null;
            });
        } catch (\Throwable $e) { return 'Approval failed; nothing was credited.'; }
    }

    public static function reject(int $id, int $adminId, string $note): bool
    {
        if (mb_strlen(trim($note)) < 3) { return false; }
        $n = Database::run("UPDATE payment_requests SET status='rejected', reviewed_by=?, reviewed_at=NOW(), review_note=? WHERE id=? AND status='pending'", [$adminId, mb_substr($note, 0, 255), $id]);
        if ($n) { Audit::log('payment.rejected', 'payment_request', $id, [], null, $adminId); }
        return $n === 1;
    }
}
