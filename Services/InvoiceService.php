<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class InvoiceService
{
    /** @param array<int,array{0:string,1:int}> $items [description, units] */
    public static function issuePaid(int $tid, string $type, array $items): int
    {
        return Database::tx(function () use ($tid, $type, $items) {
            $total = array_sum(array_column($items, 1));
            $id = Database::insert("INSERT INTO invoices (tenant_id,number,type,status,total_units,paid_at) VALUES (?,?,?, 'paid', ?, NOW())", [$tid, 'TMP-' . bin2hex(random_bytes(8)), $type, $total]);
            Database::run("UPDATE invoices SET number=? WHERE id=?", [sprintf('INV-%s-%06d', date('Y'), $id), $id]);
            foreach ($items as [$d, $u]) { Database::run("INSERT INTO invoice_items (invoice_id,description,amount_units) VALUES (?,?,?)", [$id, mb_substr($d, 0, 255), $u]); }
            return $id;
        });
    }
}
