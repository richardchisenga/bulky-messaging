<?php
declare(strict_types=1);
namespace App\Services;
final class MinimalPdf {
 public static function output(string $title,array $lines): never {
  $text="BT\n/F1 16 Tf\n50 790 Td\n(".self::esc($title).") Tj\n/F1 10 Tf\n";
  foreach(array_slice($lines,0,48) as $line){$text.="0 -15 Td\n(".self::esc((string)$line).") Tj\n";}
  $text.="ET";
  $objs=[];
  $objs[]="<< /Type /Catalog /Pages 2 0 R >>";
  $objs[]="<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
  $objs[]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>";
  $objs[]="<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
  $objs[]="<< /Length ".strlen($text)." >>\nstream\n".$text."\nendstream";
  $pdf="%PDF-1.4\n";$offsets=[0];
  foreach($objs as $i=>$o){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$o."\nendobj\n";}
  $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
  for($i=1;$i<=5;$i++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$i]);
  $pdf.="trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
  header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="report.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;
 }
 private static function esc(string $s): string { $s=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s)?:'';return str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)',' ',' '],$s); }
}
