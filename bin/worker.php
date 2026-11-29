<?php
declare(strict_types=1);
// Usage: php bin/worker.php [--once]   Run under Supervisor/systemd so it restarts on exit.
require dirname(__DIR__) . '/bootstrap/app.php';
use App\Services\QueueService;

$once = in_array('--once', $argv, true);
$name = (gethostname() ?: 'host') . ':' . getmypid();
$stop = false;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $s) { pcntl_signal($s, function () use (&$stop) { $stop = true; }); }
}
echo "[worker $name] started (SMS_MODE=" . App\Integrations\Providers::mode() . ")\n";
do {
    try {
        QueueService::recoverStale();
        QueueService::promoteScheduled();
        QueueService::autoReconcile();
        $ids = QueueService::claim($name, 25);
        foreach ($ids as $id) {
            if ($stop) { break; }
            try { QueueService::process($id); }
            catch (\Throwable $e) { error_log('[worker] job ' . $id . ': ' . get_class($e) . ' ' . $e->getMessage()); }
        }
        QueueService::heartbeat('worker', count($ids));
        if (!$ids && !$once) { sleep(2); }
    } catch (\Throwable $e) {
        error_log('[worker] loop error: ' . $e->getMessage());
        if (!$once) { sleep(5); }
    }
} while (!$once && !$stop);
echo "[worker $name] stopped\n";
