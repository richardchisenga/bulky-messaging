<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class PasswordService
{
    /** Create a single-use token (only its SHA-256 is stored). Older unused tokens for the user are voided. */
    public static function issue(int $userId, int $hours = 1): string
    {
        $raw = bin2hex(random_bytes(32)); $hours = max(1, min(72, $hours));
        Database::run("UPDATE password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL", [$userId]);
        Database::run("INSERT INTO password_resets (user_id,token_hash,expires_at) VALUES (?,?, NOW() + INTERVAL $hours HOUR)", [$userId, hash('sha256', $raw)]);
        return $raw;
    }

    public static function find(string $raw): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) { return null; }
        return Database::one("SELECT id,user_id FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at > NOW()", [hash('sha256', $raw)]);
    }

    public static function tooManyRecent(int $userId): bool
    {
        return (int) Database::one("SELECT COUNT(*) c FROM password_resets WHERE user_id=? AND created_at > (NOW() - INTERVAL 1 HOUR)", [$userId])['c'] >= 3;
    }

    /** @return ?string error */
    public static function set(string $raw, string $pw, string $confirm): ?string
    {
        if (strlen($pw) < 10) { return 'Use at least 10 characters.'; }
        if ($pw !== $confirm) { return 'Passwords do not match.'; }
        $t = self::find($raw);
        if (!$t) { return 'This link is invalid or has expired. Request a new one.'; }
        Database::tx(function () use ($t, $pw) {
            Database::run("UPDATE password_resets SET used_at=NOW() WHERE id=?", [$t['id']]);
            // Getting the email proves control of the address; session_epoch bump signs the user out everywhere.
            Database::run("UPDATE users SET password_hash=?, email_verified_at=COALESCE(email_verified_at,NOW()), session_epoch=session_epoch+1 WHERE id=?", [password_hash($pw, PASSWORD_DEFAULT), $t['user_id']]);
        });
        Audit::log('auth.password_set', 'user', (int) $t['user_id'], [], null, (int) $t['user_id']);
        return null;
    }

    public static function link(string $raw): string
    {
        return rtrim((string) \App\Core\Env::get('APP_URL', ''), '/') . '/reset/' . $raw;
    }
}
