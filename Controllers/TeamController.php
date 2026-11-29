<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\{SubscriptionService, TeamService};

final class TeamController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid(); $s = SubscriptionService::ensure($tid);
        $this->show('team/index', ['title' => 'Team members', 'me' => Auth::id(), 'roles' => TeamService::ROLES, 'cap' => $s ? (int) $s['max_users'] : 0,
            'rows' => Database::all("SELECT u.id,u.name,u.email,u.status,u.last_login_at,u.email_verified_at,(SELECT r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id LIMIT 1) role FROM users u WHERE u.tenant_id=? ORDER BY u.id", [$tid])]);
    }

    public function invite(): void
    {
        $err = TeamService::invite($this->tid(), (string) ($_POST['name'] ?? ''), (string) ($_POST['email'] ?? ''), (string) ($_POST['role'] ?? ''), Auth::id());
        $this->go('/team', $err ?? 'Invitation sent.', $err ? 'error' : 'success');
    }

    public function role(string $id): void
    {
        $err = TeamService::setRole($this->tid(), (int) $id, (string) ($_POST['role'] ?? ''), Auth::id());
        $this->go('/team', $err ?? 'Role updated.', $err ? 'error' : 'success');
    }

    public function status(string $id): void
    {
        $err = TeamService::setStatus($this->tid(), (int) $id, (string) ($_POST['status'] ?? ''), Auth::id());
        $this->go('/team', $err ?? 'Updated.', $err ? 'error' : 'success');
    }
}
