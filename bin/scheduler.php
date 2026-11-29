<?php
declare(strict_types=1);
// Cron (every minute): * * * * * php /var/www/rbm/bin/scheduler.php
// Housekeeping that does not need a long-running process. The worker also does these each loop.
require dirname(__DIR__) . '/bootstrap/app.php';
use App\Services\QueueService;

$n = QueueService::promoteScheduled();
$r = QueueService::recoverStale();
$sub = App\Services\SubscriptionService::tick();
echo date('c') . " promoted=$n recovered=$r subs=" . json_encode($sub) . "\n";
