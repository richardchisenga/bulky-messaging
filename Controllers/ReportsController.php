<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Auth,Database,View};
use App\Services\MinimalPdf;
final class ReportsController extends Controller {
 private function range():array{$from=$_GET['from']??date('Y-m-01');$to=$_GET['to']??date('Y-m-d');foreach([$from,$to] as $d){$x=\DateTime::createFromFormat('Y-m-d',$d);if(!$x||$x->format('Y-m-d')!==$d){$from=date('Y-m-01');$to=date('Y-m-d');break;}}if($from>$to){[$from,$to]=[$to,$from];}return [$from,$to];}
 public function index():void{$tid=$this->tid();[$from,$to]=$this->range();$p=[$tid,$from.' 00:00:00',$to.' 23:59:59'];
  $tot=Database::one("SELECT COUNT(*) total, SUM(status IN ('submitted','sent','delivered','read')) submitted, SUM(status IN ('delivered','read')) delivered, SUM(status IN ('failed','rejected')) failed, SUM(segments) segments FROM campaign_recipients WHERE tenant_id=? AND created_at BETWEEN ? AND ?",$p)??[];
  $daily=Database::all("SELECT DATE(created_at) day,COUNT(*) total,SUM(status IN ('delivered','read')) delivered,SUM(status IN ('failed','rejected')) failed FROM campaign_recipients WHERE tenant_id=? AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at) ORDER BY day",$p);
  $campaigns=Database::all("SELECT c.id,c.name,c.status,c.created_at,COUNT(r.id) messages,SUM(r.status IN ('delivered','read')) delivered,SUM(r.status IN ('failed','rejected')) failed FROM campaigns c LEFT JOIN campaign_recipients r ON r.campaign_id=c.id AND r.tenant_id=c.tenant_id WHERE c.tenant_id=? AND c.created_at BETWEEN ? AND ? GROUP BY c.id ORDER BY c.created_at DESC LIMIT 100",$p);
  $wallet=Database::one("SELECT COALESCE(SUM(CASE WHEN type IN ('sms_usage','whatsapp_usage') THEN -balance_delta ELSE 0 END),0) spent FROM wallet_transactions WHERE tenant_id=? AND created_at BETWEEN ? AND ?",$p);
  $data=['title'=>'Reports','from'=>$from,'to'=>$to,'tot'=>$tot,'daily'=>$daily,'campaigns'=>$campaigns,'spent'=>(int)($wallet['spent']??0)];
  if(($_GET['export']??'')==='csv'){$this->csv($campaigns,$from,$to);}
  if(($_GET['export']??'')==='pdf'){ $lines=["Period: $from to $to","Messages: ".(int)($tot['total']??0),"Submitted: ".(int)($tot['submitted']??0),"Delivered: ".(int)($tot['delivered']??0),"Failed: ".(int)($tot['failed']??0),"Segments: ".(int)($tot['segments']??0),"Usage charged (ZMW units / 10000): ".(int)$data['spent'],"","Campaigns:"];foreach($campaigns as $c)$lines[]='#'.$c['id'].' '.$c['name'].' | '.$c['status'].' | '.$c['messages'].' messages | '.$c['delivered'].' delivered | '.$c['failed'].' failed';MinimalPdf::output('RYICHIE BULK MESSENGER - REPORT',$lines);}
  $this->show('reports/index',$data);
 }
 private function csv(array $rows,string $from,string $to):never{header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="campaign-report-'.$from.'-'.$to.'.csv"');$o=fopen('php://output','w');fputcsv($o,['Campaign ID','Campaign','Status','Created','Messages','Delivered','Failed']);foreach($rows as $r)fputcsv($o,[$r['id'],$r['name'],$r['status'],$r['created_at'],$r['messages'],$r['delivered'],$r['failed']]);fclose($o);exit;}
}
