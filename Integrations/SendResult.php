<?php
declare(strict_types=1);
namespace App\Integrations;

final class SendResult
{
    public const ACCEPTED = 'accepted';    // provider took it (queued/submitted). NOT delivered.
    public const TEMP_FAIL = 'temp_fail';  // definitely not accepted; safe to retry
    public const PERM_FAIL = 'perm_fail';  // rejected; never retry
    public const AMBIGUOUS = 'ambiguous';  // request may have been accepted (timeout etc). Reconcile, never blind-retry.

    public function __construct(
        public string $outcome,
        public ?string $providerMessageId = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}
}
