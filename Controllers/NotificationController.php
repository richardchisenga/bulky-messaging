<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database,Session,View};
final class NotificationController extends Controller {
 public function index():void{$tid=$this->tid();$uid=(int)Auth::id();$rows=Database::all("SELECT * FROM notifications WHERE tenant_id=? AND (user_id IS NULL OR user_id=?) ORDER BY created_at DESC LIMIT 100",[$tid,$uid]);$this->show('notifications/index',['title'=>'Notifications','rows'=>$rows]);}
 public function read(string $id):void{$tid=$this->tid();$uid=(int)Auth::id();Database::run("UPDATE notifications SET read_at=NOW() WHERE id=? AND tenant_id=? AND (user_id IS NULL OR user_id=?)",[(int)$id,$tid,$uid]);$n=Database::one("SELECT link FROM notifications WHERE id=? AND tenant_id=? AND (user_id IS NULL OR user_id=?)",[(int)$id,$tid,$uid]);View::redirect($n['link']??'/notifications');}
 public function readAll():void{$tid=$this->tid();Database::run("UPDATE notifications SET read_at=NOW() WHERE tenant_id=? AND (user_id IS NULL OR user_id=?) AND read_at IS NULL",[$tid,Auth::id()]);Session::flash('success','All notifications marked as read.');View::redirect('/notifications');}
}
