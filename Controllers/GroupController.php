<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Database;

final class GroupController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid();
        $rows = Database::all("SELECT g.*, (SELECT COUNT(*) FROM contact_group_members m WHERE m.group_id=g.id) members
            FROM contact_groups g WHERE g.tenant_id=? ORDER BY g.name", [$tid]);
        $this->show('groups/index', ['title' => 'Contact groups', 'rows' => $rows]);
    }

    public function store(): void
    {
        $tid = $this->tid(); $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 100);
        if ($name === '') { $this->go('/groups', 'Enter a group name.', 'error'); }
        if (Database::one("SELECT id FROM contact_groups WHERE tenant_id=? AND name=?", [$tid, $name])) { $this->go('/groups', 'A group with that name exists.', 'error'); }
        Database::run("INSERT INTO contact_groups (tenant_id,name,description) VALUES (?,?,?)",
            [$tid, $name, mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 255) ?: null]);
        $this->go('/groups', 'Group created.');
    }

    private function load(int $tid, string $id): array
    {
        $g = Database::one("SELECT * FROM contact_groups WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        if (!$g) { http_response_code(404); exit('Group not found.'); }
        return $g;
    }

    public function view(string $id): void
    {
        $tid = $this->tid(); $g = $this->load($tid, $id); $page = $this->page(); $per = 25; $off = ($page - 1) * $per;
        $total = (int) Database::one("SELECT COUNT(*) c FROM contact_group_members WHERE group_id=?", [$g['id']])['c'];
        $rows = Database::all("SELECT c.id,c.first_name,c.last_name,c.phone_e164,c.consent_status FROM contact_group_members m
            JOIN contacts c ON c.id=m.contact_id AND c.tenant_id=m.tenant_id WHERE m.group_id=? AND m.tenant_id=? ORDER BY c.first_name LIMIT $per OFFSET $off", [$g['id'], $tid]);
        $this->show('groups/view', ['title' => $g['name'], 'g' => $g, 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per]);
    }

    public function update(string $id): void
    {
        $tid = $this->tid(); $g = $this->load($tid, $id); $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 100);
        if ($name === '') { $this->go('/groups/' . $g['id'], 'Enter a group name.', 'error'); }
        if (Database::one("SELECT id FROM contact_groups WHERE tenant_id=? AND name=? AND id<>?", [$tid, $name, $g['id']])) { $this->go('/groups/' . $g['id'], 'Name already used.', 'error'); }
        Database::run("UPDATE contact_groups SET name=?, description=? WHERE id=? AND tenant_id=?",
            [$name, mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 255) ?: null, $g['id'], $tid]);
        $this->go('/groups/' . $g['id'], 'Group updated.');
    }

    public function destroy(string $id): void
    {
        $tid = $this->tid(); $g = $this->load($tid, $id);
        Database::run("DELETE FROM contact_groups WHERE id=? AND tenant_id=?", [$g['id'], $tid]); // members removed by FK; contacts kept
        $this->go('/groups', 'Group deleted. Contacts were not deleted.');
    }

    public function removeMembers(string $id): void
    {
        $tid = $this->tid(); $g = $this->load($tid, $id); $ids = $this->ids('ids');
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            Database::run("DELETE FROM contact_group_members WHERE group_id=? AND tenant_id=? AND contact_id IN ($in)", [$g['id'], $tid, ...$ids]);
        }
        $this->go('/groups/' . $g['id'], 'Removed from group.');
    }
}
