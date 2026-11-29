<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class ConsentService
{
    public static function isSuppressed(int $tid, string $phone): bool
    {
        return Database::one("SELECT id FROM suppression_list WHERE tenant_id=? AND phone_e164=?", [$tid, $phone]) !== null;
    }

    /**
     * Change a contact's consent. Opt-in needs a recorded source and is refused while the
     * number is suppressed. Opt-out always suppresses. Returns an error string or null.
     */
    public static function set(int $tid, int $contactId, string $status, ?string $source, ?int $userId): ?string
    {
        if (!in_array($status, ['opted_in', 'opted_out', 'unknown'], true)) { return 'Invalid consent status.'; }
        $c = Database::one("SELECT id,phone_e164,consent_status FROM contacts WHERE id=? AND tenant_id=?", [$contactId, $tid]);
        if (!$c) { return 'Contact not found.'; }
        $source = $source !== null ? mb_substr(trim($source), 0, 190) : null;
        if ($status === 'opted_in') {
            if ($source === null || $source === '') { return 'Record how consent was obtained (source).'; }
            if (self::isSuppressed($tid, $c['phone_e164'])) { return 'This number is on the suppression list. Remove it there first, with a reason.'; }
        }
        if ($c['consent_status'] === $status) { return null; }
        Database::tx(function () use ($tid, $c, $status, $source, $userId) {
            Database::run("UPDATE contacts SET consent_status=?, consent_at=NOW(), consent_source=? WHERE id=? AND tenant_id=?",
                [$status, $source, $c['id'], $tid]);
            Database::run("INSERT INTO consent_records (tenant_id,contact_id,phone_e164,status,source,recorded_by) VALUES (?,?,?,?,?,?)",
                [$tid, $c['id'], $c['phone_e164'], $status, $source, $userId]);
            if ($status === 'opted_out') {
                Database::run("INSERT IGNORE INTO suppression_list (tenant_id,phone_e164,reason) VALUES (?,?, 'opted_out')", [$tid, $c['phone_e164']]);
            }
            Database::run("INSERT INTO contact_activity (tenant_id,contact_id,action,detail,user_id) VALUES (?,?,?,?,?)",
                [$tid, $c['id'], 'consent.' . $status, $source, $userId]);
        });
        return null;
    }
}
