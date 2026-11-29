<?php
declare(strict_types=1);
namespace App\Services;

/** Integer money: 1 unit = 0.0001 ZMW. No floats in calculations. */
final class Money
{
    public static function fmt(int $units, string $sym = 'K'): string
    {
        $cents = intdiv($units + 50, 100);   // round half up to 2 dp
        return $sym . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function fmt4(int $units, string $sym = 'K'): string
    {
        return $sym . intdiv($units, 10000) . '.' . str_pad((string) ($units % 10000), 4, '0', STR_PAD_LEFT);
    }

    /** Parse a user-entered ZMW amount ("12", "12.5", "12.5000") to units. Null if invalid, negative, or > K10,000,000. */
    public static function parse(string $in): ?int
    {
        $in = trim($in);
        if (!preg_match('/^(\d{1,8})(?:\.(\d{1,4}))?$/', $in, $m)) { return null; }
        $u = (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0');
        return $u > 100_000_000_000 ? null : $u;
    }
}
