<?php
declare(strict_types=1);
namespace App\Integrations;

use App\Core\Env;
use App\Services\ProviderAccounts;

final class Providers
{
    public static function mode(): string { return Env::get('SMS_MODE', 'test') === 'live' ? 'live' : 'test'; }

    public static function resolve(int $tenantId, string $channel): ?ProviderInterface
    {
        if ($channel !== 'sms') { return null; }          // WhatsApp adapters: Phase 4b
        if (self::mode() === 'test') { return new TestProvider(); }
        [$ready] = ProviderAccounts::liveReadiness($tenantId);
        $acct = $ready ? ProviderAccounts::forTenant($tenantId) : null;
        return $acct ? new ZamboxProvider(ProviderAccounts::client($acct)) : null;
    }

    /** @return array{ok:bool,mode:string,message:string} */
    public static function status(int $tenantId, string $channel): array
    {
        $mode = self::mode();
        if ($channel !== 'sms') { return ['ok' => false, 'mode' => $mode, 'message' => 'Only SMS is available in this build.']; }
        if ($mode === 'test') { return ['ok' => true, 'mode' => 'test', 'message' => 'TEST MODE: messages are logged, not sent.']; }
        [$ok, $msg] = ProviderAccounts::liveReadiness($tenantId);
        return ['ok' => $ok, 'mode' => 'live', 'message' => $msg];
    }
}
