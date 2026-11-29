<?php
declare(strict_types=1);
namespace Tests;

use App\Services\{AdminStats, PasswordService, TeamService};
use PHPUnit\Framework\TestCase;

final class Phase6Test extends TestCase
{
    public function testWorkerState(): void
    {
        $this->assertSame('never', AdminStats::workerState(null, 30));
        $this->assertSame('ok', AdminStats::workerState(12, 30));
        $this->assertSame('stale', AdminStats::workerState(31, 30));
    }

    public function testOwnerRoleNotAssignable(): void
    {
        $this->assertArrayNotHasKey('tenant_owner', TeamService::ROLES);
        $this->assertArrayNotHasKey('super_admin', TeamService::ROLES);
        $this->assertArrayHasKey('viewer', TeamService::ROLES);
    }

    public function testResetTokenValidationNeverTouchesDbForGarbage(): void
    {
        foreach (['', 'abc', str_repeat('g', 64), str_repeat('a', 63), "../../etc"] as $t) { $this->assertNull(PasswordService::find($t), $t); }
    }

    public function testPasswordRules(): void
    {
        $this->assertSame('Use at least 10 characters.', PasswordService::set(str_repeat('a', 64), 'short', 'short'));
        $this->assertSame('Passwords do not match.', PasswordService::set(str_repeat('a', 64), 'longenough1', 'different11'));
    }
}
