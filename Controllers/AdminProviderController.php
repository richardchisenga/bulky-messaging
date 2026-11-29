<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Crypto, Database};
use App\Integrations\ZamboxClient;
use App\Services\{Audit, Money, ProviderAccounts};

final class AdminProviderController extends Controller
{
    public function index(): void
    {
        $this->show('admin/providers', ['title' => 'Providers',
            'plat' => Database::one("SELECT * FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1"),
            'byok' => Database::all("SELECT p.key_hint,p.status,p.last_test_ok_at,p.verified_send_at,p.last_error,t.id tid,t.name FROM provider_accounts p JOIN tenants t ON t.id=p.tenant_id ORDER BY p.status='error' DESC, t.id DESC LIMIT 100"),
            'errors' => Database::all("SELECT provider, error_code, COUNT(*) n, MAX(updated_at) last FROM campaign_recipients WHERE error_code IS NOT NULL AND updated_at > (NOW() - INTERVAL 24 HOUR) GROUP BY provider, error_code ORDER BY n DESC LIMIT 20"),
            'usage' => Database::all("SELECT COALESCE(provider,'-') provider, COUNT(*) msgs, SUM(segments) seg FROM campaign_recipients WHERE created_at >= DATE_FORMAT(NOW(),'%Y-%m-01') AND status<>'cancelled' GROUP BY provider"),
            'rates' => Database::all("SELECT * FROM rate_cards ORDER BY provider, channel, min_units")]);
    }

    public function saveKey(): void
    {
        $key = trim((string) ($_POST['api_key'] ?? ''));
        if (strlen($key) < 10 || strlen($key) > 200 || preg_match('/\s/', $key)) { $this->go('/admin/providers', 'That does not look like a valid API key.', 'error'); }
        $a = Database::one("SELECT id FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1");
        if ($a) { Database::run("UPDATE provider_accounts SET api_key_enc=?, key_hint=?, status='untested', last_test_at=NULL, last_test_ok_at=NULL, last_error=NULL, verified_send_at=NULL WHERE id=?", [Crypto::encrypt($key), substr($key, -4), $a['id']]); }
        else { Database::run("INSERT INTO provider_accounts (tenant_id,provider,api_key_enc,key_hint,webhook_token) VALUES (NULL,'zambox',?,?,?)", [Crypto::encrypt($key), substr($key, -4), bin2hex(random_bytes(16))]); }
        Audit::log('platform.provider_key_saved'); // never log the key
        $this->go('/admin/providers', 'Platform key saved (encrypted). Run the connection test, then `php bin/platform-provider.php test-sms <phone>`.');
    }

    public function test(): void
    {
        $a = Database::one("SELECT * FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1");
        if (!$a || !$a['api_key_enc']) { $this->go('/admin/providers', 'Save the platform key first.', 'error'); }
        $r = ProviderAccounts::client($a)->wallet(); $ok = $r['status'] === 200 && is_array($r['json']);
        $msg = $ok ? null : ($r['status'] === 0 ? 'Could not reach Zambox.' : 'Zambox: ' . ZamboxClient::safeError($r['json'], $r['status']));
        ProviderAccounts::markTest((int) $a['id'], $ok, $msg);
        $f = fn($k) => $ok && isset($r['json'][$k]) && is_scalar($r['json'][$k]) ? (string) $r['json'][$k] : '?';
        $this->go('/admin/providers', $ok ? 'Connection OK. Zambox wallet: balance ' . $f('balance') . ' ' . $f('currency') . ', available ' . $f('available') . '.' : $msg, $ok ? 'success' : 'error');
    }

    public function rate(string $id): void
    {
        $price = Money::parse((string) ($_POST['price'] ?? ''));
        if ($price === null || $price <= 0) { $this->go('/admin/providers', 'Enter a valid price in ZMW (e.g. 0.25).', 'error'); }
        Database::run("UPDATE rate_cards SET price_units=?, active=? WHERE id=?", [$price, empty($_POST['active']) ? 0 : 1, (int) $id]);
        Audit::log('rate_card.updated', 'rate_card', (int) $id, ['price_units' => $price]);
        $this->go('/admin/providers', 'Rate updated. It applies to new campaign estimates; running campaigns keep their launch price.');
    }
}
