<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};

/** Tenant side: every query is scoped by the session's tenant. Staff side: AdminSupportController. */
final class SupportController extends Controller
{
    public function index(): void
    {
        $this->show('support/index', ['title' => 'Support', 'rows' => Database::all("SELECT * FROM support_tickets WHERE tenant_id=? ORDER BY updated_at DESC LIMIT 100", [$this->tid()])]);
    }

    public function create(): void
    {
        $tid = $this->tid(); $subject = mb_substr(trim((string) ($_POST['subject'] ?? '')), 0, 150); $body = trim((string) ($_POST['body'] ?? ''));
        if (mb_strlen($subject) < 4 || mb_strlen($body) < 10 || mb_strlen($body) > 5000) { $this->go('/support', 'Enter a subject and a message (10–5000 characters).', 'error'); }
        if ((int) Database::one("SELECT COUNT(*) c FROM support_tickets WHERE tenant_id=? AND created_at > (NOW() - INTERVAL 1 HOUR)", [$tid])['c'] >= 5) { $this->go('/support', 'Too many tickets in the last hour. Please wait.', 'error'); }
        $id = Database::tx(function () use ($tid, $subject, $body) {
            $id = Database::insert("INSERT INTO support_tickets (tenant_id,user_id,subject) VALUES (?,?,?)", [$tid, Auth::id(), $subject]);
            Database::run("INSERT INTO support_messages (ticket_id,author_id,is_staff,body) VALUES (?,?,0,?)", [$id, Auth::id(), $body]);
            return $id;
        });
        $this->go('/support/' . $id, 'Ticket opened.');
    }

    private function load(int $tid, string $id): array
    {
        $t = Database::one("SELECT * FROM support_tickets WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        if (!$t) { http_response_code(404); exit('Ticket not found.'); }
        return $t;
    }

    public function view(string $id): void
    {
        $t = $this->load($this->tid(), $id);
        $this->show('support/view', ['title' => $t['subject'], 't' => $t, 'back' => '/support', 'action' => '/support/' . $t['id'], 'staff' => false,
            'msgs' => Database::all("SELECT m.*, u.name FROM support_messages m LEFT JOIN users u ON u.id=m.author_id WHERE m.ticket_id=? ORDER BY m.id", [$t['id']])]);
    }

    public function reply(string $id): void
    {
        $t = $this->load($this->tid(), $id); $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 5000) { $this->go('/support/' . $t['id'], 'Enter a message (max 5000 characters).', 'error'); }
        Database::tx(function () use ($t, $body) {
            Database::run("INSERT INTO support_messages (ticket_id,author_id,is_staff,body) VALUES (?,?,0,?)", [$t['id'], Auth::id(), $body]);
            Database::run("UPDATE support_tickets SET status='open' WHERE id=?", [$t['id']]);
        });
        $this->go('/support/' . $t['id'], 'Reply sent.');
    }

    public function close(string $id): void
    {
        $t = $this->load($this->tid(), $id);
        Database::run("UPDATE support_tickets SET status='closed' WHERE id=? AND tenant_id=?", [$t['id'], $t['tenant_id']]);
        $this->go('/support/' . $t['id'], 'Ticket closed.');
    }
}
