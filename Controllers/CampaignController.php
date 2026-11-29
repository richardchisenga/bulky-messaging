<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\{Audit, CampaignService, Csv, TemplateService};

final class CampaignController extends Controller
{
    private const STATUSES = ['draft','scheduled','queued','processing','paused','completed','partially_completed','failed','cancelled'];

    public function index(): void
    {
        $tid = $this->tid(); $page = $this->page(); $per = 25; $off = ($page - 1) * $per;
        $st = in_array($_GET['status'] ?? '', self::STATUSES, true) ? $_GET['status'] : '';
        $w = 'tenant_id=?'; $p = [$tid]; if ($st !== '') { $w .= ' AND status=?'; $p[] = $st; }
        $total = (int) Database::one("SELECT COUNT(*) c FROM campaigns WHERE $w", $p)['c'];
        $rows = Database::all("SELECT * FROM campaigns WHERE $w ORDER BY id DESC LIMIT $per OFFSET $off", $p);
        $this->show('campaigns/index', ['title' => 'Campaigns', 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'st' => $st, 'statuses' => self::STATUSES]);
    }

    public function scheduled(): void { $this->go('/campaigns?status=scheduled'); }

    private function formData(int $tid, array $c, array $errors, string $action, string $title): void
    {
        $this->show('campaigns/form', ['title' => $title, 'c' => $c, 'errors' => $errors, 'action' => $action,
            'groups' => Database::all("SELECT g.id,g.name,(SELECT COUNT(*) FROM contact_group_members m WHERE m.group_id=g.id) n FROM contact_groups g WHERE g.tenant_id=? ORDER BY g.name", [$tid]),
            'templates' => Database::all("SELECT id,name,body FROM message_templates WHERE tenant_id=? ORDER BY name", [$tid])]);
    }

    public function form(): void
    {
        $this->formData($this->tid(), ['channel' => 'sms', 'body' => '', 'group_ids' => '[]'], [], '/campaigns', 'Create campaign');
    }

