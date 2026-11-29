<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Database, Env};
use App\Services\{Audit, AdminStats, ContactService, Settings};

final class AdminSystemController extends Controller
{
    public function index(): void
    {
        $db = Database::one("SELECT VERSION() v")['v'] ?? '?';
        $sizes = Database::all("SELECT table_name t, table_rows r, ROUND((data_length+index_length)/1048576,1) mb FROM information_schema.tables WHERE table_schema=DATABASE() ORDER BY (data_length+index_length) DESC LIMIT 8");
        $dir = Env::get('BACKUP_DIR'); $backup = null;
        if ($dir && is_dir($dir)) { $m = 0; foreach (glob(rtrim($dir, '/') . '/*') ?: [] as $f) { $m = max($m, (int) @filemtime($f)); } $backup = $m ?: 0; }
        $this->show('admin/system', ['title' => 'System', 'hb' => AdminStats::heartbeats(), 'q' => AdminStats::queue(), 'dbv' => $db, 'sizes' => $sizes, 'backup' => $backup, 'backup_dir' => (bool) $dir,
            'mig' => Database::one("SELECT name, applied_at FROM schema_migrations ORDER BY applied_at DESC, name DESC LIMIT 1"), 'mode' => \App\Integrations\Providers::mode(),
            'set' => ['maintenance' => Settings::get('maintenance', '0'), 'msg' => Settings::get('maintenance_message'), 'company' => Settings::get('company_name'), 'address' => Settings::get('company_address'), 'email' => Settings::get('support_email')],
            'failed' => Database::all("SELECT q.id,q.tenant_id,q.last_error,q.attempts,q.processed_at FROM message_queue q WHERE q.status='failed' ORDER BY q.id DESC LIMIT 10"),
            'php_log' => is_file(dirname(__DIR__, 2) . '/storage/logs/php-error.log') ? filesize(dirname(__DIR__, 2) . '/storage/logs/php-error.log') : 0]);
    }

    public function settings(): void
    {
        $email = trim((string) ($_POST['support_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $this->go('/admin/system', 'Invalid support email.', 'error'); }
        $on = !empty($_POST['maintenance']) ? '1' : '0';
        Settings::set('maintenance', $on); Settings::set('maintenance_message', mb_substr(trim((string) ($_POST['maintenance_message'] ?? '')), 0, 300));
        Settings::set('company_name', mb_substr(trim((string) ($_POST['company_name'] ?? '')), 0, 120)); Settings::set('company_address', mb_substr(trim((string) ($_POST['company_address'] ?? '')), 0, 300));
        Settings::set('support_email', $email);
        Audit::log('system.settings_changed', null, null, ['maintenance' => $on]);
        $this->go('/admin/system', $on === '1' ? 'Saved. Maintenance mode is ON: only platform staff can use the site.' : 'Saved.');
    }

    public function audit(): void
    {
        $page = $this->page(); $per = 50; $off = ($page - 1) * $per; $w = ['1=1']; $p = [];
        if (($a = trim((string) ($_GET['action'] ?? ''))) !== '') { $w[] = 'a.action LIKE ?'; $p[] = ContactService::like($a); }
        if ((int) ($_GET['tenant_id'] ?? 0) > 0) { $w[] = 'a.tenant_id=?'; $p[] = (int) $_GET['tenant_id']; }
        $where = implode(' AND ', $w);
        $total = (int) Database::one("SELECT COUNT(*) n FROM audit_logs a WHERE $where", $p)['n'];
        $this->show('admin/audit', ['title' => 'Audit and security log', 'total' => $total, 'page' => $page, 'per' => $per, 'q' => $_GET,
            'rows' => Database::all("SELECT a.*, u.email FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id WHERE $where ORDER BY a.id DESC LIMIT $per OFFSET $off", $p),
            'fails' => Database::all("SELECT ip, COUNT(*) n, COUNT(DISTINCT email) emails, MAX(created_at) last FROM login_attempts WHERE success=0 AND created_at > (NOW() - INTERVAL 24 HOUR) GROUP BY ip ORDER BY n DESC LIMIT 10"),
            'recent_fail' => Database::all("SELECT email, ip, created_at FROM login_attempts WHERE success=0 ORDER BY id DESC LIMIT 15")]);
    }
}
