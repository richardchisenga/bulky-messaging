<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Database;

final class Pricing
{
    /** Round UP so the platform never undercharges by a fraction of a unit. */
    public static function applyMarkup(int $rate, int $bp): int { return intdiv($rate * (10000 + $bp) + 9999, 10000); }

    public static function markupBp(int $tid): int
    {
        $r = Database::one("SELECT markup_bp FROM pricing_rules WHERE channel='sms' AND active=1 AND (tenant_id=? OR tenant_id IS NULL)
            ORDER BY tenant_id IS NULL, id DESC LIMIT 1", [$tid]);
        return $r ? (int) $r['markup_bp'] : 0;
    }

    /** Segments sent this month by all platform-managed tenants (Zambox tiers apply to the platform's account). */
    public static function platformMonthSegments(): int
    {
        return (int) Database::one("SELECT COALESCE(SUM(segments),0) s FROM campaign_recipients r JOIN campaigns c ON c.id=r.campaign_id
            WHERE c.billing_mode='platform' AND r.status<>'cancelled' AND r.created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')")['s'];
    }

    /**
     * @return ?array{mode:string,provider_rate:int,unit_price:int,total:int,charged:bool}
     * byok: informational estimate of the tenant's own Zambox cost (not charged by us).
     * platform: unit_price = provider tier rate + markup, charged from the tenant wallet.
     */
    public static function sms(int $tid, int $segments): ?array
    {
        $mode = (string) (Database::one("SELECT provider_mode m FROM tenants WHERE id=?", [$tid])['m'] ?? 'byok');
        $vol = $mode === 'platform' ? self::platformMonthSegments() : CampaignService::monthSegments($tid);
        $rate = CampaignService::smsRate($vol + $segments);
        if ($rate === null) { return null; }
        $unit = $mode === 'platform' ? self::applyMarkup($rate, self::markupBp($tid)) : $rate;
        return ['mode' => $mode, 'provider_rate' => $rate, 'unit_price' => $unit, 'total' => $unit * $segments, 'charged' => $mode === 'platform'];
    }
}
