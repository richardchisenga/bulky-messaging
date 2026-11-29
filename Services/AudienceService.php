<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class AudienceService
{
    /**
     * Walk the campaign audience in chunks. Eligible = opted_in AND not suppressed AND all variables resolve.
     * Calls $onEligible(contact, text, analysis) for each eligible contact.
     * @return array{total:int,eligible:int,segments:int,excluded:array<string,int>,encodings:array<string,int>}
     */
    public static function scan(int $tid, array $campaign, ?callable $onEligible = null): array
    {
        $groups = array_values(array_filter(array_map('intval', json_decode((string) $campaign['group_ids'], true) ?: [])));
        $st = ['total' => 0, 'eligible' => 0, 'segments' => 0, 'encodings' => [],
               'excluded' => ['no_consent' => 0, 'opted_out' => 0, 'suppressed' => 0, 'unresolved_variables' => 0]];
        if (!$groups) { return $st; }
        $biz = (string) Database::one("SELECT name FROM tenants WHERE id=?", [$tid])['name'];
        $in = implode(',', array_fill(0, count($groups), '?'));
        $last = 0;
        while (true) {
            $rows = Database::all(
                "SELECT c.id,c.first_name,c.last_name,c.phone_e164,c.custom_field,c.consent_status,
                        EXISTS(SELECT 1 FROM suppression_list s WHERE s.tenant_id=c.tenant_id AND s.phone_e164=c.phone_e164) AS suppressed
                 FROM contacts c
                 JOIN contact_group_members m ON m.contact_id=c.id AND m.tenant_id=c.tenant_id
                 JOIN contact_groups g ON g.id=m.group_id AND g.tenant_id=c.tenant_id
                 WHERE c.tenant_id=? AND g.id IN ($in) AND c.id>?
                 GROUP BY c.id ORDER BY c.id LIMIT 1000", [$tid, ...$groups, $last]);
            if (!$rows) { break; }
            foreach ($rows as $c) {
                $last = (int) $c['id']; $st['total']++;
                if ($c['consent_status'] === 'opted_out') { $st['excluded']['opted_out']++; continue; }
                if ($c['consent_status'] !== 'opted_in') { $st['excluded']['no_consent']++; continue; }
                if ((int) $c['suppressed'] === 1) { $st['excluded']['suppressed']++; continue; }
                $r = TemplateService::render((string) $campaign['body'], $c, $biz);
                if ($r['unresolved']) { $st['excluded']['unresolved_variables']++; continue; }
                $a = SmsSegmenter::analyse($r['text']);
                $st['eligible']++; $st['segments'] += $a['segments'];
                $st['encodings'][$a['encoding']] = ($st['encodings'][$a['encoding']] ?? 0) + 1;
                if ($onEligible) { $onEligible($c, $r['text'], $a); }
            }
        }
        return $st;
    }
}
