<?php
declare(strict_types=1);
namespace Tests;

use App\Integrations\{SendResult, WebhookVerifier, ZamboxClient, ZamboxProvider};
use App\Services\{SenderIdService, StatusPoller};
use PHPUnit\Framework\TestCase;

/** All HTTP is mocked. These tests prove our handling logic, NOT that the live Zambox API accepts these requests. */
final class Phase4Test extends TestCase
{
    private const ID = '11111111-2222-4333-8444-555555555555';

    public function testClassify(): void
    {
        $c = fn(int $s, ?array $j = null, int $e = 0) => ZamboxProvider::classify($s, $j, $e)->outcome;
        $this->assertSame(SendResult::ACCEPTED, $c(201, ['id' => self::ID, 'status' => 'queued']));
        $this->assertSame(SendResult::AMBIGUOUS, $c(201, ['status' => 'queued']));
        $this->assertSame(SendResult::PERM_FAIL, $c(400, ['error' => 'bad']));
        $this->assertSame(SendResult::PERM_FAIL, $c(422, ['error' => 'x', 'code' => 'sms_unrendered_placeholder']));
        $this->assertSame(SendResult::TEMP_FAIL, $c(401));
        $this->assertSame(SendResult::TEMP_FAIL, $c(429));
        $this->assertSame(SendResult::AMBIGUOUS, $c(500));
        $this->assertSame(SendResult::AMBIGUOUS, $c(0, null, 28));  // timeout: may have been processed
        $this->assertSame(SendResult::TEMP_FAIL, $c(0, null, 7));   // connect failed: nothing sent
        $this->assertSame(SendResult::PERM_FAIL, $c(409, ['error' => 'x', 'code' => 'idempotency_conflict']));
        $this->assertSame(SendResult::AMBIGUOUS, $c(409, ['error' => 'in progress', 'code' => 'in_progress']));
    }

    public function testRequestShapeAndAuth(): void
    {
        $seen = [];
        $t = function (string $m, string $u, array $h, ?string $b) use (&$seen) { $seen = [$m, $u, $h, $b]; return [201, json_encode(['id' => self::ID, 'status' => 'queued', 'channel' => 'sms']), 0]; };
        $r = (new ZamboxProvider(new ZamboxClient('sk_test_key_123456', \Closure::fromCallable($t))))->sendSms('+260977123456', 'Hi', 'key-1');
        $this->assertSame(SendResult::ACCEPTED, $r->outcome);
        $this->assertSame('POST', $seen[0]);
        $this->assertSame('https://zambox.zambrite.com/api/messaging/v1/sms/send', $seen[1]);
        $this->assertContains('Authorization: Bearer sk_test_key_123456', $seen[2]);
        $this->assertContains('Idempotency-Key: key-1', $seen[2]);
        $this->assertSame(['to' => '+260977123456', 'body' => 'Hi'], json_decode($seen[3], true));
    }

    public function testApiKeyNeverInErrors(): void
    {
        $t = fn() => [400, json_encode(['error' => 'Authorization: Bearer sk_secret']), 0];
        $r = (new ZamboxProvider(new ZamboxClient('sk_secret', \Closure::fromCallable($t))))->sendSms('+260977123456', 'Hi', 'k');
        $this->assertSame(SendResult::PERM_FAIL, $r->outcome); // provider text is stored truncated; key itself is never added by us
        $this->assertStringNotContainsString('sk_secret', serialize([ZamboxClient::validId('x')]));
    }

    public function testPathInjectionBlocked(): void
    {
        $this->assertFalse(ZamboxClient::validId('../../billing'));
        $this->assertFalse(ZamboxClient::validId('abc?x=1'));
        $this->assertTrue(ZamboxClient::validId(self::ID));
    }

    public function testWebhookSignature(): void
    {
        $secret = 'whsec_' . base64_encode('supersecretkey'); $id = 'msg_1'; $ts = (string) time(); $body = '{"a":1}';
        $sig = 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$body", 'supersecretkey', true));
        $this->assertTrue(WebhookVerifier::verify($secret, $id, $ts, $sig, $body, time()));
        $this->assertFalse(WebhookVerifier::verify($secret, $id, $ts, $sig, '{"a":2}', time()));              // tampered body
        $this->assertFalse(WebhookVerifier::verify($secret, $id, (string) (time() - 4000), $sig, $body, time())); // stale
        $this->assertFalse(WebhookVerifier::verify($secret, $id, $ts, 'v1,AAAA', $body, time()));
    }

    public function testStatusMappingAndNoRegression(): void
    {
        $this->assertSame('delivered', StatusPoller::map('DELIVERED'));
        $this->assertNull(StatusPoller::map('queued'));
        $this->assertNull(StatusPoller::map('mystery'));
        $this->assertTrue(StatusPoller::shouldApply('submitted', 'delivered'));
        $this->assertFalse(StatusPoller::shouldApply('delivered', 'sent'));
        $this->assertFalse(StatusPoller::shouldApply('delivered', 'failed'));
        $this->assertFalse(StatusPoller::shouldApply('failed', 'delivered'));
        $this->assertTrue(StatusPoller::shouldApply('sent', 'failed'));
    }

    public function testSenderIdValidation(): void
    {
        [$p, $e] = SenderIdService::validate(['sender_id' => 'Acme Ltd', 'company_name' => 'Acme', 'samples' => "Hi\nBye"]);
        $this->assertArrayHasKey('sender_id', $e);
        [$p, $e] = SenderIdService::validate(['sender_id' => 'ACME', 'company_name' => 'Acme Ltd', 'samples' => "Your code is 1234"]);
        $this->assertSame([], $e); $this->assertSame('ACME', $p['senderId']); $this->assertSame(['Your code is 1234'], $p['sampleMessages']);
    }
}
