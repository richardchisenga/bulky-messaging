<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Crypto, Database, Env};
use App\Integrations\{Providers, SendResult, ZamboxClient, ZamboxProvider};
use App\Services\{Audit, CampaignService, Phone, ProviderAccounts};

final class IntegrationController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid(); $a = ProviderAccounts::own($tid);
        [$ready, $why] = ProviderAccounts::liveReadiness($tid);
        $this->show('settings/integrations', ['title' => 'Integrations', 'a' => $a, 'ready' => $ready, 'why' => $why, 'mode' => Providers::mode(),
            'url' => rtrim((string) Env::get('APP_URL', ''), '/') . '/webhooks/zambox/' . ($a['webhook_token'] ?? '…'),
            'scheme' => Env::get('ZAMBOX_WEBHOOK_SCHEME', ''), 'u' => Auth::user()]);
    }

    public function saveKey(): void
    {
        $tid = $this->tid(); $err = ProviderAccounts::saveKey($tid, (string) ($_POST['api_key'] ?? ''));
        if ($err) { $this->go('/settings/integrations', $err, 'error'); }
        Audit::log('provider.key_saved', 'provider_account', null, ['provider' => 'zambox']); // never log the key
        $this->go('/settings/integrations', 'API key saved (encrypted). Run the connection test next.');
    }

    public function saveWebhookSecret(): void
    {
        $tid = $this->tid(); $a = ProviderAccounts::own($tid); $s = trim((string) ($_POST['webhook_secret'] ?? ''));
        if (!$a || $s === '' || strlen($s) > 200) { $this->go('/settings/integrations', 'Save your API key first, then enter the webhook secret.', 'error'); }
        Database::run("UPDATE provider_accounts SET webhook_secret_enc=? WHERE id=?", [Crypto::encrypt($s), $a['id']]);
        Audit::log('provider.webhook_secret_saved');
        $this->go('/settings/integrations', 'Webhook secret saved (encrypted).');
    }

    public function remove(): void
    {
        ProviderAccounts::remove($this->tid()); Audit::log('provider.key_removed');
        $this->go('/settings/integrations', 'Zambox credentials removed.');
    }

    private function account(): array
    {
        $a = ProviderAccounts::own($this->tid());
        if (!$a || !$a['api_key_enc']) { $this->go('/settings/integrations', 'Add your Zambox API key first.', 'error'); }
        return $a;
    }

    /** Read-only call (wallet lookup). Sends no message. */
    public function test(): void
    {
        $a = $this->account();
        try { $r = ProviderAccounts::client($a)->wallet(); } catch (\Throwable) { $this->go('/settings/integrations', 'Stored key could not be decrypted. Save the key again.', 'error'); }
        if ($r['status'] === 200 && is_array($r['json'])) {
            ProviderAccounts::markTest((int) $a['id'], true, null);
            $j = $r['json']; $f = fn($k) => isset($j[$k]) && is_scalar($j[$k]) ? (string) $j[$k] : '?';
            $this->go('/settings/integrations', 'Connection OK. Zambox wallet: balance ' . $f('balance') . ' ' . $f('currency') . ', available ' . $f('available') . '. This is Zambox\'s own wallet, separate from any RYICHIE wallet.');
        }
        $msg = $r['status'] === 0 ? 'Could not reach Zambox.' : ($r['status'] === 401 ? 'Zambox rejected the API key.' : 'Zambox: ' . ZamboxClient::safeError($r['json'], $r['status']));
        ProviderAccounts::markTest((int) $a['id'], false, $msg);
        $this->go('/settings/integrations', $msg, 'error');
    }

    /** One deliberate real SMS to the owner's own number. Only in live mode. Proves the request shape is accepted. */
    public function testSms(): void
    {
        $tid = $this->tid(); $a = $this->account();
        if (Providers::mode() !== 'live') { $this->go('/settings/integrations', 'Test SMS is disabled while SMS_MODE=test. Set SMS_MODE=live on the server to send a real message.', 'error'); }
        if ($a['last_test_ok_at'] === null) { $this->go('/settings/integrations', 'Pass the connection test first.', 'error'); }
        if (empty($_POST['confirm'])) { $this->go('/settings/integrations', 'Tick the box to confirm a real SMS will be sent (it may be charged by Zambox).', 'error'); }
        $to = Phone::normalize((string) ($_POST['phone'] ?? ''), \App\Services\ContactService::countryCode($tid));
        if ($to === null) { $this->go('/settings/integrations', 'Enter a valid phone number.', 'error'); }
        $recent = (int) Database::one("SELECT COUNT(*) c FROM audit_logs WHERE tenant_id=? AND action='provider.test_sms' AND created_at > (NOW() - INTERVAL 1 HOUR)", [$tid])['c'];
        if ($recent >= 3) { $this->go('/settings/integrations', 'Limit reached: 3 test SMS per hour.', 'error'); }
        Audit::log('provider.test_sms', 'provider_account', (int) $a['id'], ['to_last4' => substr($to, -4)]);
        $res = (new ZamboxProvider(ProviderAccounts::client($a)))->sendSms($to, 'RYICHIE BULK MESSENGER: test message. Your Zambox connection works.', CampaignService::uuid());
        if ($res->outcome === SendResult::ACCEPTED) {
            Database::run("UPDATE provider_accounts SET verified_send_at=NOW() WHERE id=?", [$a['id']]);
            $this->go('/settings/integrations', 'Zambox accepted the test SMS (id ' . $res->providerMessageId . '). Accepted means queued at Zambox, not delivered: confirm it arrives on the handset.');
        }
        $this->go('/settings/integrations', 'Test SMS not accepted: ' . ($res->errorMessage ?? $res->outcome) . ' (' . ($res->errorCode ?? '-') . '). If this is a validation error, the SMS request format may need adjusting.', 'error');
    }
}
