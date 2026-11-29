<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class ContactService
{
    public static function countryCode(int $tid): string
    {
        return (string) (Database::one("SELECT phone_country_code c FROM tenants WHERE id=?", [$tid])['c'] ?? '260');
    }

    /** @return string[] normalised unique tags */
    public static function parseTags(string $raw): array
    {
        $tags = [];
        foreach (preg_split('/[,;]+/', mb_strtolower($raw)) ?: [] as $t) {
            $t = mb_substr(trim($t), 0, 30);
            if ($t !== '') { $tags[$t] = $t; }
        }
        return array_slice(array_values($tags), 0, 20);
    }

    /** @return array{0:array,1:array} [clean, errors] */
    public static function clean(int $tid, array $in, ?int $ignoreId = null): array
    {
        $e = [];
        $first = trim((string) ($in['first_name'] ?? ''));
        if ($first === '' || mb_strlen($first) > 100) { $e['first_name'] = 'First name is required (max 100 characters).'; }
        $last = mb_substr(trim((string) ($in['last_name'] ?? '')), 0, 100);
        $phone = Phone::normalize((string) ($in['phone'] ?? ''), self::countryCode($tid));
        if ($phone === null) { $e['phone'] = 'Enter a valid phone number.'; }
        elseif (Database::one("SELECT id FROM contacts WHERE tenant_id=? AND phone_e164=? AND id<>?", [$tid, $phone, $ignoreId ?? 0])) {
            $e['phone'] = 'A contact with this number already exists.';
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $e['email'] = 'Invalid email address.'; }
        $country = strtoupper(trim((string) ($in['country'] ?? 'ZM')));
        if (!preg_match('/^[A-Z]{2}$/', $country)) { $e['country'] = 'Use a 2-letter country code, e.g. ZM.'; }
        $status = (string) ($in['consent_status'] ?? 'unknown');
        if (!in_array($status, ['opted_in', 'opted_out', 'unknown'], true)) { $status = 'unknown'; }
        $source = trim((string) ($in['consent_source'] ?? ''));
        if ($status === 'opted_in' && $source === '') { $e['consent_source'] = 'Record how consent was obtained.'; }
        return [[
            'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'email' => $email === '' ? null : $email,
            'country' => $country, 'custom_field' => mb_substr(trim((string) ($in['custom_field'] ?? '')), 0, 255) ?: null,
            'consent_status' => $status, 'consent_source' => $source === '' ? null : mb_substr($source, 0, 190),
            'tags' => self::parseTags((string) ($in['tags'] ?? '')),
        ], $e];
    }

    public static function create(int $tid, array $c, ?int $userId): int
    {
        return Database::tx(function () use ($tid, $c, $userId) {
            $id = Database::insert(
                "INSERT INTO contacts (tenant_id,first_name,last_name,phone_e164,email,country,custom_field) VALUES (?,?,?,?,?,?,?)",
                [$tid, $c['first_name'], $c['last_name'], $c['phone'], $c['email'], $c['country'], $c['custom_field']]);
            self::setTags($tid, $id, $c['tags']);
            Database::run("INSERT INTO contact_activity (tenant_id,contact_id,action,user_id) VALUES (?,?, 'created', ?)", [$tid, $id, $userId]);
            if ($c['consent_status'] !== 'unknown') {
                $err = ConsentService::set($tid, $id, $c['consent_status'], $c['consent_source'], $userId);
                if ($err !== null) { throw new \RuntimeException($err); }
            }
            return $id;
        });
    }

    public static function update(int $tid, int $id, array $c, ?int $userId): ?string
    {
        if (!Database::one("SELECT id FROM contacts WHERE id=? AND tenant_id=?", [$id, $tid])) { return 'Contact not found.'; }
        try {
            Database::tx(function () use ($tid, $id, $c, $userId) {
                Database::run(
                    "UPDATE contacts SET first_name=?,last_name=?,phone_e164=?,email=?,country=?,custom_field=? WHERE id=? AND tenant_id=?",
                    [$c['first_name'], $c['last_name'], $c['phone'], $c['email'], $c['country'], $c['custom_field'], $id, $tid]);
                self::setTags($tid, $id, $c['tags']);
                Database::run("INSERT INTO contact_activity (tenant_id,contact_id,action,user_id) VALUES (?,?, 'updated', ?)", [$tid, $id, $userId]);
                $err = ConsentService::set($tid, $id, $c['consent_status'], $c['consent_source'], $userId);
                if ($err !== null) { throw new \RuntimeException($err); }
            });
        } catch (\RuntimeException $e) { return $e->getMessage(); }
        return null;
    }

    public static function setTags(int $tid, int $id, array $tags): void
    {
        Database::run("DELETE FROM contact_tags WHERE contact_id=? AND tenant_id=?", [$id, $tid]);
        foreach ($tags as $t) { Database::run("INSERT IGNORE INTO contact_tags (contact_id,tenant_id,tag) VALUES (?,?,?)", [$id, $tid, $t]); }
    }

    /** @return int[] ids that actually belong to the tenant */
    public static function owned(int $tid, array $ids): array
    {
        if (!$ids) { return []; }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return array_map('intval', array_column(Database::all("SELECT id FROM contacts WHERE tenant_id=? AND id IN ($in)", [$tid, ...$ids]), 'id'));
    }

    public static function delete(int $tid, array $ids): int
    {
        $ids = self::owned($tid, $ids);
        if (!$ids) { return 0; }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return Database::run("DELETE FROM contacts WHERE tenant_id=? AND id IN ($in)", [$tid, ...$ids]);
    }

    /** Escape LIKE wildcards in user search text. */
    public static function like(string $s): string
    {
        return '%' . addcslashes($s, '%_\\') . '%';
    }

    /** @return array{0:string,1:array} [where-sql, params] for list/export filters */
    public static function filters(int $tid, array $q): array
    {
        $w = ['c.tenant_id=?']; $p = [$tid];
        $s = trim((string) ($q['q'] ?? ''));
        if ($s !== '') {
            $w[] = "(c.first_name LIKE ? OR c.last_name LIKE ? OR c.phone_e164 LIKE ? OR c.email LIKE ?)";
            $l = self::like($s); array_push($p, $l, $l, $l, $l);
        }
        if (in_array($q['consent'] ?? '', ['opted_in', 'opted_out', 'unknown'], true)) { $w[] = 'c.consent_status=?'; $p[] = $q['consent']; }
        if ((int) ($q['group_id'] ?? 0) > 0) {
            $w[] = "c.id IN (SELECT contact_id FROM contact_group_members WHERE group_id=? AND tenant_id=?)"; array_push($p, (int) $q['group_id'], $tid);
        }
        $t = trim((string) ($q['tag'] ?? ''));
        if ($t !== '') { $w[] = "c.id IN (SELECT contact_id FROM contact_tags WHERE tenant_id=? AND tag=?)"; array_push($p, $tid, mb_strtolower($t)); }
        return [implode(' AND ', $w), $p];
    }
}
