<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Database};
use App\Services\{Audit, ConsentService, ContactService, Csv, CsvImporter};

final class ContactController extends Controller
{
    private const PER = 25;

    public function index(): void
    {
        $tid = $this->tid(); $page = $this->page();
        [$w, $p] = ContactService::filters($tid, $_GET);
        $total = (int) Database::one("SELECT COUNT(*) c FROM contacts c WHERE $w", $p)['c'];
        $off = ($page - 1) * self::PER; $per = self::PER;
        $rows = Database::all("SELECT c.*, (SELECT GROUP_CONCAT(tag ORDER BY tag SEPARATOR ', ') FROM contact_tags t WHERE t.contact_id=c.id) tags
            FROM contacts c WHERE $w ORDER BY c.id DESC LIMIT $per OFFSET $off", $p);
        $this->show('contacts/index', ['title' => 'Contacts', 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per,
            'groups' => Database::all("SELECT id,name FROM contact_groups WHERE tenant_id=? ORDER BY name", [$tid]), 'q' => $_GET]);
    }

    public function form(): void
    {
        $this->show('contacts/form', ['title' => 'Add contact', 'c' => ['country' => 'ZM', 'consent_status' => 'unknown'], 'errors' => [], 'action' => '/contacts']);
    }

    public function store(): void
    {
        $tid = $this->tid();
        [$c, $e] = ContactService::clean($tid, $_POST);
        if ($lim = \App\Services\SubscriptionService::contactBlocker($tid)) { $e['first_name'] = $lim; }
        if ($e) { $this->show('contacts/form', ['title' => 'Add contact', 'c' => $_POST, 'errors' => $e, 'action' => '/contacts']); return; }
        try { $id = ContactService::create($tid, $c, Auth::id()); }
        catch (\RuntimeException $x) { $this->show('contacts/form', ['title' => 'Add contact', 'c' => $_POST, 'errors' => ['consent_source' => $x->getMessage()], 'action' => '/contacts']); return; }
        $this->go('/contacts/' . $id, 'Contact added.');
    }

    private function load(int $tid, string $id): array
    {
        $c = Database::one("SELECT c.*, (SELECT GROUP_CONCAT(tag SEPARATOR ', ') FROM contact_tags t WHERE t.contact_id=c.id) tags
            FROM contacts c WHERE c.id=? AND c.tenant_id=?", [(int) $id, $tid]);
        if (!$c) { http_response_code(404); exit('Contact not found.'); }
        return $c;
    }

    public function view(string $id): void
    {
        $tid = $this->tid(); $c = $this->load($tid, $id);
        $this->show('contacts/view', ['title' => trim($c['first_name'] . ' ' . $c['last_name']), 'c' => $c,
            'groups' => Database::all("SELECT g.id,g.name FROM contact_groups g JOIN contact_group_members m ON m.group_id=g.id WHERE m.contact_id=? AND g.tenant_id=?", [$c['id'], $tid]),
            'activity' => Database::all("SELECT action,detail,created_at FROM contact_activity WHERE contact_id=? AND tenant_id=? ORDER BY id DESC LIMIT 50", [$c['id'], $tid]),
            'consents' => Database::all("SELECT status,source,created_at FROM consent_records WHERE contact_id=? AND tenant_id=? ORDER BY id DESC LIMIT 20", [$c['id'], $tid])]);
    }

    public function edit(string $id): void
    {
        $c = $this->load($this->tid(), $id); $c['phone'] = $c['phone_e164'];
        $this->show('contacts/form', ['title' => 'Edit contact', 'c' => $c, 'errors' => [], 'action' => '/contacts/' . $c['id']]);
    }

    public function update(string $id): void
    {
        $tid = $this->tid(); $c0 = $this->load($tid, $id);
        [$c, $e] = ContactService::clean($tid, $_POST, (int) $c0['id']);
        $err = $e ? null : ContactService::update($tid, (int) $c0['id'], $c, Auth::id());
        if ($err !== null) { $e['consent_source'] = $err; }
        if ($e) { $this->show('contacts/form', ['title' => 'Edit contact', 'c' => $_POST, 'errors' => $e, 'action' => '/contacts/' . $c0['id']]); return; }
        $this->go('/contacts/' . $c0['id'], 'Contact updated.');
    }

    public function destroy(string $id): void
    {
        $n = ContactService::delete($this->tid(), [(int) $id]);
        Audit::log('contact.deleted', 'contact', (int) $id);
        $this->go('/contacts', $n ? 'Contact deleted.' : 'Contact not found.', $n ? 'success' : 'error');
    }

    public function bulk(): void
    {
        $tid = $this->tid(); $ids = ContactService::owned($tid, $this->ids('ids'));
        if (!$ids) { $this->go('/contacts', 'Select at least one contact.', 'error'); }
        $in = implode(',', array_fill(0, count($ids), '?'));
        switch ($_POST['action'] ?? '') {
            case 'delete':
                ContactService::delete($tid, $ids); Audit::log('contact.bulk_deleted', 'contact', null, ['count' => count($ids)]);
                $this->go('/contacts', count($ids) . ' contact(s) deleted.');
            case 'group':
                $g = Database::one("SELECT id FROM contact_groups WHERE id=? AND tenant_id=?", [(int) ($_POST['group_id'] ?? 0), $tid]);
                if (!$g) { $this->go('/contacts', 'Choose a group.', 'error'); }
                Database::run("INSERT IGNORE INTO contact_group_members (group_id,contact_id,tenant_id) SELECT ?, id, tenant_id FROM contacts WHERE tenant_id=? AND id IN ($in)", [$g['id'], $tid, ...$ids]);
                $this->go('/contacts', 'Added to group.');
            case 'tag':
                $tags = ContactService::parseTags((string) ($_POST['tag'] ?? ''));
                if (!$tags) { $this->go('/contacts', 'Enter a tag.', 'error'); }
                foreach ($ids as $i) { foreach ($tags as $t) { Database::run("INSERT IGNORE INTO contact_tags (contact_id,tenant_id,tag) VALUES (?,?,?)", [$i, $tid, $t]); } }
                $this->go('/contacts', 'Tag applied.');
        }
        $this->go('/contacts', 'Unknown action.', 'error');
    }

    public function export(): void
    {
        $tid = $this->tid(); [$w, $p] = ContactService::filters($tid, $_GET);
        $rows = Database::all("SELECT first_name,last_name,phone_e164,email,country,consent_status,consent_at,consent_source,created_at FROM contacts c WHERE $w ORDER BY c.id", $p);
        Audit::log('contact.exported', null, null, ['count' => count($rows)]);
        Csv::send('contacts-' . date('Ymd') . '.csv', ['first_name', 'last_name', 'phone', 'email', 'country', 'consent_status', 'consent_at', 'consent_source', 'created_at'], $rows);
    }

    public function sample(): void
    {
        Csv::send('contacts-sample.csv', ['first_name', 'last_name', 'phone', 'email', 'country', 'tags', 'consent'], [
            ['Mulenga', 'Banda', '0977123456', 'mulenga@example.com', 'ZM', 'vip;lusaka', 'yes'],
            ['Chanda', 'Phiri', '+260966123456', '', 'ZM', 'customers', 'no']]);
    }

    public function importForm(): void
    {
        $this->show('contacts/import', ['title' => 'Import contacts', 'stage' => 'upload',
            'recent' => Database::all("SELECT * FROM contact_imports WHERE tenant_id=? ORDER BY id DESC LIMIT 10", [$this->tid()])]);
    }

    public function importUpload(): void
    {
        $tid = $this->tid(); $f = $_FILES['csv'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) { $this->go('/contacts/import', 'Upload failed. Choose a CSV file.', 'error'); }
        if ($f['size'] > CsvImporter::MAX_BYTES) { $this->go('/contacts/import', 'File too large (max 5 MB).', 'error'); }
        if (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'csv') { $this->go('/contacts/import', 'Only .csv files are accepted.', 'error'); }
        $head = (string) file_get_contents($f['tmp_name'], false, null, 0, 4096);
        if (str_contains($head, "\0")) { $this->go('/contacts/import', 'This does not look like a text CSV file.', 'error'); }
        $token = bin2hex(random_bytes(16));
        move_uploaded_file($f['tmp_name'], CsvImporter::dir($tid) . '/' . $token . '.csv');
        file_put_contents(CsvImporter::dir($tid) . '/' . $token . '.name', mb_substr(basename($f['name']), 0, 190));
        $this->go('/contacts/import/' . $token);
    }

    private function importState(int $tid, string $token): array
    {
        $file = CsvImporter::path($tid, $token);
        if (!$file) { $this->go('/contacts/import', 'Import session not found or already completed.', 'error'); }
        [$headers, $rows] = CsvImporter::read($file);
        if (count($rows) > CsvImporter::MAX_ROWS) { $this->go('/contacts/import', 'Too many rows (max ' . CsvImporter::MAX_ROWS . ').', 'error'); }
        return [$file, $headers, $rows];
    }

    public function importPreview(string $token): void
    {
        $tid = $this->tid(); [, $headers, $rows] = $this->importState($tid, $token);
        $map = CsvImporter::autoMap($headers);
        $this->preview($tid, $token, $headers, $rows, $map, true, '');
    }

    private function preview(int $tid, string $token, array $headers, array $rows, array $map, bool $consentOk, string $source): void
    {
        $known = CsvImporter::knownPhones($tid); $cc = ContactService::countryCode($tid); $sample = [];
        $counts = ['ok' => 0, 'duplicate' => 0, 'invalid_phone' => 0, 'missing_name' => 0, 'invalid_email' => 0];
        foreach ($rows as $i => $r) {
            $res = CsvImporter::check($r, $map, $cc, $known, $consentOk && $source !== '');
            $counts[$res['status']]++;
            if ($i < 15) { $sample[] = [$r, $res]; }
        }
        $this->show('contacts/import', ['title' => 'Import preview', 'stage' => 'preview', 'token' => $token, 'headers' => $headers, 'map' => $map,
            'counts' => $counts, 'sample' => $sample, 'total' => count($rows), 'source' => $source,
            'groups' => Database::all("SELECT id,name FROM contact_groups WHERE tenant_id=? ORDER BY name", [$tid])]);
    }

    public function importRun(string $token): void
    {
        $tid = $this->tid(); [$file, $headers, $rows] = $this->importState($tid, $token);
        $map = [];
        foreach (array_keys(CsvImporter::FIELDS) as $f) {
            $v = $_POST['map'][$f] ?? ''; if ($v !== '' && ctype_digit((string) $v) && (int) $v < count($headers)) { $map[$f] = (int) $v; }
        }
        $source = trim((string) ($_POST['consent_source'] ?? ''));
        $confirmed = !empty($_POST['consent_confirm']);
        if (!isset($map['phone']) || !isset($map['first_name'])) {
            $this->go('/contacts/import/' . $token, 'Map at least First name and Phone.', 'error');
        }
        if (empty($_POST['commit'])) { $this->preview($tid, $token, $headers, $rows, $map, $confirmed, $source); return; }
        if (isset($map['consent']) && $confirmed && $source === '') { $this->go('/contacts/import/' . $token, 'Enter the consent source to import opted-in contacts.', 'error'); }

        $gid = (int) ($_POST['group_id'] ?? 0);
        if ($gid && !Database::one("SELECT id FROM contact_groups WHERE id=? AND tenant_id=?", [$gid, $tid])) { $gid = 0; }
        $known = CsvImporter::knownPhones($tid); $cc = ContactService::countryCode($tid);
        $n = ['ok' => 0, 'duplicate' => 0, 'invalid' => 0]; $errors = [];
        $uid = Auth::id(); $room = \App\Services\SubscriptionService::contactRoom($tid); $capped = 0;
        foreach ($rows as $i => $r) {
            $res = CsvImporter::check($r, $map, $cc, $known, $confirmed && $source !== '');
            if ($res['status'] === 'ok' && $n['ok'] >= $room) { $capped++; continue; } // plan contact limit
            if ($res['status'] === 'duplicate') { $n['duplicate']++; continue; }
            if ($res['status'] !== 'ok') { $n['invalid']++; if (count($errors) < 50) { $errors[] = ['row' => $i + 2, 'reason' => $res['status']]; } continue; }
            $d = $res['data'];
            Database::tx(function () use ($tid, $d, $source, $gid, $uid) {
                $id = Database::insert("INSERT INTO contacts (tenant_id,first_name,last_name,phone_e164,email,country) VALUES (?,?,?,?,?,?)",
                    [$tid, $d['first_name'], $d['last_name'], $d['phone'], $d['email'], $d['country']]);
                ContactService::setTags($tid, $id, $d['tags']);
                Database::run("INSERT INTO contact_activity (tenant_id,contact_id,action,detail,user_id) VALUES (?,?, 'imported', 'csv', ?)", [$tid, $id, $uid]);
                if ($d['consent'] !== 'unknown') { ConsentService::set($tid, $id, $d['consent'], $d['consent'] === 'opted_in' ? $source : 'csv import', $uid); }
                if ($gid) { Database::run("INSERT IGNORE INTO contact_group_members (group_id,contact_id,tenant_id) VALUES (?,?,?)", [$gid, $id, $tid]); }
            });
            $n['ok']++;
        }
        $name = is_file(substr($file, 0, -4) . '.name') ? (string) file_get_contents(substr($file, 0, -4) . '.name') : 'upload.csv';
        Database::run("INSERT INTO contact_imports (tenant_id,user_id,filename,total_rows,imported,duplicates,invalid,consent_source,errors) VALUES (?,?,?,?,?,?,?,?,?)",
            [$tid, $uid, $name, count($rows), $n['ok'], $n['duplicate'], $n['invalid'], $source ?: null, $errors ? json_encode($errors) : null]);
        Audit::log('contact.imported', null, null, $n);
        @unlink($file); @unlink(substr($file, 0, -4) . '.name');
        $this->go('/contacts', "Import finished: {$n['ok']} added, {$n['duplicate']} duplicates skipped, {$n['invalid']} invalid." . ($capped ? " $capped valid row(s) were NOT imported because your plan's contact limit was reached." : ''), $capped ? 'error' : 'success');
    }
}
