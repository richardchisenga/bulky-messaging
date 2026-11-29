<?php
declare(strict_types=1);
// Usage: php bin/create-admin.php "Full Name" admin@example.com   (password prompted)
require dirname(__DIR__) . '/bootstrap/app.php';
use App\Core\Database;

[$_, $name, $email] = $argv + [null, null, null];
if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Usage: php bin/create-admin.php \"Name\" email\n"); exit(1); }
echo 'Password (min 12 chars, input visible): ';
$pw = trim((string) fgets(STDIN));
if (strlen($pw) < 12) { fwrite(STDERR, "Password too short.\n"); exit(1); }
$id = Database::insert("INSERT INTO users (tenant_id,name,email,password_hash,email_verified_at) VALUES (NULL,?,?,?,NOW())",
    [$name, strtolower($email), password_hash($pw, PASSWORD_DEFAULT)]);
Database::run("INSERT INTO user_roles (user_id,role_id) SELECT ?, id FROM roles WHERE code='super_admin'", [$id]);
echo "Super administrator created (user #$id).\n";
