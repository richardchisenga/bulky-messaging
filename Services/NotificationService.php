<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
final class NotificationService {
 public static function create(int $tid, ?int $uid, string $type, string $title, string $body, ?string $link=null): void {
  Database::run("INSERT INTO notifications (tenant_id,user_id,type,title,body,link) VALUES (?,?,?,?,?,?)",[$tid,$uid,$type,mb_substr($title,0,150),mb_substr($body,0,500),$link]);
 }
 public static function unread(int $tid, int $uid): int {
  return (int)(Database::one("SELECT COUNT(*) c FROM notifications WHERE tenant_id=? AND (user_id IS NULL OR user_id=?) AND read_at IS NULL",[$tid,$uid])['c']??0);
 }
}
