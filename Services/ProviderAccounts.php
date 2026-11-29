<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Crypto, Database};
use App\Integrations\ZamboxClient;

final class ProviderAccounts
{
    /** Account the tenant's traffic uses: its own key (BYOK) or the platform account. */
    public static function forTenant(int $tid): ?array
    {
        $t = Database::one("SELECT provider_mode FROM tenants WHERE id=?", [$tid]);
        if (!$t) { return null; }
        return $t['provider_mode'] === 'platform'
            ? Database::one("SELECT * FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1")
            : Database::one("SELECT * FROM provider_accounts WHERE tenant_id=? AND provider='zambox'", [$tid]);
    }

    public static function own(int $tid): ?array
    {
        return Database::one("SELECT * FROM provider_accounts WHERE tenant_id=? AND provider='zambox'", [$tid]);
    }

    public static function client(array $acct): ZamboxClient
    {
        return new ZamboxClient(Crypto::decrypt((string) $acct['api_key_enc']));
    }

    public static function saveKey(int $tid, string $key): ?string
    {
        $key = trim($key);
        if (strlen($key) < 10 || strlen($key) > 200 || preg_match('/\s/', $key)) { return 'That does not look like a valid API key.'; }
        $enc = Crypto::encrypt($key); $hint = substr($key, -4);
        // Rotating a key invalidates previous test results: connection and send checks must be repeated.
        Database::run("INSERT INTO provider_accounts (tenant_id,provider,api_key_enc,key_hint,webhook_token) VALUES (?, 'zambox', ?, ?, ?)
            ON DUPLICATE KEY UPDATE api_key_enc=VALUES(api_key_enc), key_hint=VALUES(key_hint), status='untested', last_test_at=NULL, last_test_ok_at=NULL, last_error=NULL, verified_send_at=NULL",
            [$tid, $enc, $hint, bin2hex(random_bytes(16))]);
        return null;
    }

    public static function remove(int $tid): void
    {
        Database::run("DELETE FROM provider_accounts WHERE tenant_id=? AND provider='zambox'", [$tid]);
    }

    public static function markTest(int $id, bool $ok, ?string $err): void
    {
        Database::run("UPDATE provider_accounts SET last_test_at=NOW(), status=?, last_test_ok_at=IF(?, NOW(), last_test_ok_at), last_error=? WHERE id=?",
            [$ok ? 'ok' : 'error', $ok ? 1 : 0, $ok ? null : mb_substr((string) $err, 0, 255), $id]);
    }

    /** Live sending needs: BYOK, a key, a passed connection test, and a deliberate real test SMS. */
    public static function liveReadiness(int $tid): array
    {
        $t = Database::one("SELECT provider_mode FROM tenants WHERE id=?", [$tid]);
        $platform = ($t['provider_mode'] ?? 'byok') === 'platform';
        $a = $platform ? Database::one("SELECT * FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1") : self::own($tid);
        if ($platform && (!$a || !$a['api_key_enc'] || $a['last_test_ok_at'] === null || $a['verified_send_at'] === null)) { return [false, 'The platform Zambox account is not ready. Contact support.']; }
        if (!$a || !$a['api_key_enc']) { return [false, 'Add your Zambox API key under Settings → Integrations.']; }
        if ($a['last_test_ok_at'] === null || $a['status'] !== 'ok') { return [false, 'Run a successful connection test under Settings → Integrations.']; }
        if ($a['verified_send_at'] === null) { return [false, 'Send one real test SMS to your own phone under Settings → Integrations before live campaigns.']; }
        return [true, 'Live'];
    }
}
