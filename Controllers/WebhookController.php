<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Crypto, Database, Env};
use App\Integrations\WebhookVerifier;

/**
 * Receives Zambox webhooks. Events are stored and de-duplicated but never applied to message status:
 * Zambox's published docs do not specify the signature algorithm or payload schema, so delivery truth comes from
 * authenticated polling (StatusPoller). Verification only runs if ZAMBOX_WEBHOOK_SCHEME=standard-webhooks is set.
 */
final class WebhookController
{
    public function zambox(string $token): void
    {
        header('Content-Type: application/json');
        $a = preg_match('/^[a-f0-9]{32}$/', $token) ? Database::one("SELECT id,tenant_id,webhook_secret_enc FROM provider_accounts WHERE webhook_token=?", [$token]) : null;
        if (!$a) { http_response_code(404); echo '{"error":"not found"}'; return; }
        $raw = (string) file_get_contents('php://input', false, null, 0, 65537);
        if (strlen($raw) > 65536) { http_response_code(413); echo '{"error":"too large"}'; return; }
        $id = (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''); $ts = (string) ($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''); $sig = (string) ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '');
        if ($id === '' || strlen($id) > 120) { http_response_code(400); echo '{"error":"missing webhook-id"}'; return; }
        $verified = false;
        if (Env::get('ZAMBOX_WEBHOOK_SCHEME') === 'standard-webhooks') {
            try { $secret = $a['webhook_secret_enc'] ? Crypto::decrypt($a['webhook_secret_enc']) : ''; } catch (\Throwable) { $secret = ''; }
            $verified = $secret !== '' && WebhookVerifier::verify($secret, $id, $ts, $sig, $raw, time());
            if (!$verified) { http_response_code(401); echo '{"error":"invalid signature"}'; return; }
        }
        Database::run("INSERT IGNORE INTO provider_webhook_events (provider,tenant_id,webhook_id,verified,payload) VALUES ('zambox',?,?,?,?)", [$a['tenant_id'], $id, $verified ? 1 : 0, $raw]);
        echo '{"ok":true}';
    }
}
