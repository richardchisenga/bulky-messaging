<?php
declare(strict_types=1);
namespace App\Integrations;

interface ProviderInterface
{
    public function name(): string;

    /** $idempotencyKey is identical on every retry of the same message. */
    public function sendSms(string $to, string $body, string $idempotencyKey, array $meta = []): SendResult;
}
