<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['username'])) { http_response_code(403); exit('Akses ditolak.'); }
if (!defined('OC_ROUTED') || !OC_ROUTED) { http_response_code(403); exit('Akses ditolak.'); }
require __DIR__.'/../../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn,'utf8mb4');
function oc_h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function oc_query($sql,$args=[]){global $conn; $s=$conn->prepare($sql); if($args){$types=str_repeat('s',count($args)); $s->bind_param($types,...$args);} $s->execute(); return $s;}
function oc_rows($sql,$args=[]){$s=oc_query($sql,$args); $r=$s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close(); return $r;}
function oc_one($sql,$args=[]){return oc_rows($sql,$args)[0]??null;}
function oc_text($a,$k,$max=255){$v=$a[$k]??''; if(!is_scalar($v))throw new RuntimeException('Input tidak valid: '.$k); $v=trim((string)$v); if(strlen($v)>$max)throw new RuntimeException('Input terlalu panjang: '.$k); return $v;}
function oc_num($a,$k,$scale=4){$v=oc_text($a,$k,30); if($v==='')return 0; if(!preg_match('/^\d+(?:[.,]\d{1,'.$scale.'})?$/D',$v))throw new RuntimeException('Angka tidak valid: '.$k); $n=(float)str_replace(',','.',$v); if($n>999999999)throw new RuntimeException('Angka terlalu besar: '.$k); return $n;}
function oc_date($v){$d=DateTime::createFromFormat('!Y-m-d',$v); if(!$d||$d->format('Y-m-d')!==$v)throw new RuntimeException('Tanggal tidak valid.');return $v;}
function oc_next(){ $prefix='INV/'.date('Y').'/'; $r=oc_one('SELECT invoice_no FROM head_invoice WHERE invoice_no LIKE ? ORDER BY invoice_no DESC LIMIT 1',[$prefix.'%']); $n=$r?(int)substr($r['invoice_no'],-6)+1:1; if($n>999999)throw new RuntimeException('Nomor invoice habis.');return $prefix.str_pad((string)$n,6,'0',STR_PAD_LEFT); }
function oc_go($url){echo '<script>window.location.href='.json_encode($url,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';</script>';exit;}
function oc_alert($msg,$type='danger'){$_SESSION['alert']='<div class="alert alert-'.$type.'">'.oc_h($msg).'</div>';}
function oc_guard_edit($h){if(strcasecmp($h['status']??'','Open')!==0||strcasecmp($h['approval_status']??'','Pending')!==0)throw new RuntimeException('Hanya invoice Open / Pending dapat diedit.'); foreach(['detail_bayar','head_retur_invoice','invoice_deposit_application'] as $t){if(oc_one("SELECT 1 FROM $t WHERE invoice_no=? LIMIT 1",[$h['invoice_no']]))throw new RuntimeException('Invoice sudah memiliki transaksi terkait: '.$t);}}

function oc_categories(){return ['PP','KERTAS','PE','PE WARNA','HD','HD WARNA','HD KRESEK','HD SABLON','PP SABLON','TALI KG','TALI LOS','BAHAN','TERPAL','BOX','SEDOTAN','LAIN-LAIN'];}
function oc_category($row){$v=strtoupper(oc_text($row,'category',30));if(!in_array($v,oc_categories(),true))throw new RuntimeException('Category wajib dipilih untuk setiap item.');return $v;}
