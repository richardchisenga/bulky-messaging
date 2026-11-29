<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap/app.php';

use App\Core\{Router, Session};

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'");
if (str_starts_with((string) App\Core\Env::get('APP_URL', ''), 'https://')) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
Session::start();
try {
    // Maintenance mode: platform staff, login and provider webhooks stay reachable.
    try {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        if (!str_starts_with($path, '/login') && !str_starts_with($path, '/webhooks/') && App\Services\Settings::get('maintenance', '0') === '1' && !App\Core\Auth::isPlatform()) {
            http_response_code(503); header('Retry-After: 600');
            exit('<!doctype html><meta charset="utf-8"><title>Maintenance</title><body style="font-family:system-ui;max-width:520px;margin:15vh auto;padding:0 20px"><h1>Back soon</h1><p>' . htmlspecialchars(App\Services\Settings::get('maintenance_message', 'We are performing maintenance.')) . '</p>');
        }
    } catch (\Throwable) { /* database not installed yet: fall through */ }
    $r = new Router();
    require dirname(__DIR__) . '/routes/web.php';
    $r->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
} catch (\Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    echo App\Core\Env::isLocal() ? '<pre>' . htmlspecialchars((string) $e) . '</pre>' : 'Something went wrong. Please try again later.';
}
