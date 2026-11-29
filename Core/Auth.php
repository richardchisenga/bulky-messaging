<?php
declare(strict_types=1);
namespace App\Core;

final class Auth
{
    private static ?array $user = null;
    private static ?array $perms = null;

    public static function check(): bool { return self::user() !== null; }

    public static function user(): ?array
    {
        if (self::$user === null && !empty($_SESSION['uid'])) {
            self::$user = Database::one(
                "SELECT u.id,u.tenant_id,u.name,u.email,u.status,u.session_epoch,t.name AS tenant_name,t.status AS tenant_status
                 FROM users u LEFT JOIN tenants t ON t.id=u.tenant_id WHERE u.id=?", [$_SESSION['uid']]);
            if (self::$user !== null && (int) self::$user['session_epoch'] !== (int) ($_SESSION['epoch'] ?? -1)) { self::logout(); return null; }
            if (self::$user === null || self::$user['status'] !== 'active'
                || (self::$user['tenant_id'] !== null && self::$user['tenant_status'] !== 'active')) {
                self::logout(); return null;
            }
        }
        return self::$user;
    }

    public static function id(): ?int { return self::user()['id'] ?? null; }

    /** The tenant every tenant-scoped query MUST filter by. Null for platform staff. */
    public static function tenantId(): ?int
    {
        $t = self::user()['tenant_id'] ?? null; return $t === null ? null : (int) $t;
    }

    public static function isPlatform(): bool { return self::check() && self::tenantId() === null; }

    public static function can(string $perm): bool
    {
        if (!self::check()) { return false; }
        if (self::$perms === null) {
            $rows = Database::all(
                "SELECT p.code FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id
                 JOIN permissions p ON p.id=rp.permission_id WHERE ur.user_id=?", [self::id()]);
            self::$perms = array_column($rows, 'code');
        }
        return in_array($perm, self::$perms, true);
    }

    /** @return array{ok:bool,error?:string} */
    public static function attempt(string $email, string $password): array
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $email = strtolower(trim($email));
        $fails = Database::one(
            "SELECT COUNT(*) c FROM login_attempts WHERE success=0 AND created_at > (NOW() - INTERVAL 15 MINUTE)
             AND (email=? OR ip=?)", [$email, $ip]);
        if ((int) $fails['c'] >= 8) {
            return ['ok' => false, 'error' => 'Too many failed attempts. Try again in 15 minutes.'];
        }
        $u = Database::one("SELECT u.*, t.status AS tenant_status FROM users u LEFT JOIN tenants t ON t.id=u.tenant_id WHERE u.email=?", [$email]);
        $good = $u !== null && password_verify($password, $u['password_hash']);
        Database::run("INSERT INTO login_attempts (email, ip, success) VALUES (?,?,?)", [$email, $ip, $good ? 1 : 0]);
        if (!$good) { return ['ok' => false, 'error' => 'Invalid email or password.']; }
        if ($u['email_verified_at'] === null) { return ['ok' => false, 'error' => 'Please verify your email address first.']; }
        if ($u['status'] !== 'active') { return ['ok' => false, 'error' => 'This account is not active.']; }
        if ($u['tenant_id'] !== null && $u['tenant_status'] !== 'active') { return ['ok' => false, 'error' => 'This business account is suspended. Contact support.']; }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            Database::run("UPDATE users SET password_hash=? WHERE id=?", [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        $_SESSION['epoch'] = (int) $u['session_epoch'];
        Database::run("UPDATE users SET last_login_at=NOW() WHERE id=?", [$u['id']]);
        self::$user = null; self::$perms = null;
        return ['ok' => true];
    }

    public static function logout(): void
    {
        self::$user = null; self::$perms = null;
        Session::destroy();
    }
}
