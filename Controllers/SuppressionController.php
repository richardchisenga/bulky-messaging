<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\Audit;

final class SuppressionController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid(); $page = $this->page(); $per = 50; $off = ($page - 1) * $per;
        $total = (int) Database::one("SELECT COUNT(*) c FROM suppression_list WHERE tenant_id=?", [$tid])['c'];
        $this->show('suppression/index', ['title' => 'Suppression list', 'total' => $total, 'page' => $page, 'per' => $per,
            'rows' => Database::all("SELECT id,phone_e164,reason,created_at FROM suppression_list WHERE tenant_id=? ORDER BY id DESC LIMIT $per OFFSET $off", [$tid])]);
    }

    public function remove(string $id): void
    {
        $tid = $this->tid(); $reason = trim((string) ($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 5) { $this->go('/suppression', 'Give a reason (at least 5 characters) for removing a number.', 'error'); }
        $row = Database::one("SELECT phone_e164 FROM suppression_list WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        if (!$row) { $this->go('/suppression', 'Not found.', 'error'); }
        Database::run("DELETE FROM suppression_list WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        Audit::log('suppression.removed', 'suppression', (int) $id, ['phone' => $row['phone_e164'], 'reason' => mb_substr($reason, 0, 190)]);
        $this->go('/suppression', 'Removed. The contact stays opted out until new consent is recorded.');
    }
}
