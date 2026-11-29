<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\{Billing, SubscriptionService};

final class SubscriptionController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid();
        $this->show('subscription/index', ['title' => 'Subscription', 's' => SubscriptionService::ensure($tid), 'use' => SubscriptionService::usage($tid),
            'plans' => Database::all("SELECT * FROM plans WHERE active=1 ORDER BY sort"), 'w' => Billing::wallet($tid)]);
    }

    public function change(): void
    {
        $err = SubscriptionService::change($this->tid(), (int) ($_POST['plan_id'] ?? 0), (string) ($_POST['cycle'] ?? ''), Auth::id());
        $this->go('/subscription', $err ?? 'Subscription updated.', $err ? 'error' : 'success');
    }

    public function cancel(): void
    {
        $ok = SubscriptionService::cancel($this->tid());
        $this->go('/subscription', $ok ? 'Your plan will end at the close of the current period and will not renew.' : 'Nothing to cancel.', $ok ? 'success' : 'error');
    }
}
