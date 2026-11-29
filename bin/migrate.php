<?php
declare(strict_types=1);
// Usage: php bin/migrate.php   (applies database/migrations/*.sql then seeds, each once)
require dirname(__DIR__) . '/bootstrap/app.php';
use App\Core\Database;

$pdo = Database::pdo();
$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(100) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$done = array_column(Database::all("SELECT name FROM schema_migrations"), 'name');
$files = array_merge(glob(dirname(__DIR__) . '/database/migrations/*.sql'), glob(dirname(__DIR__) . '/database/seeds/*.sql'));
foreach ($files as $f) {
    $name = basename(dirname($f)) . '/' . basename($f);
    if (in_array($name, $done, true)) { continue; }
    echo "Applying $name ... ";
    $pdo->exec((string) file_get_contents($f)); // DDL auto-commits in MySQL; migrations are written to be run once.
    Database::run("INSERT INTO schema_migrations (name) VALUES (?)", [$name]);
    echo "done\n";
}
echo "Up to date.\n";
