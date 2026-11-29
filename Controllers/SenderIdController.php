<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Database;
use App\Services\{Audit, ProviderAccounts, SenderIdService};

final class SenderIdController extends Controller
{
    public function index(array $errors = [], array $old = []): void
    {
        $tid = $this->tid();
        $this->show('settings/sender-ids', ['title' => 'Sender IDs', 'errors' => $errors, 'old' => $old, 'has_key' => (bool) (ProviderAccounts::own($tid)['api_key_enc'] ?? null),
            'rows' => Database::all("SELECT * FROM sender_ids WHERE tenant_id=? ORDER BY sender_id", [$tid])]);
    }

    private function client(): \App\Integrations\ZamboxClient
    {
        $a = ProviderAccounts::own($this->tid());
        if (!$a || !$a['api_key_enc']) { $this->go('/settings/sender-ids', 'Add your Zambox API key under Integrations first.', 'error'); }
        return ProviderAccounts::client($a);
    }

    public function refresh(): void
    {
        [$ok, $msg] = SenderIdService::sync($this->tid(), $this->client());
        $this->go('/settings/sender-ids', $msg, $ok ? 'success' : 'error');
    }

    public function request(): void
    {
        $tid = $this->tid(); [$p, $e] = SenderIdService::validate($_POST);
        if ($e) { $this->index($e, $_POST); return; }
        $c = $this->client(); $r = $c->requestSenderId($p);
        if (!in_array($r['status'], [200, 201], true)) { $this->go('/settings/sender-ids', SenderIdService::explain($r), 'error'); }
        Audit::log('sender_id.requested', 'sender_id', null, ['sender_id' => $p['senderId']]);
        SenderIdService::sync($tid, $c);
        $this->go('/settings/sender-ids', 'Request submitted. It stays pending until Zambox/the carrier approve it; status below is what the provider reports.');
    }

    public function withdraw(string $id): void
    {
        $tid = $this->tid(); $row = Database::one("SELECT provider_ref FROM sender_ids WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        if (!$row) { $this->go('/settings/sender-ids', 'Not found.', 'error'); }
        $r = $this->client()->withdrawSenderId($row['provider_ref']);
        if ($r['status'] !== 200) { $this->go('/settings/sender-ids', SenderIdService::explain($r), 'error'); }
        Database::run("DELETE FROM sender_ids WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        $this->go('/settings/sender-ids', 'Request withdrawn.');
    }
}
