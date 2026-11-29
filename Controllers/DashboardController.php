<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database,View};
use App\Services\{NotificationService,SvgChart,Billing};
final class DashboardController {
 public function index():void {
  if(Auth::isPlatform()){View::redirect('/admin');}
  $tid=Auth::tenantId();$uid=(int)Auth::id();
  $one=fn(string $sql)=>(int)(Database::one($sql,[$tid])['c']??0);
  $stats=['Total contacts'=>$one("SELECT COUNT(*) c FROM contacts WHERE tenant_id=?"),'Opted-in contacts'=>$one("SELECT COUNT(*) c FROM contacts WHERE tenant_id=? AND consent_status='opted_in'"),'Contact groups'=>$one("SELECT COUNT(*) c FROM contact_groups WHERE tenant_id=?"),'Templates'=>$one("SELECT COUNT(*) c FROM message_templates WHERE tenant_id=?"),'Suppressed numbers'=>$one("SELECT COUNT(*) c FROM suppression_list WHERE tenant_id=?"),'Campaigns'=>$one("SELECT COUNT(*) c FROM campaigns WHERE tenant_id=?"),'Messages submitted'=>$one("SELECT COUNT(*) c FROM campaign_recipients WHERE tenant_id=? AND status IN ('submitted','sent','delivered','read')"),'Messages delivered'=>$one("SELECT COUNT(*) c FROM campaign_recipients WHERE tenant_id=? AND status IN ('delivered','read')"),'Messages failed'=>$one("SELECT COUNT(*) c FROM campaign_recipients WHERE tenant_id=? AND status IN ('failed','rejected')"),'Team members'=>$one("SELECT COUNT(*) c FROM users WHERE tenant_id=?")];
  $daily=Database::all("SELECT DATE(created_at) day,COUNT(*) c FROM campaign_recipients WHERE tenant_id=? AND created_at >= DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY) GROUP BY DATE(created_at) ORDER BY day",[$tid]);
  $wallet=Billing::wallet($tid);
  if((int)$wallet['available']<50000){$exists=Database::one("SELECT id FROM notifications WHERE tenant_id=? AND type='low_wallet' AND created_at>=UTC_DATE() LIMIT 1",[$tid]);if(!$exists)NotificationService::create($tid,$uid,'low_wallet','Low wallet balance','Your available wallet balance is running low. Top up before launching more campaigns.','/wallet/topup');}
  $unread=NotificationService::unread($tid,$uid);
  View::render('tenant/dashboard',['title'=>'Dashboard','stats'=>$stats,'daily'=>$daily,'unread'=>$unread], 'layouts/app');
 }
}
