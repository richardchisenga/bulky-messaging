<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\Audit;

final class AdminSupportController extends Controller
{
    public function index(): void
    {
        $st = in_array($_GET['status'] ?? '', ['open', 'pending', 'closed'], true) ? $_GET['status'] : '';
        $this->show('admin/support', ['title' => 'Support tickets', 'st' => $st,
            'rows' => Database::all("SELECT s.*, t.name tenant, (SELECT COUNT(*) FROM support_messages m WHERE m.ticket_id=s.id) msgs FROM support_tickets s JOIN tenants t ON t.id=s.tenant_id " . ($st ? "WHERE s.status=? " : '') . "ORDER BY s.status='closed', s.updated_at DESC LIMIT 100", $st ? [$st] : [])]);
    }

    private function load(string $id): array
    {
        $t = Database::one("SELECT s.*, t.name tenant FROM support_tickets s JOIN tenants t ON t.id=s.tenant_id WHERE s.id=?", [(int) $id]);
        if (!$t) { http_response_code(404); exit('Ticket not found.'); }
        return $t;
    }

    public function view(string $id): void
    {
        $t = $this->load($id);
        $this->show('support/view', ['title' => $t['subject'], 't' => $t, 'back' => '/admin/support', 'action' => '/admin/support/' . $t['id'], 'staff' => true,
            'msgs' => Database::all("SELECT m.*, u.name FROM support_messages m LEFT JOIN users u ON u.id=m.author_id WHERE m.ticket_id=? ORDER BY m.id", [$t['id']])]);
    }

    public function reply(string $id): void
    {
        $t = $this->load($id); $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 5000) { $this->go('/admin/support/' . $t['id'], 'Enter a message (max 5000 characters).', 'error'); }
        Database::tx(function () use ($t, $body) {
            Database::run("INSERT INTO support_messages (ticket_id,author_id,is_staff,body) VALUES (?,?,1,?)", [$t['id'], Auth::id(), $body]);
            Database::run("UPDATE support_tickets SET status='pending' WHERE id=? AND status<>'closed'", [$t['id']]);
        });
        Audit::log('support.replied', 'ticket', (int) $t['id'], [], (int) $t['tenant_id']);
        $this->go('/admin/support/' . $t['id'], 'Reply sent.');
    }

    public function status(string $id): void
    {
        $t = $this->load($id); $s = in_array($_POST['status'] ?? '', ['open', 'pending', 'closed'], true) ? $_POST['status'] : 'open';
        Database::run("UPDATE support_tickets SET status=? WHERE id=?", [$s, $t['id']]);
        $this->go('/admin/support/' . $t['id'], 'Status updated.');
    }
}
