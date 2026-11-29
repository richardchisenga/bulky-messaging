<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Database;
use App\Services\{ContactService, TemplateService};

final class TemplateController extends Controller
{
    public function index(): void
    {
        $tid = $this->tid(); $q = trim((string) ($_GET['q'] ?? '')); $cat = trim((string) ($_GET['category'] ?? ''));
        $w = 'tenant_id=?'; $p = [$tid];
        if ($q !== '') { $w .= ' AND (name LIKE ? OR body LIKE ?)'; $l = ContactService::like($q); array_push($p, $l, $l); }
        if ($cat !== '') { $w .= ' AND category=?'; $p[] = $cat; }
        $this->show('templates/index', ['title' => 'Templates', 'rows' => Database::all("SELECT * FROM message_templates WHERE $w ORDER BY name", $p),
            'cats' => array_column(Database::all("SELECT DISTINCT category FROM message_templates WHERE tenant_id=? ORDER BY category", [$tid]), 'category'),
            'q' => $q, 'cat' => $cat, 'vars' => TemplateService::VARS, 't' => null, 'errors' => []]);
    }

    private function validate(int $tid, ?int $ignore): array
    {
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120);
        $cat = mb_substr(trim((string) ($_POST['category'] ?? '')) ?: 'general', 0, 60);
        $body = trim((string) ($_POST['body'] ?? ''));
        $e = [];
        if ($name === '') { $e['name'] = 'Enter a name.'; }
        elseif (Database::one("SELECT id FROM message_templates WHERE tenant_id=? AND name=? AND id<>?", [$tid, $name, $ignore ?? 0])) { $e['name'] = 'Name already used.'; }
        if ($body === '' || mb_strlen($body) > 1600) { $e['body'] = 'Message body is required (max 1600 characters).'; }
        $bad = TemplateService::unknown($body);
        if ($bad) { $e['body'] = 'Unsupported variable(s): ' . implode(', ', array_map(fn($b) => '{{' . $b . '}}', $bad)); }
        return [['name' => $name, 'category' => $cat, 'body' => $body], $e];
    }

    public function store(): void
    {
        $tid = $this->tid(); [$t, $e] = $this->validate($tid, null);
        if ($e) { $this->show('templates/index', ['title' => 'Templates', 'rows' => [], 'cats' => [], 'q' => '', 'cat' => '', 'vars' => TemplateService::VARS, 't' => $t, 'errors' => $e]); return; }
        Database::run("INSERT INTO message_templates (tenant_id,name,category,body) VALUES (?,?,?,?)", [$tid, $t['name'], $t['category'], $t['body']]);
        $this->go('/templates', 'Template created.');
    }

    private function load(int $tid, string $id): array
    {
        $t = Database::one("SELECT * FROM message_templates WHERE id=? AND tenant_id=?", [(int) $id, $tid]);
        if (!$t) { http_response_code(404); exit('Template not found.'); }
        return $t;
    }

    public function edit(string $id): void { $this->editView($this->load($this->tid(), $id), []); }

    private function editView(array $t, array $errors): void
    {
        $tid = $this->tid();
        $biz = (string) Database::one("SELECT name FROM tenants WHERE id=?", [$tid])['name'];
        $sample = ['first_name' => 'Mulenga', 'last_name' => 'Banda', 'phone_e164' => '+260977123456', 'custom_field' => 'Sample value'];
        $this->show('templates/edit', ['title' => 'Edit template', 't' => $t, 'errors' => $errors, 'vars' => TemplateService::VARS,
            'preview' => TemplateService::render((string) $t['body'], $sample, $biz)]);
    }

    public function update(string $id): void
    {
        $tid = $this->tid(); $t0 = $this->load($tid, $id); [$t, $e] = $this->validate($tid, (int) $t0['id']);
        if ($e) { $this->editView(['id' => $t0['id']] + $t, $e); return; }
        Database::run("UPDATE message_templates SET name=?,category=?,body=? WHERE id=? AND tenant_id=?", [$t['name'], $t['category'], $t['body'], $t0['id'], $tid]);
        $this->go('/templates/' . $t0['id'] . '/edit', 'Template saved.');
    }

    public function destroy(string $id): void
    {
        $tid = $this->tid(); $t = $this->load($tid, $id);
        Database::run("DELETE FROM message_templates WHERE id=? AND tenant_id=?", [$t['id'], $tid]);
        $this->go('/templates', 'Template deleted.');
    }
}
