<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Database;
use App\Services\ContactService;

final class MessageController extends Controller
{
    public function history(): void
    {
        $tid = $this->tid(); $page = $this->page(); $per = 50; $off = ($page - 1) * $per;
        $w = ['r.tenant_id=?']; $p = [$tid];
        if (in_array($_GET['status'] ?? '', ['queued','submitted','sent','delivered','read','failed','rejected','cancelled'], true)) { $w[] = 'r.status=?'; $p[] = $_GET['status']; }
        if ((int) ($_GET['campaign_id'] ?? 0) > 0) { $w[] = 'r.campaign_id=?'; $p[] = (int) $_GET['campaign_id']; }
        $q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $w[] = 'r.phone_e164 LIKE ?'; $p[] = ContactService::like($q); }
        $where = implode(' AND ', $w);
        $total = (int) Database::one("SELECT COUNT(*) n FROM campaign_recipients r WHERE $where", $p)['n'];
        $rows = Database::all("SELECT r.*, c.name AS campaign FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id WHERE $where ORDER BY r.id DESC LIMIT $per OFFSET $off", $p);
        $this->show('messages/history', ['title' => 'Message history', 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'q' => $_GET]);
    }
}
