<?php
/* TRANSAKSI KHUSUS historis; DILARANG memproses pembayaran normal di sini. */
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['username'])) { http_response_code(403); exit('Login diperlukan'); }
/* Semua user login diizinkan menyimpan; validasi transaksi tetap berlaku. */
require __DIR__.'/../../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);mysqli_set_charset($conn,'utf8mb4');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('POST wajib');}
if (empty($_SESSION['kh_csrf']) || !hash_equals((string)$_SESSION['kh_csrf'], (string)($_POST['kh_csrf']??''))) {
    http_response_code(403);exit('Form telah kedaluwarsa. Buka kembali halaman Kredit Historis.');
}
function getOne(mysqli $c,string $sql,string $t='',array $params=[]):?array{
    $s=mysqli_prepare($c,$sql);if($t)mysqli_stmt_bind_param($s,$t,...$params);
    mysqli_stmt_execute($s);$r=mysqli_fetch_assoc(mysqli_stmt_get_result($s));mysqli_stmt_close($s);return $r?:null;
}
function nextNo(mysqli $c):string{
    $r=getOne($c,"SELECT bayar_no FROM head_bayar WHERE bayar_no LIKE 'B-%' ORDER BY CAST(SUBSTRING(bayar_no,3) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
    return 'B-'.str_pad(((int)substr((string)($r['bayar_no']??'B-0'),2))+1,9,'0',STR_PAD_LEFT);
}
$action=(string)($_POST['action']??'');$id=(int)($_POST['credit_id']??0);
$date=(string)($_POST['effective_date']??'');$remarks=trim((string)($_POST['remarks']??''));
$amount=(float)($_POST['amount']??0);$username=(string)$_SESSION['username'];
try {
    if(!in_array($action,['register','activate','use'],true)) throw new Exception('Jenis tindakan tidak valid.');
    if ($action!=='register') {
        if($id<1||!preg_match('/^20\d{2}-\d{2}-\d{2}$/',$date)||$date<'2026-12-01') throw new Exception('Data atau tanggal tidak valid.');
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$dt||$dt->format('Y-m-d')!==$date||$date>date('Y-m-d')) throw new Exception('Tanggal tidak valid atau di masa depan.');
    }
    mysqli_begin_transaction($conn);
    if ($action==='register') {
        $cid=trim((string)($_POST['customer_id']??''));
        $ref=trim((string)($_POST['source_ref']??''));
        $approvedRaw=(string)($_POST['approved_amount']??'');
        $approved=(float)$approvedRaw;
        if ($cid==='' || strlen($cid)>50 || $ref==='' || strlen($ref)>120 || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/',$approvedRaw)
            || !is_finite($approved) || $approved<=0 || $approved>999999999999.99 || strlen($remarks)<15 || strlen($remarks)>500
            || (string)($_POST['verified']??'')!=='1') throw new Exception('Mohon lengkapi sumber, nominal dan bukti verifikasi kredit yang sah.');
        $customer=getOne($conn,"SELECT customer_id FROM m_customer WHERE customer_id=? AND COALESCE(is_active,'Checked')='Checked' FOR UPDATE",'s',[$cid]);
        if(!$customer)throw new Exception('Customer tidak aktif atau tidak ditemukan.');
        // UNIQUE(customer_id, source_ref) adalah batas idempotensi utama, termasuk sumber yang sudah aktif.
        $exists=getOne($conn,'SELECT id FROM historical_customer_credit WHERE customer_id=? AND source_ref=? LIMIT 1','ss',[$cid,$ref]);
        if($exists)throw new Exception('Referensi asal kredit sudah pernah didaftarkan untuk customer ini.');
        $s=mysqli_prepare($conn,'INSERT INTO historical_customer_credit (customer_id,source_ref,approved_amount,available_amount,remarks) VALUES (?,?,?,0,?)');
        mysqli_stmt_bind_param($s,'ssds',$cid,$ref,$approved,$remarks);mysqli_stmt_execute($s);mysqli_stmt_close($s);
        mysqli_commit($conn);
        $_SESSION['kh_flash']='Sumber kredit berhasil didaftarkan untuk '.$cid.' | Rp '.number_format($approved,2,',','.').' | Belum aktif. Verifikasi kembali sebelum aktivasi.';
        header('Location: kredit_historis_customer.php');exit;
    }
    $credit=getOne($conn,'SELECT * FROM historical_customer_credit WHERE id=? FOR UPDATE','i',[$id]);
    if(!$credit)throw new Exception('Kredit tidak ditemukan.');
    $cid=(string)$credit['customer_id'];
    $customer=getOne($conn,"SELECT customer_id,customer,address,city FROM m_customer WHERE customer_id=? AND COALESCE(is_active,'Checked')='Checked' LIMIT 1",'s',[$cid]);
    if(!$customer)throw new Exception('Customer tidak aktif/tidak ditemukan.');
    $name=(string)$customer['customer'];$address=(string)($customer['address']??'');$city=(string)($customer['city']??'');
    $bayarNo=nextNo($conn);
    if($action==='activate'){
        if($credit['activated_bayar_no']!==null||abs((float)$credit['available_amount'])>.01)throw new Exception('Kredit sudah diaktifkan.');
        // Global: tidak mengunci ID SIGIT. Nilai diambil dari register yang telah diverifikasi.
        $approved=(float)$credit['approved_amount'];
        if(!is_finite($approved)||$approved<=0||abs($approved-round($approved,2))>.001)
            throw new Exception('Nominal sumber kredit tidak valid.');
        // Hindari transaksi aktivasi duplikat berdasarkan referensi yang sama.
        $already=getOne($conn,"SELECT COUNT(*) AS n FROM historical_customer_credit_movement m JOIN historical_customer_credit c ON c.id=m.credit_id WHERE c.customer_id=? AND c.source_ref=? AND m.movement_type='ACTIVATE'",'ss',[$cid,(string)$credit['source_ref']]);
        if((int)($already['n']??0)>0)throw new Exception('Sumber kredit ini sudah pernah diaktifkan.');
        $total=0.0;$keterangan='Kredit Historis';$source='HIST_CREDIT_ACTIVATE';$detail=-$approved;
        $saveRemarks='AKTIVASI KREDIT HISTORIS #'.$id.' ['.$credit['source_ref'].'] | '.$remarks;
    }else{
        if(!$credit['activated_bayar_no']||$date<(string)$credit['activated_date'])throw new Exception('Kredit belum aktif atau tanggal pemakaian mendahului aktivasi.');
        if(!is_finite($amount)||$amount<=0||abs($amount-round($amount))>.0001||(float)$credit['available_amount']+0.01<$amount)throw new Exception('Nominal melebihi kredit tersedia atau tidak valid.');
        $pair=explode('|',(string)($_POST['invoice_shipping']??''));
        if(count($pair)!==2)throw new Exception('Invoice/shipping wajib dipilih.');
        [$invoiceNo,$shippingNo]=$pair;
        if(!$invoiceNo||!$shippingNo||stripos($invoiceNo,'CP-MCP')!==false||stripos($shippingNo,'CP-MCP')!==false)throw new Exception('Invoice/shipping tidak valid.');
        $iv=getOne($conn,"SELECT hi.invoice_no,hi.customer_id,hi.invoice_date,
                  ROUND(SUM(CASE WHEN COALESCE(di.total,0)>0 THEN di.total ELSE COALESCE(di.subtotal,0) END),0) AS gross,
                  COUNT(DISTINCT TRIM(di.shipping_no)) AS shipping_count
                  FROM head_invoice hi JOIN det_invoice di ON di.invoice_no=hi.invoice_no
                  WHERE hi.invoice_no=? AND TRIM(di.shipping_no)=? AND hi.customer_id=? AND hi.invoice_date>='2026-08-01'
                  GROUP BY hi.invoice_no,hi.customer_id,hi.invoice_date FOR UPDATE",'sss',[$invoiceNo,$shippingNo,$cid]);
        if(!$iv)throw new Exception('Invoice tidak ada atau bukan milik customer.');
        $sc=getOne($conn,"SELECT COUNT(DISTINCT TRIM(shipping_no)) AS n FROM det_invoice WHERE invoice_no=? AND TRIM(COALESCE(shipping_no,''))<>''",'s',[$invoiceNo]);
        if((int)$sc['n']!==1)throw new Exception('Fitur khusus ini sementara hanya untuk invoice single-shipping.');
        $hasReturn=getOne($conn,"SELECT COUNT(*) AS n FROM head_retur_invoice WHERE invoice_no=? AND LOWER(COALESCE(status,'Open'))<>'cancelled'",'s',[$invoiceNo]);
        $usedReturn=getOne($conn,"SELECT COUNT(*) AS n FROM detail_bayar WHERE invoice_no=? AND TRIM(COALESCE(return_id,''))<>''",'s',[$invoiceNo]);
        if((int)$hasReturn['n']>0||(int)$usedReturn['n']>0)throw new Exception('Invoice terkait retur; gunakan alur normal setelah pemeriksaan.');
        $paid=getOne($conn,"SELECT COALESCE(SUM(bayar_amount),0) AS v FROM detail_bayar WHERE invoice_no=? FOR UPDATE",'s',[$invoiceNo]);
        $sisa=round((float)$iv['gross']-(float)($paid['v']??0),0);
        if($sisa<.01||$amount>$sisa+.01)throw new Exception('Pemakaian melebihi sisa invoice aktual: Rp '.number_format(max(0,$sisa),0,',','.'));
        $total=0.0;$keterangan='Kredit Historis';$source='INVOICE';$detail=$amount;
        $saveRemarks='PEMAKAIAN KREDIT HISTORIS #'.$id.' | '.$remarks;
    }
    $s=mysqli_prepare($conn,"INSERT INTO head_bayar(bayar_no,bayar_date,customer_id,customer_name,customer_address,customer_city,total_bayar,keterangan,bank_name,remarks,create_user,date_created) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())");
    $bank='';mysqli_stmt_bind_param($s,'ssssssdssss',$bayarNo,$date,$cid,$name,$address,$city,$total,$keterangan,$bank,$saveRemarks,$username);mysqli_stmt_execute($s);mysqli_stmt_close($s);
    $s=mysqli_prepare($conn,"INSERT INTO detail_bayar(bayar_no,invoice_no,shipping_no,opening_id,payment_source,opening_effect_piutang,return_id,invoice_date,invoice_amount,cash_amount,titip_amount,bayar_amount,sisa_after,remarks,create_user,date_created) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
    $blank='';$null=null;$zero=0.0;
    if($action==='activate'){$invoice='';$shipping='';$invDate=null;$invoiceAmount=$approved;$sisaAfter=0.0;}
    else{$invoice=$invoiceNo;$shipping=$shippingNo;$invDate=$iv['invoice_date'];$invoiceAmount=(float)$iv['gross'];$sisaAfter=max(0,$sisa-$amount);}
    mysqli_stmt_bind_param($s,'sssisissdddddss',$bayarNo,$invoice,$shipping,$null,$source,$null,$blank,$invDate,$invoiceAmount,$zero,$zero,$detail,$sisaAfter,$saveRemarks,$username);
    mysqli_stmt_execute($s);mysqli_stmt_close($s);
    if($action==='activate'){
        $s=mysqli_prepare($conn,'UPDATE historical_customer_credit SET available_amount=approved_amount,activated_bayar_no=?,activated_date=? WHERE id=? AND activated_bayar_no IS NULL');
        mysqli_stmt_bind_param($s,'ssi',$bayarNo,$date,$id);
    }else{
        $s=mysqli_prepare($conn,'UPDATE historical_customer_credit SET available_amount=available_amount-? WHERE id=? AND available_amount>=?');
        mysqli_stmt_bind_param($s,'did',$amount,$id,$amount);
    }
    mysqli_stmt_execute($s);if(mysqli_stmt_affected_rows($s)!==1)throw new Exception('Saldo kredit berubah; transaksi dibatalkan.');mysqli_stmt_close($s);
    $movement=($action==='activate')?'ACTIVATE':'USE';$movementAmount=($action==='activate')?$approved:$amount;
    $s=mysqli_prepare($conn,"INSERT INTO historical_customer_credit_movement(credit_id,bayar_no,movement_type,amount,movement_date,invoice_no,shipping_no,created_by) VALUES(?,?,?,?,?,?,?,?)");
    mysqli_stmt_bind_param($s,'issdssss',$id,$bayarNo,$movement,$movementAmount,$date,$invoice,$shipping,$username);mysqli_stmt_execute($s);mysqli_stmt_close($s);
    if($action==='use'){
        $newPaid=getOne($conn,"SELECT COALESCE(SUM(bayar_amount),0) AS v FROM detail_bayar WHERE invoice_no=?",'s',[$invoiceNo]);
        $balance=max(0,round((float)$iv['gross']-(float)$newPaid['v'],0));$status=$balance<=.01?'Paid':'Partial';
        $s=mysqli_prepare($conn,"UPDATE head_invoice SET payment_balance=?,status=?,user_modified=?,date_modified=NOW() WHERE invoice_no=?");
        mysqli_stmt_bind_param($s,'dsss',$balance,$status,$username,$invoiceNo);mysqli_stmt_execute($s);mysqli_stmt_close($s);
    }
    mysqli_commit($conn);
    $_SESSION['kh_flash']=($action==='activate'?'Kredit historis diaktifkan':'Kredit digunakan').' | No Bayar '.$bayarNo.' | Rp '.number_format($movementAmount,0,',','.');
}catch(Throwable $e){try{mysqli_rollback($conn);}catch(Throwable $ignored){}$_SESSION['kh_flash']='GAGAL: '.$e->getMessage();}
header('Location: kredit_historis_customer.php');exit;
