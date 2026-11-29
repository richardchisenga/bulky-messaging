<?php
declare(strict_types=1);
// Usage: php bin/poll-status.php [--once]  (or cron every minute with --once). Updates delivery status from Zambox.
require dirname(__DIR__) . '/bootstrap/app.php';
use App\Services\{QueueService, StatusPoller};

$once = in_array('--once', $argv, true);
do {
    try { $r = StatusPoller::run(100); QueueService::heartbeat('poller', $r['checked']); echo date('c') . ' ' . json_encode($r) . "\n"; }
    catch (\Throwable $e) { error_log('[poller] ' . $e->getMessage()); }
    if (!$once) { sleep(30); }
} while (!$once);
