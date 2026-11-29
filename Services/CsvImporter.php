<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class CsvImporter
{
    public const FIELDS = ['first_name' => 'First name', 'last_name' => 'Last name', 'phone' => 'Phone', 'email' => 'Email',
        'country' => 'Country', 'tags' => 'Tags', 'consent' => 'Consent (yes/no)'];
    public const MAX_ROWS = 20000;
    public const MAX_BYTES = 5_242_880;

    public static function dir(int $tid): string
    {
        $d = dirname(__DIR__, 2) . '/storage/imports/' . $tid;
        if (!is_dir($d)) { mkdir($d, 0750, true); }
        return $d;
    }

    public static function path(int $tid, string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) { return null; }
        $f = self::dir($tid) . '/' . $token . '.csv';
        return is_file($f) ? $f : null;
    }

    /** @return array{0:array,1:array} [headers, rows] */
    public static function read(string $file, int $limit = self::MAX_ROWS): array
    {
        $h = fopen($file, 'r'); $headers = null; $rows = [];
        while (($r = fgetcsv($h)) !== false && count($rows) < $limit + 1) {
            if ($r === [null]) { continue; }
            if ($headers === null) { $headers = array_map(fn($x) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $x)), $r); continue; }
            $rows[] = $r;
        }
        fclose($h);
        return [$headers ?? [], $rows];
    }

    public static function autoMap(array $headers): array
    {
        $alias = ['first_name' => ['firstname', 'first', 'first_name', 'name', 'givenname'], 'last_name' => ['lastname', 'last', 'last_name', 'surname'],
            'phone' => ['phone', 'phonenumber', 'mobile', 'cell', 'msisdn', 'number'], 'email' => ['email', 'emailaddress'],
            'country' => ['country'], 'tags' => ['tags', 'tag'], 'consent' => ['consent', 'optin', 'opt_in', 'consentstatus']];
        $map = [];
        foreach ($headers as $i => $h) {
            $n = preg_replace('/[^a-z_]/', '', strtolower($h));
            foreach ($alias as $f => $names) { if (!isset($map[$f]) && in_array($n, $names, true)) { $map[$f] = $i; } }
        }
        return $map;
    }

    /**
     * Validate one row. $known is the set of existing + already-seen phones (mutated when the row is accepted).
     * @return array{status:string,data?:array}
     */
    public static function check(array $row, array $map, string $cc, array &$known, bool $defaultsConsent): array
    {
        $get = fn(string $f) => isset($map[$f]) ? trim((string) ($row[$map[$f]] ?? '')) : '';
        $first = $get('first_name');
        if ($first === '') { return ['status' => 'missing_name']; }
        $phone = Phone::normalize($get('phone'), $cc);
        if ($phone === null) { return ['status' => 'invalid_phone']; }
        if (isset($known[$phone])) { return ['status' => 'duplicate']; }
        $email = $get('email');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { return ['status' => 'invalid_email']; }
        $c = strtolower($get('consent'));
        // Only an explicit yes counts. Blank, unrecognised or "no" never becomes opted_in.
        $consent = $defaultsConsent && in_array($c, ['yes', 'y', 'true', '1', 'opted_in', 'opt-in', 'optin'], true) ? 'opted_in'
            : (in_array($c, ['no', 'n', 'false', '0', 'opted_out', 'opt-out', 'optout', 'unsubscribed'], true) ? 'opted_out' : 'unknown');
        $known[$phone] = true;
        return ['status' => 'ok', 'data' => [
            'first_name' => mb_substr($first, 0, 100), 'last_name' => mb_substr($get('last_name'), 0, 100), 'phone' => $phone,
            'email' => $email === '' ? null : $email,
            'country' => preg_match('/^[A-Za-z]{2}$/', $get('country')) ? strtoupper($get('country')) : 'ZM',
            'tags' => ContactService::parseTags($get('tags')), 'consent' => $consent,
        ]];
    }

    public static function knownPhones(int $tid): array
    {
        $k = [];
        foreach (Database::all("SELECT phone_e164 FROM contacts WHERE tenant_id=?", [$tid]) as $r) { $k[$r['phone_e164']] = true; }
        return $k;
    }
}