    /** @return array{0:array,1:array} */
    private function input(int $tid): array
    {
        $e = []; $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 150);
        if ($name === '') { $e['name'] = 'Enter a campaign name.'; }
        $gids = $this->ids('group_ids');
        $owned = $gids ? array_map('intval', array_column(Database::all("SELECT id FROM contact_groups WHERE tenant_id=? AND id IN (" . implode(',', array_fill(0, count($gids), '?')) . ")", [$tid, ...$gids]), 'id')) : [];
        if (!$owned) { $e['group_ids'] = 'Select at least one of your groups.'; }
        $tpl = (int) ($_POST['template_id'] ?? 0);
        if ($tpl && !Database::one("SELECT id FROM message_templates WHERE id=? AND tenant_id=?", [$tpl, $tid])) { $tpl = 0; }
        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 1600) { $e['body'] = 'Message is required (max 1600 characters).'; }
        elseif ($bad = TemplateService::unknown($body)) { $e['body'] = 'Unsupported variable(s): ' . implode(', ', $bad); }
        $sched = null; $raw = trim((string) ($_POST['scheduled_at'] ?? ''));
        if ($raw !== '') {
            try { $sched = (new \DateTimeImmutable($raw, new \DateTimeZone('Africa/Lusaka')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
            catch (\Throwable) { $e['scheduled_at'] = 'Invalid date/time.'; }
        }
        return [['name' => $name, 'group_ids' => json_encode($owned), 'template_id' => $tpl ?: null, 'body' => $body, 'scheduled_at' => $sched, 'channel' => 'sms'], $e];
    }

    public function store(): void
    {
        $tid = $this->tid(); [$c, $e] = $this->input($tid);
        if ($e) { $this->formData($tid, $_POST + ['group_ids' => json_encode($this->ids('group_ids'))], $e, '/campaigns', 'Create campaign'); return; }
        $id = Database::insert("INSERT INTO campaigns (tenant_id,name,channel,body,template_id,group_ids,scheduled_at,created_by) VALUES (?,?,?,?,?,?,?,?)",
            [$tid, $c['name'], 'sms', $c['body'], $c['template_id'], $c['group_ids'], $c['scheduled_at'], Auth::id()]);
        $this->go('/campaigns/' . $id, 'Draft saved. Review the checks below before launching.');
    }

    private function load(int $tid, string $id): array
    {
        $c = CampaignService::find($tid, (int) $id);
        if (!$c) { http_response_code(404); exit('Campaign not found.'); }
        return $c;
    }

    public function edit(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id);
        if ($c['status'] !== 'draft') { $this->go('/campaigns/' . $c['id'], 'Only drafts can be edited.', 'error'); }
        if ($c['scheduled_at']) { $c['scheduled_at'] = (new \DateTimeImmutable($c['scheduled_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Africa/Lusaka'))->format('Y-m-d\TH:i'); }
        $this->formData($tid, $c, [], '/campaigns/' . $c['id'], 'Edit campaign');
    }

    public function update(string $id): void
    {
        $tid = $this->tid(); $c0 = $this->load($tid, $id);
        if ($c0['status'] !== 'draft') { $this->go('/campaigns/' . $c0['id'], 'Only drafts can be edited.', 'error'); }
        [$c, $e] = $this->input($tid);
        if ($e) { $this->formData($tid, $_POST + ['group_ids' => json_encode($this->ids('group_ids'))], $e, '/campaigns/' . $c0['id'], 'Edit campaign'); return; }
        Database::run("UPDATE campaigns SET name=?,body=?,template_id=?,group_ids=?,scheduled_at=? WHERE id=? AND tenant_id=? AND status='draft'",
            [$c['name'], $c['body'], $c['template_id'], $c['group_ids'], $c['scheduled_at'], $c0['id'], $tid]);
        $this->go('/campaigns/' . $c0['id'], 'Draft updated.');
    }

    public function view(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id);
        $pf = $c['status'] === 'draft' ? CampaignService::preflight($tid, $c) : null;
        $this->show('campaigns/view', ['title' => $c['name'], 'c' => $c, 'pf' => $pf, 'counts' => CampaignService::counts($tid, (int) $c['id']),
            'reconcile' => (int) Database::one("SELECT COUNT(*) n FROM message_queue WHERE campaign_id=? AND status='reconcile'", [$c['id']])['n']]);
    }

    public function launch(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id);
        if (empty($_POST['confirm'])) { $this->go('/campaigns/' . $c['id'], 'Tick the confirmation box to launch.', 'error'); }
        $err = CampaignService::launch($tid, (int) $c['id'], (string) ($_POST['token'] ?? ''), Auth::id());
        $this->go('/campaigns/' . $c['id'], $err ?? 'Campaign launched. Messages are queued for the worker.', $err ? 'error' : 'success');
    }

    public function pause(string $id): void { $this->flag(CampaignService::pause($this->tid(), (int) $id), $id, 'Campaign paused.'); }
    public function resume(string $id): void { $this->flag(CampaignService::resume($this->tid(), (int) $id), $id, 'Campaign resumed.'); }
    public function cancel(string $id): void
    {
        $ok = CampaignService::cancel($this->tid(), (int) $id);
        if ($ok) { Audit::log('campaign.cancelled', 'campaign', (int) $id); }
        $this->flag($ok, $id, 'Pending messages cancelled. Messages already submitted to the provider cannot be recalled.');
    }

    private function flag(bool $ok, string $id, string $msg): never
    {
        $this->go('/campaigns/' . (int) $id, $ok ? $msg : 'That action is not available for the campaign\'s current status.', $ok ? 'success' : 'error');
    }

    /** Manual resolution of messages whose provider outcome is unknown. */
    public function reconcile(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id);
        if (empty($_POST['confirm'])) { $this->go('/campaigns/' . $c['id'], 'Tick the confirmation box.', 'error'); }
        if (($_POST['action'] ?? '') === 'resubmit') {
            $n = Database::run("UPDATE message_queue SET status='pending', available_at=NOW(), locked_at=NULL WHERE campaign_id=? AND tenant_id=? AND status='reconcile'", [$c['id'], $tid]);
            Audit::log('campaign.reconcile_resubmit', 'campaign', (int) $c['id'], ['count' => $n]);
            $this->go('/campaigns/' . $c['id'], "$n message(s) re-queued with their original idempotency keys.");
        }
        $n = Database::tx(function () use ($c, $tid) {
            Database::run("UPDATE campaign_recipients r JOIN message_queue q ON q.recipient_id=r.id SET r.status='failed', r.error_code='unconfirmed', r.error_message='Marked failed manually: provider outcome was unknown.'
                WHERE q.campaign_id=? AND q.tenant_id=? AND q.status='reconcile'", [$c['id'], $tid]);
            return Database::run("UPDATE message_queue SET status='failed', processed_at=NOW() WHERE campaign_id=? AND tenant_id=? AND status='reconcile'", [$c['id'], $tid]);
        });
        \App\Services\QueueService::finalize((int) $c['id']);
        Audit::log('campaign.reconcile_fail', 'campaign', (int) $c['id'], ['count' => $n]);
        $this->go('/campaigns/' . $c['id'], "$n message(s) marked failed.");
    }

    public function duplicate(string $id): void
    {
        $n = CampaignService::duplicate($this->tid(), (int) $id, Auth::id());
        $n ? $this->go('/campaigns/' . $n, 'Duplicated as a new draft.') : $this->go('/campaigns', 'Not found.', 'error');
    }

    public function destroy(string $id): void
    {
        $ok = CampaignService::delete($this->tid(), (int) $id);
        $this->go('/campaigns', $ok ? 'Draft deleted.' : 'Only drafts can be deleted.', $ok ? 'success' : 'error');
    }

    public function recipients(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id); $page = $this->page(); $per = 50; $off = ($page - 1) * $per;
        $st = (string) ($_GET['status'] ?? ''); $w = 'campaign_id=? AND tenant_id=?'; $p = [$c['id'], $tid];
        if ($st !== '') { $w .= ' AND status=?'; $p[] = $st; }
        $total = (int) Database::one("SELECT COUNT(*) n FROM campaign_recipients WHERE $w", $p)['n'];
        $rows = Database::all("SELECT * FROM campaign_recipients WHERE $w ORDER BY id LIMIT $per OFFSET $off", $p);
        $this->show('campaigns/recipients', ['title' => 'Recipients · ' . $c['name'], 'c' => $c, 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'st' => $st]);
    }

    public function report(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id);
        $rows = Database::all("SELECT phone_e164,channel,status,encoding,segments,provider,provider_message_id,error_code,error_message,submitted_at,delivered_at FROM campaign_recipients WHERE campaign_id=? AND tenant_id=? ORDER BY id", [$c['id'], $tid]);
        Csv::send('campaign-' . (int) $c['id'] . '-report.csv', ['phone', 'channel', 'status', 'encoding', 'segments', 'provider', 'provider_message_id', 'error_code', 'error_message', 'submitted_at_utc', 'delivered_at_utc'], $rows);
    }
}
