<?php
declare(strict_types=1);
namespace App\Integrations;

use App\Core\Env;

/**
 * TEST MODE ONLY. Writes the message to storage/logs/test-sms.log and sends nothing.
 * Result is "accepted" so the queue can be exercised; it is recorded under provider "test"
 * and can never become delivered because no provider will ever report on it.
 */
final class TestProvider implements ProviderInterface
{
    public function name(): string { return 'test'; }

    public function sendSms(string $to, string $body, string $idempotencyKey, array $meta = []): SendResult
    {
        if (Env::get('SMS_MODE', 'test') !== 'test') { return new SendResult(SendResult::PERM_FAIL, null, 'test_provider_disabled', 'Test provider is only available in test mode.'); }
        file_put_contents(dirname(__DIR__, 2) . '/storage/logs/test-sms.log',
            '[' . date('c') . "] key=$idempotencyKey to=$to\n$body\n\n", FILE_APPEND);
        return new SendResult(SendResult::ACCEPTED, 'test-' . substr($idempotencyKey, 0, 8));
    }
}
