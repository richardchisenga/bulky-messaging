<?php
declare(strict_types=1);
namespace Tests;

use App\Services\{Billing, Money, Pricing, SubscriptionService};
use PHPUnit\Framework\TestCase;

final class Phase5Test extends TestCase
{
    public function testMoneyParse(): void
    {
        $this->assertSame(5000000, Money::parse('500'));
        $this->assertSame(5005000, Money::parse('500.5'));
        $this->assertSame(2500, Money::parse('0.25'));
        $this->assertSame(1, Money::parse('0.0001'));
        foreach (['-5', '1e3', '1,000', '', '12.34567', 'abc', '99999999999'] as $bad) { $this->assertNull(Money::parse($bad), $bad); }
    }

    public function testMarkupRoundsUp(): void
    {
        $this->assertSame(2500, Pricing::applyMarkup(2500, 0));
        $this->assertSame(3125, Pricing::applyMarkup(2500, 2500));   // +25%
        $this->assertSame(2202, Pricing::applyMarkup(2200, 5));      // +0.05% = 2201.1 -> rounds up to 2202
    }

    public function testLedgerInvariants(): void
    {
        $this->assertNull(Billing::check(1000, 400));
        $this->assertNotNull(Billing::check(-1, 0));       // no negative balance
        $this->assertNotNull(Billing::check(1000, -1));
        $this->assertNotNull(Billing::check(1000, 1001));  // cannot reserve funds that are not there
        $this->assertNull(Billing::check(600, 0));         // settle: balance -400, reserved -400 from (1000,400)
    }

    public function testSubscriptionPure(): void
    {
        $this->assertSame('2027-02-28 10:00:00', SubscriptionService::addPeriod('2027-01-28 10:00:00', 'monthly'));
        $this->assertSame('2028-01-28 10:00:00', SubscriptionService::addPeriod('2027-01-28 10:00:00', 'annual'));
        $now = strtotime('2026-11-17 12:00:00 UTC'); $f = fn($st, $trial, $end, $grace) => ['status' => $st, 'trial_ends_at' => $trial, 'current_period_end' => $end, 'grace_ends_at' => $grace];
        $this->assertTrue(SubscriptionService::usable($f('trial', '2026-11-20 00:00:00', '2026-11-20 00:00:00', null), $now));
        $this->assertFalse(SubscriptionService::usable($f('trial', '2026-11-10 00:00:00', '2026-11-10 00:00:00', null), $now));
        $this->assertTrue(SubscriptionService::usable($f('active', null, '2026-12-01 00:00:00', null), $now));
        $this->assertFalse(SubscriptionService::usable($f('active', null, '2026-11-01 00:00:00', null), $now));
        $this->assertTrue(SubscriptionService::usable($f('past_due', null, '2026-11-10 00:00:00', '2026-11-20 00:00:00'), $now));
        $this->assertFalse(SubscriptionService::usable($f('expired', null, '2027-01-01 00:00:00', null), $now));
    }
}
