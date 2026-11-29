<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\{Billing, PaymentService, Settings};

final class WalletController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid(); $page = $this->page(); $per = 25; $off = ($page - 1) * $per;
        $total = (int) Database::one("SELECT COUNT(*) n FROM wallet_transactions WHERE tenant_id=?", [$tid])['n'];
        $this->show('wallet/index', ['title' => 'Wallet', 'w' => Billing::wallet($tid), 'total' => $total, 'page' => $page, 'per' => $per,
            'rows' => Database::all("SELECT * FROM wallet_transactions WHERE tenant_id=? ORDER BY id DESC LIMIT $per OFFSET $off", [$tid])]);
    }

    public function topup(): void
    {
        $tid = $this->tid();
        $this->show('wallet/topup', ['title' => 'Top up', 'pay' => ['mtn_momo' => Settings::get('pay_mtn_number'), 'airtel_money' => Settings::get('pay_airtel_number')],
            'name' => Settings::get('pay_account_name'), 'rows' => Database::all("SELECT * FROM payment_requests WHERE tenant_id=? ORDER BY id DESC LIMIT 30", [$tid])]);
    }

    public function topupSubmit(): void
    {
        $err = PaymentService::create($this->tid(), $_POST, $_FILES['proof'] ?? null, Auth::id());
        $this->go('/wallet/topup', $err ?? 'Payment submitted. Your wallet is credited after an administrator confirms the payment.', $err ? 'error' : 'success');
    }

    /** Private file: served only through this authenticated, tenant-scoped action. */
    public static function serveProof(?string $rel): never
    {
        $base = realpath(dirname(__DIR__, 2) . '/storage/proofs');
        $f = $rel ? realpath($base . '/' . $rel) : false;
        if (!$f || !str_starts_with($f, $base . DIRECTORY_SEPARATOR)) { http_response_code(404); exit('Not found'); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f);
        header('Content-Type: ' . (in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true) ? $mime : 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff'); header('Content-Disposition: inline'); readfile($f); exit;
    }

    public function proof(string $id): void
    {
        $r = Database::one("SELECT proof_path FROM payment_requests WHERE id=? AND tenant_id=?", [(int) $id, $this->tid()]);
        self::serveProof($r['proof_path'] ?? null);
    }

    public function invoices(): void
    {
        $this->show('wallet/invoices', ['title' => 'Invoices', 'rows' => Database::all("SELECT * FROM invoices WHERE tenant_id=? ORDER BY id DESC LIMIT 100", [$this->tid()])]);
    }

    public function invoice(string $id): void
    {
        $tid = $this->tid(); $i = Database::one("SELECT * FROM invoices WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        if (!$i) { http_response_code(404); exit('Not found'); }
        $this->show('wallet/invoice', ['title' => $i['number'], 'i' => $i, 'items' => Database::all("SELECT * FROM invoice_items WHERE invoice_id=?", [$i['id']]),
            't' => Database::one("SELECT name FROM tenants WHERE id=?", [$tid])]);
    }
}
