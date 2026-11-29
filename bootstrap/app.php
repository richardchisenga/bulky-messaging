<?php
declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    spl_autoload_register(function (string $c) use ($root) {
        if (str_starts_with($c, 'App\\')) {
            $f = $root . '/app/' . str_replace('\\', '/', substr($c, 4)) . '.php';
            if (is_file($f)) { require $f; }
        }
    });
}
App\Core\Env::load($root . '/.env');
date_default_timezone_set(App\Core\Env::get('APP_TIMEZONE', 'Africa/Lusaka'));
mb_internal_encoding('UTF-8');
if (!App\Core\Env::isLocal()) { ini_set('display_errors', '0'); }
ini_set('log_errors', '1');
ini_set('error_log', $root . '/storage/logs/php-error.log');
