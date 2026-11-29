<?php
declare(strict_types=1);
namespace App\Services;

final class Csv
{
    /** Neutralise spreadsheet formula injection in exported cells. */
    public static function safe(?string $v): string
    {
        $v = (string) $v;
        return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
    }

    public static function send(string $filename, array $header, iterable $rows): never
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8
        fputcsv($out, $header);
        foreach ($rows as $r) { fputcsv($out, array_map([self::class, 'safe'], array_map('strval', $r))); }
        fclose($out); exit;
    }
}
