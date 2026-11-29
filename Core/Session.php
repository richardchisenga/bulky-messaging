<?php
declare(strict_types=1);
namespace App\Core;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) { return; }
        $https = str_starts_with((string) Env::get('APP_URL', ''), 'https://');
        session_name('rbm_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        ini_set('session.use_strict_mode', '1');
        session_start();
        $idle = ((int) Env::get('SESSION_IDLE_MINUTES', '60')) * 60;
        if (isset($_SESSION['_last']) && time() - $_SESSION['_last'] > $idle) {
            self::destroy(); session_start();
        }
        $_SESSION['_last'] = time();
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public static function flash(string $type, string $msg): void { $_SESSION['_flash'][] = [$type, $msg]; }

    public static function pullFlash(): array { $f = $_SESSION['_flash'] ?? []; unset($_SESSION['_flash']); return $f; }
}
