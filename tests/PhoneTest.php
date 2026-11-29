<?php
declare(strict_types=1);
namespace Tests;

use App\Services\Phone;
use PHPUnit\Framework\TestCase;

final class PhoneTest extends TestCase
{
    public function testNormalisesZambianFormats(): void
    {
        foreach (['0977123456', '977123456', '260977123456', '+260 977 123 456', '00260977123456'] as $in) {
            $this->assertSame('+260977123456', Phone::normalize($in), $in);
        }
    }

    public function testRejectsInvalid(): void
    {
        foreach (['', 'abc', '+26097712', '12'] as $in) { $this->assertNull(Phone::normalize($in), $in); }
    }
}
