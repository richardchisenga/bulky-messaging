<?php
declare(strict_types=1);
// Platform-level Zambox account used for platform-managed tenants.
//   php bin/platform-provider.php set            (key read from stdin, never from argv)
//   php bin/platform-provider.php test           (read-only wallet call)
//   php bin/platform-provider.php test-sms 0977123456   (one REAL sms; requires SMS_MODE=live)
require dirname(__DIR__) . '/bootstrap/app.php';
use App\Core\{Crypto, Database};
use App\Integrations\{Providers, SendResult, ZamboxClient, ZamboxProvider};
use App\Services\{CampaignService, Phone, ProviderAccounts};

$cmd = $argv[1] ?? '';
$acct = fn() => Database::one("SELECT * FROM provider_accounts WHERE tenant_id IS NULL AND provider='zambox' LIMIT 1");
switch ($cmd) {
    case 'set':
        echo 'Platform Zambox API key: '; $key = trim((string) fgets(STDIN));
        if (strlen($key) < 10 || preg_match('/\s/', $key)) { fwrite(STDERR, "Invalid key.\n"); exit(1); }
        $enc = Crypto::encrypt($key); $a = $acct();
        if ($a) { Database::run("UPDATE provider_accounts SET api_key_enc=?, key_hint=?, status='untested', last_test_at=NULL, last_test_ok_at=NULL, last_error=NULL, verified_send_at=NULL WHERE id=?", [$enc, substr($key, -4), $a['id']]); }
        else { Database::run("INSERT INTO provider_accounts (tenant_id,provider,api_key_enc,key_hint,webhook_token) VALUES (NULL,'zambox',?,?,?)", [$enc, substr($key, -4), bin2hex(random_bytes(16))]); }
        echo "Saved (encrypted). Now run: test, then test-sms.\n"; break;
    case 'test':
        $a = $acct(); if (!$a) { fwrite(STDERR, "No platform key. Run set.\n"); exit(1); }
        $r = ProviderAccounts::client($a)->wallet(); $ok = $r['status'] === 200;
        ProviderAccounts::markTest((int) $a['id'], $ok, $ok ? null : ZamboxClient::safeError($r['json'], $r['status']));
        echo $ok ? "Connection OK.\n" : 'Failed: ' . ZamboxClient::safeError($r['json'], $r['status']) . "\n"; break;
    case 'test-sms':
        $a = $acct(); $to = Phone::normalize($argv[2] ?? '');
        if (!$a || !$to || Providers::mode() !== 'live' || $a['last_test_ok_at'] === null) { fwrite(STDERR, "Need: key saved, 'test' passed, valid phone, SMS_MODE=live.\n"); exit(1); }
        echo "Send ONE real SMS to $to (may be charged)? type yes: "; if (trim((string) fgets(STDIN)) !== 'yes') { exit(0); }
        $res = (new ZamboxProvider(ProviderAccounts::client($a)))->sendSms($to, 'RYICHIE BULK MESSENGER platform test message.', CampaignService::uuid());
        if ($res->outcome === SendResult::ACCEPTED) { Database::run("UPDATE provider_accounts SET verified_send_at=NOW() WHERE id=?", [$a['id']]); echo "Accepted (id {$res->providerMessageId}). Confirm it arrives.\n"; }
        else { echo 'Not accepted: ' . ($res->errorMessage ?? $res->outcome) . "\n"; } break;
    default: fwrite(STDERR, "Usage: set | test | test-sms <phone>\n"); exit(1);
}
