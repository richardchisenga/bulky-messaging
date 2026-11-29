<?php
declare(strict_types=1);
namespace App\Core;

final class Env
{
    private static array $v = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) { return; }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) { continue; }
            [$k, $val] = explode('=', $line, 2);
            $val = trim($val);
            if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
                $q = $val[0]; $end = strrpos($val, $q);
                $val = $end > 0 ? substr($val, 1, $end - 1) : substr($val, 1);
            } else {
                $val = trim(preg_replace('/\s+#.*$/', '', $val));
            }
            self::$v[trim($k)] = $val;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$v[$key] ?? $default;
    }

    public static function isLocal(): bool { return self::get('APP_ENV', 'production') === 'local'; }
}
