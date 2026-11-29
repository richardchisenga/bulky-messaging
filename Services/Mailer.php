<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Env;
use App\Core\Database;

/** Dependency-free SMTP client: AUTH LOGIN, STARTTLS/implicit TLS, plain-text UTF-8. */
final class Mailer {
 public static function send(string $to,string $subject,string $body): bool {
  $host=trim((string)Env::get('MAIL_HOST',''));$port=(int)Env::get('MAIL_PORT','587');
  $user=(string)Env::get('MAIL_USER','');$pass=(string)Env::get('MAIL_PASS','');
  $from=(string)Env::get('MAIL_FROM','no-reply@localhost');$name=(string)Env::get('APP_NAME','RYICHIE BULK MESSENGER');
  $status='failed';$error=null;
  if(Env::isLocal() && $host===''){
   $dir=dirname(__DIR__,2).'/storage/logs';if(!is_dir($dir))@mkdir($dir,0770,true);
   $ok=@file_put_contents($dir.'/mail.log','['.date('c')."] To: $to\nSubject: $subject\n$body\n\n",FILE_APPEND)!==false;
   self::log($to,$subject,$ok?'logged':'failed',$ok?null:'Could not write local mail log');return $ok;
  }
  if(!filter_var($to,FILTER_VALIDATE_EMAIL)||!filter_var($from,FILTER_VALIDATE_EMAIL)||$host===''){self::log($to,$subject,'failed','SMTP host or valid email address missing');return false;}
  $mode=strtolower((string)Env::get('MAIL_ENCRYPTION','starttls'));
  $remote=($mode==='ssl'?'ssl://':'').$host.':'.$port;
  $errno=0;$errstr='';$fp=@stream_socket_client($remote,$errno,$errstr,15,STREAM_CLIENT_CONNECT);
  if(!$fp){self::log($to,$subject,'failed',"SMTP connect: $errstr ($errno)");return false;}
  stream_set_timeout($fp,20);
  try {
   self::expect($fp,[220]);self::cmd($fp,'EHLO '.self::hostName(),[250]);
   if($mode==='starttls'){self::cmd($fp,'STARTTLS',[220]);if(!stream_socket_enable_crypto($fp,true,STREAM_CRYPTO_METHOD_TLS_CLIENT))throw new \RuntimeException('TLS negotiation failed');self::cmd($fp,'EHLO '.self::hostName(),[250]);}
   if($user!==''){self::cmd($fp,'AUTH LOGIN',[334]);self::cmd($fp,base64_encode($user),[334]);self::cmd($fp,base64_encode($pass),[235]);}
   self::cmd($fp,'MAIL FROM:<'.$from.'>',[250]);self::cmd($fp,'RCPT TO:<'.$to.'>',[250,251]);self::cmd($fp,'DATA',[354]);
   $clean=static fn($s)=>str_replace(["\r\n","\r"],"\n",(string)$s);
   $headers=['Date: '.date(DATE_RFC2822),'From: '.self::header($name).' <'.$from.'>','To: <'.$to.'>','Subject: '.self::header($subject),'MIME-Version: 1.0','Content-Type: text/plain; charset=UTF-8','Content-Transfer-Encoding: 8bit'];
   $msg=implode("\r\n",$headers)."\r\n\r\n".str_replace("\n","\r\n",$clean($body));
   $msg=preg_replace('/(?m)^\./','..',$msg);
   fwrite($fp,$msg."\r\n.\r\n");self::expect($fp,[250]);self::cmd($fp,'QUIT',[221]);
   $status='sent';return true;
  } catch(\Throwable $e){$error=mb_substr($e->getMessage(),0,500);return false;}
  finally {fclose($fp);self::log($to,$subject,$status,$error);}
 }
 private static function hostName():string{return preg_replace('/[^a-z0-9.-]/i','',parse_url((string)Env::get('APP_URL','localhost'),PHP_URL_HOST)?:'localhost');}
 private static function header(string $s):string {return preg_match('/[^\x20-\x7e]/',$s)?'=?UTF-8?B?'.base64_encode($s).'?=':$s;}
 private static function cmd($fp,string $line,array $codes):string{fwrite($fp,$line."\r\n");return self::expect($fp,$codes);}
 private static function expect($fp,array $codes):string{$all='';do{$line=fgets($fp,2048);if($line===false)throw new \RuntimeException('SMTP server closed connection');$all.=$line;}while(isset($line[3])&&$line[3]==='-');$code=(int)substr($line,0,3);if(!in_array($code,$codes,true))throw new \RuntimeException('SMTP response: '.trim($all));return $all;}
 private static function log(string $to,string $subject,string $status,?string $error):void{try{Database::run("INSERT INTO mail_log(recipient,subject,status,error) VALUES(?,?,?,?)",[mb_substr($to,0,254),mb_substr($subject,0,255),$status,$error]);}catch(\Throwable $e){error_log('[mailer] '.$e->getMessage());}}
}
