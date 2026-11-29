<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\{Audit, Billing, CampaignService, Money, PaymentService, Settings};

/** Minimal platform billing console (Phase 5). The full super-admin dashboard comes in Phase 6. */
final class AdminBillingController extends Controller
{
    public function index(): void
    {
        $this->show('admin/billing', ['title' => 'Platform billing',
            'pending' => Database::all("SELECT p.*, t.name tenant FROM payment_requests p JOIN tenants t ON t.id=p.tenant_id WHERE p.status='pending' ORDER BY p.id"),
            'recent' => Database::all("SELECT p.*, t.name tenant FROM payment_requests p JOIN tenants t ON t.id=p.tenant_id WHERE p.status<>'pending' ORDER BY p.id DESC LIMIT 20"),
            'tenants' => Database::all("SELECT t.id,t.name,t.status,t.provider_mode,COALESCE(w.balance_units,0) bal,COALESCE(w.reserved_units,0) res,p.name plan,s.status sub_status
                FROM tenants t LEFT JOIN wallets w ON w.tenant_id=t.id LEFT JOIN subscriptions s ON s.tenant_id=t.id LEFT JOIN plans p ON p.id=s.plan_id ORDER BY t.id DESC LIMIT 100"),
            'plans' => Database::all("SELECT * FROM plans ORDER BY sort"),
            'set' => ['mtn' => Settings::get('pay_mtn_number'), 'airtel' => Settings::get('pay_airtel_number'), 'name' => Settings::get('pay_account_name'),
                      'trial' => Settings::get('trial_days', '14'), 'grace' => Settings::get('grace_days', '7'), 'refund' => Settings::get('refund_on_provider_failure', '1'),
                      'markup' => sprintf('%d.%02d', intdiv(\App\Services\Pricing::markupBp(0), 100), \App\Services\Pricing::markupBp(0) % 100)],
            'rates' => Database::all("SELECT * FROM rate_cards WHERE active=1 ORDER BY channel, min_units")]);
    }

    public function approve(string $id): void
    {
        $err = PaymentService::approve((int) $id, (int) Auth::id(), (string) ($_POST['note'] ?? ''));
        $this->go('/admin/billing', $err ?? 'Approved and credited.', $err ? 'error' : 'success');
    }

    public function reject(string $id): void
    {
        $ok = PaymentService::reject((int) $id, (int) Auth::id(), (string) ($_POST['note'] ?? ''));
        $this->go('/admin/billing', $ok ? 'Rejected.' : 'Give a reason (3+ characters) for rejecting.', $ok ? 'success' : 'error');
    }

    public function proof(string $id): void
    {
        $r = Database::one("SELECT proof_path FROM payment_requests WHERE id=?", [(int) $id]);
        WalletController::serveProof($r['proof_path'] ?? null);
    }

    public function adjust(): void
    {
        $tid = (int) ($_POST['tenant_id'] ?? 0); $units = Money::parse((string) ($_POST['amount'] ?? '')); $reason = trim((string) ($_POST['reason'] ?? ''));
        $type = ($_POST['type'] ?? '') === 'promotional_credit' ? 'promotional_credit' : 'administrative_adjustment';
        $credit = ($_POST['direction'] ?? 'credit') !== 'debit';
        if (!Database::one("SELECT 1 FROM tenants WHERE id=?", [$tid]) || !$units || mb_strlen($reason) < 5) { $this->go('/admin/billing', 'Choose a tenant, a valid amount and give a reason (5+ characters).', 'error'); }
        if ($type === 'promotional_credit' && !$credit) { $this->go('/admin/billing', 'Promotional credits can only add funds.', 'error'); }
        $ref = 'adj:' . CampaignService::uuid();
        $r = Billing::apply($tid, $type, $credit ? $units : -$units, 0, $ref, $reason, Auth::id());
        if ($r['ok']) { Audit::log('wallet.adjusted', 'tenant', $tid, ['type' => $type, 'units' => $credit ? $units : -$units, 'reason' => mb_substr($reason, 0, 190)], $tid); }
        $this->go('/admin/billing', $r['ok'] ? 'Wallet adjusted and audited.' : $r['error'], $r['ok'] ? 'success' : 'error');
    }

    public function settings(): void
    {
        $pct = trim((string) ($_POST['markup'] ?? ''));
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $pct, $m)) { $this->go('/admin/billing', 'Markup must be a percentage like 25 or 12.5.', 'error'); }
        $bp = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        $trial = max(0, min(90, (int) ($_POST['trial_days'] ?? 14))); $grace = max(0, min(60, (int) ($_POST['grace_days'] ?? 7)));
        Database::tx(function () use ($bp) { Database::run("UPDATE pricing_rules SET active=0 WHERE tenant_id IS NULL AND channel='sms'"); Database::run("INSERT INTO pricing_rules (tenant_id,channel,markup_bp) VALUES (NULL,'sms',?)", [$bp]); });
        foreach (['pay_mtn_number' => 'mtn', 'pay_airtel_number' => 'airtel', 'pay_account_name' => 'name'] as $k => $f) { \App\Services\Settings::set($k, mb_substr(trim((string) ($_POST[$f] ?? '')), 0, 100)); }
        Settings::set('trial_days', (string) $trial); Settings::set('grace_days', (string) $grace); Settings::set('refund_on_provider_failure', empty($_POST['refund']) ? '0' : '1');
        Audit::log('billing.settings_changed', null, null, ['markup_bp' => $bp]);
        $this->go('/admin/billing', 'Settings saved.');
    }

    public function tenantMode(): void
    {
        $mode = ($_POST['mode'] ?? '') === 'platform' ? 'platform' : 'byok';
        $n = Database::run("UPDATE tenants SET provider_mode=? WHERE id=?", [$mode, (int) ($_POST['tenant_id'] ?? 0)]);
        if ($n) { Audit::log('tenant.provider_mode', 'tenant', (int) $_POST['tenant_id'], ['mode' => $mode]); }
        $this->go('/admin/billing', $n ? 'Provider mode updated.' : 'No change.', $n ? 'success' : 'error');
    }

    public function plan(string $id): void
    {
        $m = Money::parse((string) ($_POST['monthly'] ?? '')); $a = Money::parse((string) ($_POST['annual'] ?? ''));
        $i = fn($k) => max(0, min(100000000, (int) ($_POST[$k] ?? 0)));
        if ($m === null || $a === null) { $this->go('/admin/billing', 'Enter valid prices (e.g. 150 or 150.00).', 'error'); }
        Database::run("UPDATE plans SET monthly_price_units=?, annual_price_units=?, max_contacts=?, max_users=?, max_campaigns_per_month=?, api_access=?, advanced_reports=?, active=? WHERE id=?",
            [$m, $a, $i('max_contacts'), $i('max_users'), $i('max_campaigns'), empty($_POST['api']) ? 0 : 1, empty($_POST['adv']) ? 0 : 1, empty($_POST['active']) ? 0 : 1, (int) $id]);
        Audit::log('plan.updated', 'plan', (int) $id);
        $this->go('/admin/billing', 'Plan updated.');
    }
}
