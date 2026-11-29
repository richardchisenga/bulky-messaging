<?php
declare(strict_types=1);
namespace App\Services;

final class Phone
{
    /** Normalise to E.164. Local numbers default to Zambia (+260). Returns null if invalid. */
    public static function normalize(string $raw, string $defaultCc = '260'): ?string
    {
        $s = preg_replace('/[\s\-\(\)\.]/', '', $raw);
        if ($s === null || $s === '') { return null; }
        if (str_starts_with($s, '00')) { $s = '+' . substr($s, 2); }
        if (str_starts_with($s, '+')) {
            $digits = substr($s, 1);
        } elseif (str_starts_with($s, '0')) {
            $digits = $defaultCc . substr($s, 1);
        } elseif (str_starts_with($s, $defaultCc)) {
            $digits = $s;
        } else {
            $digits = $defaultCc . $s; // e.g. 977123456
        }
        if (!ctype_digit($digits) || strlen($digits) < 8 || strlen($digits) > 15 || $digits[0] === '0') { return null; }
        if (str_starts_with($digits, '260') && strlen($digits) !== 12) { return null; } // Zambian numbers: 260 + 9 digits
        return '+' . $digits;
    }
}
