<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\{Auth, Database};

final class Audit
{
    public static function log(string $action, ?string $entity = null, ?int $entityId = null, array $meta = [], ?int $tenantId = null, ?int $userId = null): void
    {
        Database::run(
            "INSERT INTO audit_logs (tenant_id,user_id,action,entity,entity_id,meta,ip) VALUES (?,?,?,?,?,?,?)",
            [$tenantId ?? Auth::tenantId(), $userId ?? Auth::id(), $action, $entity, $entityId,
             $meta ? json_encode($meta, JSON_UNESCAPED_SLASHES) : null, $_SERVER['REMOTE_ADDR'] ?? null]);
    }
}
