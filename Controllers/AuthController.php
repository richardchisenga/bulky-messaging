<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database, Env, Session, View};
use App\Services\{Audit, Mailer, Phone};

final class AuthController
{
    public function showLogin(): void
    {
        if (Auth::check()) { View::redirect('/app'); }
        View::render('auth/login', ['title' => 'Login']);
    }

    public function login(): void
    {
        $r = Auth::attempt((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
        if (!$r['ok']) { Session::flash('error', $r['error']); View::redirect('/login'); }
        Audit::log('auth.login');
        View::redirect('/app');
    }

    public function showRegister(): void
    {
        View::render('auth/register', ['title' => 'Create account', 'old' => [], 'errors' => []]);
    }

    public function register(): void
    {
        $in = array_map(static fn($v) => is_string($v) ? trim($v) : '', $_POST);
        $errors = [];
        $types = ['business', 'school', 'church', 'organisation', 'individual', 'other'];
        if (mb_strlen($in['business_name'] ?? '') < 2) { $errors['business_name'] = 'Enter your business name.'; }
        if (!in_array($in['business_type'] ?? '', $types, true)) { $errors['business_type'] = 'Choose a business type.'; }
        if (mb_strlen($in['name'] ?? '') < 2) { $errors['name'] = 'Enter the contact person\'s name.'; }
        $email = strtolower($in['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors['email'] = 'Enter a valid email address.'; }
        $phone = Phone::normalize($in['phone'] ?? '');
        if ($phone === null) { $errors['phone'] = 'Enter a valid phone number (e.g. 0977 123 456).'; }
        $pw = (string) ($_POST['password'] ?? '');
        if (strlen($pw) < 10) { $errors['password'] = 'Use at least 10 characters.'; }
        if ($pw !== (string) ($_POST['password_confirm'] ?? '')) { $errors['password_confirm'] = 'Passwords do not match.'; }
        if (empty($_POST['accept_terms'])) { $errors['accept_terms'] = 'You must accept the terms and privacy policy.'; }
        if (!$errors && Database::one("SELECT id FROM users WHERE email=?", [$email])) {
            // Same message as success to avoid account enumeration.
            Session::flash('success', 'Check your email to verify your account.');
            View::redirect('/login');
        }
        if ($errors) {
            View::render('auth/register', ['title' => 'Create account', 'old' => $in, 'errors' => $errors]); return;
        }

        $token = bin2hex(random_bytes(32));
        [$uid, $tid] = Database::tx(function () use ($in, $email, $phone, $pw, $token) {
            $tid = Database::insert("INSERT INTO tenants (name,business_type) VALUES (?,?)", [$in['business_name'], $in['business_type']]);
            $uid = Database::insert("INSERT INTO users (tenant_id,name,email,phone,password_hash) VALUES (?,?,?,?,?)",
                [$tid, $in['name'], $email, $phone, password_hash($pw, PASSWORD_DEFAULT)]);
            Database::run("INSERT INTO user_roles (user_id,role_id) SELECT ?, id FROM roles WHERE code='tenant_owner'", [$uid]);
            Database::run("INSERT INTO email_verifications (user_id,token_hash,expires_at) VALUES (?,?,NOW() + INTERVAL 24 HOUR)",
                [$uid, hash('sha256', $token)]);
            return [$uid, $tid];
        });
        Audit::log('tenant.registered', 'tenant', $tid, [], $tid, $uid);
        try { \App\Services\SubscriptionService::ensure($tid); } catch (\Throwable $e) { error_log('[trial] ' . $e->getMessage()); }
        $link = rtrim((string) Env::get('APP_URL', ''), '/') . '/verify-email/' . $token;
        $sent = Mailer::send($email, 'Verify your RYICHIE BULK MESSENGER account',
            "Hello {$in['name']},\n\nConfirm your email to activate your account (valid 24 hours):\n$link\n\nRYICHIE TECH");
        Session::flash($sent ? 'success' : 'error', $sent
            ? 'Account created. Check your email to verify your address.'
            : 'Account created, but the verification email could not be sent. Contact support.');
        View::redirect('/login');
    }

    public function verify(string $token): void
    {
        $row = Database::one("SELECT id,user_id FROM email_verifications WHERE token_hash=? AND used_at IS NULL AND expires_at > NOW()",
            [hash('sha256', $token)]);
        if (!$row) { Session::flash('error', 'This verification link is invalid or expired.'); View::redirect('/login'); }
        Database::tx(function () use ($row) {
            Database::run("UPDATE email_verifications SET used_at=NOW() WHERE id=?", [$row['id']]);
            Database::run("UPDATE users SET email_verified_at=NOW() WHERE id=?", [$row['user_id']]);
        });
        Session::flash('success', 'Email verified. You can now log in.');
        View::redirect('/login');
    }

    public function logout(): void
    {
        Audit::log('auth.logout');
        Auth::logout();
        Session::start();
        View::redirect('/');
    }

    public function showForgot(): void { View::render('auth/forgot', ['title' => 'Reset password']); }

    public function forgot(): void
    {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $u = filter_var($email, FILTER_VALIDATE_EMAIL) ? Database::one("SELECT id,name FROM users WHERE email=? AND status='active'", [$email]) : null;
        if ($u && !\App\Services\PasswordService::tooManyRecent((int) $u['id'])) {
            $raw = \App\Services\PasswordService::issue((int) $u['id'], 1);
            Mailer::send($email, 'Reset your RYICHIE BULK MESSENGER password', "Hello {$u['name']},\n\nReset your password (valid 1 hour):\n" . \App\Services\PasswordService::link($raw) . "\n\nIf you did not ask for this, ignore this email.");
        }
        Session::flash('success', 'If that address has an account, a reset link has been sent.'); // same reply either way
        View::redirect('/login');
    }

    public function showReset(string $token): void
    {
        if (!\App\Services\PasswordService::find($token)) { Session::flash('error', 'This link is invalid or has expired.'); View::redirect('/forgot'); }
        View::render('auth/reset', ['title' => 'Choose a password', 'token' => $token]);
    }

    public function reset(string $token): void
    {
        $err = \App\Services\PasswordService::set($token, (string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? ''));
        if ($err) { Session::flash('error', $err); View::redirect('/reset/' . $token); }
        Session::flash('success', 'Password saved. You can log in.');
        View::redirect('/login');
    }
}
