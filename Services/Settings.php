<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class Settings
{
    public static function get(string $k, string $default = ''): string
    {
        $r = Database::one("SELECT v FROM platform_settings WHERE k=?", [$k]);
        return $r && $r['v'] !== null ? (string) $r['v'] : $default;
    }

    public static function set(string $k, string $v): void
    {
        Database::run("INSERT INTO platform_settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)", [$k, $v]);
    }
}
