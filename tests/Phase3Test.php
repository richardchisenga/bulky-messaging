<?php
declare(strict_types=1);
namespace Tests;

use App\Services\{Money, QueueService, SmsSegmenter};
use PHPUnit\Framework\TestCase;

final class Phase3Test extends TestCase
{
    public function testGsmSegmentBoundaries(): void
    {
        $this->assertSame(0, SmsSegmenter::analyse('')['segments']);
        $this->assertSame(1, SmsSegmenter::analyse(str_repeat('a', 160))['segments']);
        $this->assertSame(2, SmsSegmenter::analyse(str_repeat('a', 161))['segments']);
        $this->assertSame(2, SmsSegmenter::analyse(str_repeat('a', 306))['segments']);
        $this->assertSame(3, SmsSegmenter::analyse(str_repeat('a', 307))['segments']);
        $this->assertSame('GSM-7', SmsSegmenter::analyse('Hello')['encoding']);
    }

    public function testGsmExtensionCharsCountDouble(): void
    {
        $this->assertSame(1, SmsSegmenter::analyse(str_repeat('€', 80))['segments']);
        $this->assertSame(2, SmsSegmenter::analyse(str_repeat('€', 81))['segments']);
        $this->assertSame(2, SmsSegmenter::analyse('a[')['units'] - 1);
    }

    public function testUnicodeSegments(): void
    {
        $a = SmsSegmenter::analyse(str_repeat('ж', 70));
        $this->assertSame('UCS-2', $a['encoding']); $this->assertSame(1, $a['segments']);
        $this->assertSame(2, SmsSegmenter::analyse(str_repeat('ж', 71))['segments']);
        $this->assertSame(2, SmsSegmenter::analyse(str_repeat('ж', 134))['segments']);
        $this->assertSame(3, SmsSegmenter::analyse(str_repeat('ж', 135))['segments']);
        $this->assertSame(1, SmsSegmenter::analyse(str_repeat('😀', 35))['segments']); // 2 UTF-16 units each
        $this->assertSame(2, SmsSegmenter::analyse(str_repeat('😀', 36))['segments']);
    }

    public function testIntegerMoney(): void
    {
        $this->assertSame('K0.25', Money::fmt(2500));
        $this->assertSame('K0.66', Money::fmt(2200 * 3));
        $this->assertSame('K0.01', Money::fmt(50));
        $this->assertSame('K0.00', Money::fmt(49));
        $this->assertSame('K0.2500', Money::fmt4(2500));
        $this->assertSame('K1250.00', Money::fmt(2500 * 5000));
    }

    public function testBackoffIsExponentialAndCapped(): void
    {
        $this->assertGreaterThanOrEqual(30, QueueService::backoff(1));
        $this->assertLessThanOrEqual(40, QueueService::backoff(1));
        $this->assertGreaterThanOrEqual(120, QueueService::backoff(3));
        $this->assertLessThanOrEqual(3610, QueueService::backoff(30));
    }
}
