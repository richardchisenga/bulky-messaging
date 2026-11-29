<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database, Env, Session};
use App\Services\{Audit, ContactService, Mailer, PasswordService, SubscriptionService, AdminStats};

final class AdminController extends Controller
{
    private const TYPES = ['business', 'school', 'church', 'organisation', 'individual', 'other'];

    public function dashboard(): void
    {
        $this->show('admin/dashboard', ['title' => 'Platform overview', 's' => AdminStats::overview(), 'hb' => AdminStats::heartbeats(), 'q' => AdminStats::queue(),
            'money' => Auth::can('platform.billing.manage'), 'ops' => Auth::can('platform.settings.manage')]);
    }

    public function tenants(): void
    {
        $page = $this->page(); $per = 25; $off = ($page - 1) * $per; $q = trim((string) ($_GET['q'] ?? '')); $st = (string) ($_GET['status'] ?? '');
        $w = ['1=1']; $p = [];
        if ($q !== '') { $w[] = '(t.name LIKE ? OR t.id=? OR EXISTS (SELECT 1 FROM users u WHERE u.tenant_id=t.id AND u.email LIKE ?))'; array_push($p, ContactService::like($q), (int) $q, ContactService::like($q)); }
        if (in_array($st, ['active', 'suspended', 'closed'], true)) { $w[] = 't.status=?'; $p[] = $st; }
        $where = implode(' AND ', $w);
        $total = (int) Database::one("SELECT COUNT(*) n FROM tenants t WHERE $where", $p)['n'];
        $rows = Database::all("SELECT t.*, p.name plan, s.status sub_status,
              (SELECT COUNT(*) FROM users u WHERE u.tenant_id=t.id) users, (SELECT COUNT(*) FROM contacts c WHERE c.tenant_id=t.id) contacts,
              (SELECT COUNT(*) FROM campaigns c WHERE c.tenant_id=t.id AND c.status<>'draft') campaigns
            FROM tenants t LEFT JOIN subscriptions s ON s.tenant_id=t.id LEFT JOIN plans p ON p.id=s.plan_id WHERE $where ORDER BY t.id DESC LIMIT $per OFFSET $off", $p);
        $this->show('admin/tenants', ['title' => 'Tenants', 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'q' => $q, 'st' => $st, 'manage' => Auth::can('platform.tenants.manage')]);
    }

    public function view(string $id): void
    {
        $t = Database::one("SELECT * FROM tenants WHERE id=?", [(int) $id]);
        if (!$t) { http_response_code(404); exit('Tenant not found.'); }
        $tid = (int) $t['id']; $money = Auth::can('platform.billing.manage');
        // Support staff get operational context only: no wallet, no credentials (keys are never displayed to anyone).
        $this->show('admin/tenant', ['title' => $t['name'], 't' => $t, 'types' => self::TYPES, 'manage' => Auth::can('platform.tenants.manage'), 'money' => $money,
            'sub' => SubscriptionService::current($tid), 'use' => SubscriptionService::usage($tid),
            'wallet' => $money ? Database::one("SELECT balance_units,reserved_units FROM wallets WHERE tenant_id=?", [$tid]) : null,
            'users' => Database::all("SELECT u.id,u.name,u.email,u.status,u.last_login_at,u.email_verified_at,(SELECT r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id LIMIT 1) role FROM users u WHERE u.tenant_id=? ORDER BY u.id", [$tid]),
            'campaigns' => Database::all("SELECT id,name,status,total_recipients,created_at FROM campaigns WHERE tenant_id=? ORDER BY id DESC LIMIT 10", [$tid]),
            'msgs' => Database::all("SELECT status, COUNT(*) n FROM campaign_recipients WHERE tenant_id=? AND created_at > (NOW() - INTERVAL 30 DAY) GROUP BY status", [$tid]),
            'prov' => Database::one("SELECT key_hint,status,last_test_ok_at,verified_send_at,last_error FROM provider_accounts WHERE tenant_id=? AND provider='zambox'", [$tid]),
            'audit' => Database::all("SELECT a.action,a.created_at,a.ip,u.email FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.tenant_id=? ORDER BY a.id DESC LIMIT 25", [$tid])]);
    }

    public function form(): void { $this->show('admin/tenant-new', ['title' => 'Create tenant', 'types' => self::TYPES, 'old' => [], 'err' => '']); }

    public function create(): void
    {
        $in = array_map(fn($v) => is_string($v) ? trim($v) : '', $_POST); $email = strtolower($in['email'] ?? '');
        $err = match (true) {
            mb_strlen($in['business_name'] ?? '') < 2 => 'Enter the business name.',
            !in_array($in['business_type'] ?? '', self::TYPES, true) => 'Choose a business type.',
            mb_strlen($in['name'] ?? '') < 2 => 'Enter the owner\'s name.',
            !filter_var($email, FILTER_VALIDATE_EMAIL) => 'Enter a valid owner email.',
            (bool) Database::one("SELECT 1 FROM users WHERE email=?", [$email]) => 'That email is already registered.',
            default => '',
        };
        if ($err) { $this->show('admin/tenant-new', ['title' => 'Create tenant', 'types' => self::TYPES, 'old' => $in, 'err' => $err]); return; }
        [$tid, $uid] = Database::tx(function () use ($in, $email) {
            $tid = Database::insert("INSERT INTO tenants (name,business_type) VALUES (?,?)", [$in['business_name'], $in['business_type']]);
            $uid = Database::insert("INSERT INTO users (tenant_id,name,email,password_hash) VALUES (?,?,?,?)", [$tid, $in['name'], $email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
            Database::run("INSERT INTO user_roles (user_id,role_id) SELECT ?, id FROM roles WHERE code='tenant_owner'", [$uid]);
            return [$tid, $uid];
        });
        SubscriptionService::ensure($tid);
        Audit::log('tenant.created_by_admin', 'tenant', $tid, [], $tid);
        $sent = Mailer::send($email, 'Your RYICHIE BULK MESSENGER account', "Hello {$in['name']},\n\nAn account was created for {$in['business_name']}. Set your password (valid 48 hours):\n" . PasswordService::link(PasswordService::issue($uid, 48)) . "\n\nRYICHIE TECH");
        $this->go('/admin/tenants/' . $tid, $sent ? 'Tenant created; the owner was emailed a link to set their password.' : 'Tenant created, but the email could not be sent. The owner can use "Forgot password".', $sent ? 'success' : 'error');
    }

    public function update(string $id): void
    {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 190); $type = (string) ($_POST['business_type'] ?? '');
        if (mb_strlen($name) < 2 || !in_array($type, self::TYPES, true)) { $this->go('/admin/tenants/' . (int) $id, 'Enter a valid name and type.', 'error'); }
        Database::run("UPDATE tenants SET name=?, business_type=? WHERE id=?", [$name, $type, (int) $id]);
        Audit::log('tenant.updated', 'tenant', (int) $id, [], (int) $id);
        $this->go('/admin/tenants/' . (int) $id, 'Saved.');
    }

    public function status(string $id): void
    {
        $act = $_POST['action'] ?? ''; $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!in_array($act, ['suspend', 'activate'], true)) { $this->go('/admin/tenants/' . (int) $id, 'Invalid action.', 'error'); }
        if ($act === 'suspend' && mb_strlen($reason) < 5) { $this->go('/admin/tenants/' . (int) $id, 'Give a reason (5+ characters) for suspending.', 'error'); }
        $n = Database::run("UPDATE tenants SET status=? WHERE id=?", [$act === 'suspend' ? 'suspended' : 'active', (int) $id]);
        if ($n) { Audit::log('tenant.' . ($act === 'suspend' ? 'suspended' : 'activated'), 'tenant', (int) $id, ['reason' => mb_substr($reason, 0, 190)], (int) $id); }
        $this->go('/admin/tenants/' . (int) $id, $n ? ($act === 'suspend' ? 'Suspended. Users are signed out and queued messages are held.' : 'Activated.') : 'No change.', $n ? 'success' : 'error');
    }
}
