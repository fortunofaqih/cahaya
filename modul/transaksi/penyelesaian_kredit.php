<?php
/** Modul Finance - Penyelesaian Saldo Kredit Customer.
 *  Ledger terpisah: TIDAK mengubah detail_titip, pembayaran atau retur.
 *  settlement_date = tanggal EFEKTIF Aging; document_date = tanggal dokumen Finance.
 *  Validasi neto memakai posisi Aging sebelum BULAN TANGGAL EFEKTIF.
 *  LEBIH positif bukan bukti kredit; kredit tersembunyi pada saldo positif
 *  memerlukan sumber terpisah sebelum dapat diselesaikan.
 *  Tanpa status/bukti upload; aksi input langsung oleh user Finance.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['username'])) {
    echo "<script>window.location.href='../../login.php';</script>";
    exit;
}
require_once __DIR__ . '/../../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, 'utf8mb4');
date_default_timezone_set('Asia/Jakarta');
function pcsH($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function pcsRp($v) { return number_format((float)$v, 2, ',', '.'); }
function pcsTable(mysqli $db): bool {
    $r=mysqli_query($db, "SHOW TABLES LIKE 'customer_credit_settlement'");
    return $r && mysqli_num_rows($r) > 0;
}
function pcsHasDocumentDate(mysqli $db): bool {
    $r = mysqli_query($db, "SHOW COLUMNS FROM customer_credit_settlement LIKE 'document_date'");
    return $r && mysqli_num_rows($r) > 0;
}
function pcsGetPreviousAgingDetails(mysqli $db, string $customerId, string $effectiveDate): array {
    static $cache=[];
    $monthKey=substr($effectiveDate,0,7);
    $key=$customerId."|".$monthKey;
    if (array_key_exists($key,$cache)) return $cache[$key];
    // Dihitung melalui kode Aging Detail yang sama, bukan rumus duplikat.
    $first = $monthKey . '-01';
    $previous = date('Y-m-d', strtotime($first . ' -1 day'));
    $oldGet = $_GET;
    $_GET = ['bulan'=>date('n',strtotime($previous)), 'tahun'=>date('Y',strtotime($previous)), 'filter_by'=>'pelanggan','filter_value'=>$customerId];
    ob_start();
    try {
        include __DIR__ . '/cetak_aging_piutang_detail.php';
        $amounts=$customers[$customerId]['amounts'] ?? [];
        $summary=[
            'akhir'=>(float)($amounts['akhir'] ?? 0.0),
            'lebih'=>(float)($amounts['b_lebih'] ?? 0.0),
        ];
    } finally {
        ob_end_clean();
        $_GET=$oldGet;
    }
    $cache[$key]=$summary;
    return $summary;
}
function pcsGetPreviousAging(mysqli $db, string $customerId, string $effectiveDate): float {
    return pcsGetPreviousAgingDetails($db, $customerId, $effectiveDate)['akhir'];
}
function pcsPostedForEffectiveMonth(mysqli $db, string $customerId, string $effectiveDate): float {
    $start=substr($effectiveDate,0,7).'-01';
    $end=date('Y-m-t',strtotime($start));
    $st=mysqli_prepare($db,"SELECT COALESCE(SUM(CASE WHEN entry_type='REVERSAL' THEN -amount ELSE amount END),0) AS n FROM customer_credit_settlement WHERE customer_id=? AND settlement_date BETWEEN ? AND ?");
    mysqli_stmt_bind_param($st,'sss',$customerId,$start,$end);
    mysqli_stmt_execute($st); $row=mysqli_fetch_assoc(mysqli_stmt_get_result($st)); mysqli_stmt_close($st);
    return (float)($row['n'] ?? 0);
}
function pcsRegistryReady(mysqli $db): bool {
    $r=mysqli_query($db,"SHOW TABLES LIKE 'customer_historical_credit_register'");
    if (!$r || mysqli_num_rows($r)===0) return false;
    $r=mysqli_query($db,"SHOW COLUMNS FROM customer_credit_settlement LIKE 'register_id'");
    return $r && mysqli_num_rows($r)>0;
}
function pcsRegistryRows(mysqli $db, string $customerId): array {
    if ($customerId==='') return [];
    $q="SELECT r.*, (SELECT COALESCE(SUM(CASE WHEN s.entry_type='SETTLEMENT' THEN s.amount ELSE -s.amount END),0) FROM customer_credit_settlement s WHERE s.register_id=r.id) AS used_amount FROM customer_historical_credit_register r WHERE r.customer_id=? ORDER BY r.id DESC";
    $st=mysqli_prepare($db,$q); mysqli_stmt_bind_param($st,'s',$customerId);
    mysqli_stmt_execute($st); $rows=mysqli_fetch_all(mysqli_stmt_get_result($st),MYSQLI_ASSOC);mysqli_stmt_close($st);
    return $rows;
}
function pcsNetAvailable(mysqli $db, string $customerId, string $effectiveDate): float {
    $closing=pcsGetPreviousAging($db,$customerId,$effectiveDate);
    $already=pcsPostedForEffectiveMonth($db,$customerId,$effectiveDate);
    return max(0,round(-$closing-$already,2));
}
if (empty($_SESSION['csrf_pcs'])) $_SESSION['csrf_pcs']=bin2hex(random_bytes(32));
$tableReady=pcsTable($conn);
$documentDateReady=$tableReady && pcsHasDocumentDate($conn);
$registryReady=$tableReady && pcsRegistryReady($conn);
$message=''; $error='';
$selected=trim((string)($_POST['customer_id'] ?? $_GET['customer_id'] ?? ''));
// GET: hari ini, POST: tanggal yang dipilih. Agar pembacaan Aging dalam satu request konsisten.
$displayEffectiveDate=trim((string)($_POST['settlement_date'] ?? date('Y-m-d')));
$displayDocumentDate=trim((string)($_POST['document_date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$displayEffectiveDate) || !checkdate((int)substr($displayEffectiveDate,5,2),(int)substr($displayEffectiveDate,8,2),(int)substr($displayEffectiveDate,0,4))) {
    $displayEffectiveDate=date('Y-m-d');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$displayDocumentDate) || !checkdate((int)substr($displayDocumentDate,5,2),(int)substr($displayDocumentDate,8,2),(int)substr($displayDocumentDate,0,4))) {
    $displayDocumentDate=date('Y-m-d');
}
// Bulan sumber historis hanya untuk pemeriksaan. Bukan tanggal posting.
$maxSourceMonth = date('Y-m', strtotime(date('Y-m-01') . ' -1 day'));
$sourcePeriod = trim((string)($_POST['source_period'] ?? $_GET['source_period'] ?? $maxSourceMonth));
if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $sourcePeriod)
    || $sourcePeriod < '2026-08' || $sourcePeriod > $maxSourceMonth) {
    $sourcePeriod = $maxSourceMonth;
}
$sourcePeriodOptions=[];
$sourceCursor=new DateTimeImmutable('2026-08-01');
$maxSourceDate=new DateTimeImmutable($maxSourceMonth.'-01');
while ($sourceCursor <= $maxSourceDate) {
    $sourcePeriodOptions[]=$sourceCursor->format('Y-m');
    $sourceCursor=$sourceCursor->modify('+1 month');
}

if ($tableReady && $_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!hash_equals($_SESSION['csrf_pcs'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Token tidak cocok. Refresh halaman.');
        $action=(string)($_POST['action'] ?? '');
        if ($action==='register') {
            if (!$registryReady) throw new RuntimeException('Tabel Register Kredit Historis belum tersedia. Jalankan SQL migrasi terlebih dahulu.');
            if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$selected)) throw new RuntimeException('Customer tidak valid.');
            if (empty($_POST['finance_confirmed'])) throw new RuntimeException('Finance wajib mengonfirmasi bahwa kredit historis masih menjadi kewajiban dan belum digunakan.');
            $sourceDate=trim((string)($_POST['baseline_date']??''));
            $amount=(int)($_POST['register_amount']??0);
            $remarks=trim((string)($_POST['register_remarks']??''));
            if ($sourceDate!=='2026-08-31') throw new RuntimeException('Register tahap ini khusus baseline 31-Aug-2026.');
            if ($amount<=0 || $remarks==='') throw new RuntimeException('Nominal dan keterangan verifikasi Finance wajib diisi.');
            $lockName='pcs_credit_'.$selected;
            $lk=mysqli_prepare($conn,'SELECT GET_LOCK(?,10) AS acquired');mysqli_stmt_bind_param($lk,'s',$lockName);mysqli_stmt_execute($lk);$lr=mysqli_fetch_assoc(mysqli_stmt_get_result($lk));mysqli_stmt_close($lk);
            if ((int)($lr['acquired']??0)!==1) throw new RuntimeException('Customer sedang diproses. Ulangi.');
            try {
                mysqli_begin_transaction($conn);
                try {
                    $q=mysqli_prepare($conn,"SELECT mc.customer, ab.b_lebih FROM aging_bucket_migration_baseline ab JOIN m_customer mc ON mc.customer_id COLLATE utf8mb4_general_ci=ab.customer_id COLLATE utf8mb4_general_ci WHERE ab.customer_id=? AND ab.baseline_date=? AND COALESCE(mc.is_active,'Checked')='Checked' LIMIT 1");
                    mysqli_stmt_bind_param($q,'ss',$selected,$sourceDate);mysqli_stmt_execute($q);$b=mysqli_fetch_assoc(mysqli_stmt_get_result($q));mysqli_stmt_close($q);
                    if (!$b || (float)$b['b_lebih']>=-0.005) throw new RuntimeException('Baseline tidak mempunyai nilai LEBIH negatif.');
                    $maximum=round(-(float)$b['b_lebih'],2);
                    if ($amount>$maximum+0.005) throw new RuntimeException('Nominal register melebihi LEBIH negatif baseline Rp '.pcsRp($maximum));
                    $q=mysqli_prepare($conn,"SELECT id FROM customer_historical_credit_register WHERE customer_id=? AND source_date=? AND source_bucket='LEBIH' LIMIT 1 FOR UPDATE");
                    mysqli_stmt_bind_param($q,'ss',$selected,$sourceDate);mysqli_stmt_execute($q);$existing=mysqli_fetch_assoc(mysqli_stmt_get_result($q));mysqli_stmt_close($q);
                    if ($existing) throw new RuntimeException('Baseline kredit customer ini sudah didaftarkan. Gunakan register yang tersedia.');
                    // Periode neto tetap boleh positif; Finance menanggung verifikasi sisa kredit historis yang belum dipakai.
                    $regNo='KHR/'.date('Ym').'/'.strtoupper(bin2hex(random_bytes(5)));
                    $user=(string)$_SESSION['username'];$name=(string)$b['customer'];$amt=(float)$amount;
                    $q=mysqli_prepare($conn,"INSERT INTO customer_historical_credit_register (register_no,customer_id,customer_name,source_date,source_bucket,source_amount,credit_amount,remarks,verified_by) VALUES (?,?,?,?,'LEBIH',?,?,?,?)");
                    $seed=(float)$b['b_lebih'];mysqli_stmt_bind_param($q,'ssssddss',$regNo,$selected,$name,$sourceDate,$seed,$amt,$remarks,$user);mysqli_stmt_execute($q);mysqli_stmt_close($q);
                    mysqli_commit($conn);$message='Register historis tersimpan: '.$regNo.' sebesar Rp '.pcsRp($amt).'.';
                } catch(Throwable $e){mysqli_rollback($conn);throw $e;}
            } finally { $q=mysqli_prepare($conn,'SELECT RELEASE_LOCK(?)');mysqli_stmt_bind_param($q,'s',$lockName);mysqli_stmt_execute($q);mysqli_stmt_close($q);}
        } elseif ($action==='save') {
            if (!$documentDateReady) throw new RuntimeException('Kolom document_date belum tersedia. Jalankan SQL penambahan kolom terlebih dahulu.');
            if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$selected)) throw new RuntimeException('Customer tidak valid.');
            $amountRaw=str_replace(['.',',',' '],['','',''],(string)($_POST['amount']??''));
            if (!ctype_digit($amountRaw)) throw new RuntimeException('Nominal harus angka bulat rupiah tanpa desimal.');
            $amount=(int)$amountRaw;
            if ($amount<=0 || $amount>999999999999) throw new RuntimeException('Nominal di luar batas.');
            // Tanggal dapat dipilih user pada bulan sebelumnya, tidak hanya bulan berjalan.
            // Tanggal sebelum awal penggunaan fitur tetap ditolak agar tidak mendahului baseline.
            $settlementDate = trim((string)($_POST['settlement_date'] ?? ''));
            $settlementDt = DateTimeImmutable::createFromFormat('!Y-m-d', $settlementDate);
            if (!$settlementDt || $settlementDt->format('Y-m-d') !== $settlementDate) {
                throw new RuntimeException('Tanggal Penyelesaian tidak valid.');
            }
            // Tanggal efektif masuk kolom TITIP pada BULAN yang bersangkutan.
            // Integrasi Aging existing mulai membaca penyelesaian 01-Dec-2026.
            if ($settlementDate < '2026-12-01' || $settlementDate > date('Y-m-d')) {
                throw new RuntimeException('Tanggal Efektif Aging harus antara 01-Dec-2026 dan hari ini.');
            }
            $documentDate=trim((string)($_POST['document_date'] ?? ''));
            $documentDt=DateTimeImmutable::createFromFormat('!Y-m-d', $documentDate);
            if (!$documentDt || $documentDt->format('Y-m-d') !== $documentDate) {
                throw new RuntimeException('Tanggal Dokumen tidak valid.');
            }
            if ($documentDate < '2026-08-01' || $documentDate > $settlementDate) {
                throw new RuntimeException('Tanggal Dokumen harus antara 01-Aug-2026 dan Tanggal Efektif Aging.');
            }
            // Validasi selalu menggunakan closing bulan sebelum Tanggal Penyelesaian,
            // termasuk jika tanggal efektif berada pada bulan sebelumnya.
            if ($sourcePeriod >= substr($settlementDate,0,7)) {
                throw new RuntimeException('Periode sumber Aging harus sebelum bulan Tanggal Penyelesaian.');
            }
            $remarks=trim((string)($_POST['remarks']??''));
            if ($remarks==='') throw new RuntimeException('Alasan penyelesaian wajib diisi.');
            $check=mysqli_prepare($conn,"SELECT customer FROM m_customer WHERE customer_id=? AND COALESCE(is_active,'Checked')='Checked' LIMIT 1");
            mysqli_stmt_bind_param($check,'s',$selected); mysqli_stmt_execute($check);
            $cust=mysqli_fetch_assoc(mysqli_stmt_get_result($check));mysqli_stmt_close($check);
            if (!$cust) throw new RuntimeException('Customer aktif tidak ditemukan.');
            // Serialize submit per customer dan periode: cegah penggunaan kredit dua kali.
            $lockName='pcs_credit_'.$selected;
            $q=mysqli_prepare($conn,'SELECT GET_LOCK(?, 10) AS acquired');
            mysqli_stmt_bind_param($q,'s',$lockName);mysqli_stmt_execute($q);
            $lr=mysqli_fetch_assoc(mysqli_stmt_get_result($q));mysqli_stmt_close($q);
            if ((int)($lr['acquired']??0)!==1) throw new RuntimeException('Transaksi customer sedang diproses. Ulangi.');
            try {
                $registerId=(int)($_POST['register_id']??0);
                $netAvailable=pcsNetAvailable($conn,$selected,$settlementDate);
                mysqli_begin_transaction($conn);
                try {
                    if ($registerId>0) {
                        if (!$registryReady) throw new RuntimeException('Register historis belum aktif.');
                        $q=mysqli_prepare($conn,"SELECT id,credit_amount,source_date FROM customer_historical_credit_register WHERE id=? AND customer_id=? FOR UPDATE");
                        mysqli_stmt_bind_param($q,'is',$registerId,$selected);mysqli_stmt_execute($q);$reg=mysqli_fetch_assoc(mysqli_stmt_get_result($q));mysqli_stmt_close($q);
                        if (!$reg) throw new RuntimeException('Register kredit customer tidak ditemukan.');
                        if ($reg['source_date'] >= $settlementDate) throw new RuntimeException('Tanggal efektif harus sesudah tanggal sumber kredit historis.');
                        // Tidak menggabungkan kredit neto dan register menjadi satu pool; sumber harus dipilih.
                        $q=mysqli_prepare($conn,"SELECT COALESCE(SUM(CASE WHEN entry_type='SETTLEMENT' THEN amount ELSE -amount END),0) AS used FROM customer_credit_settlement WHERE register_id=?");
                        mysqli_stmt_bind_param($q,'i',$registerId);mysqli_stmt_execute($q);$used=(float)(mysqli_fetch_assoc(mysqli_stmt_get_result($q))['used']??0);mysqli_stmt_close($q);
                        $available=max(0,round((float)$reg['credit_amount']-$used,2));
                    } else {
                        $available=$netAvailable;
                    }
                    if ($amount>$available+0.001) throw new RuntimeException('Nominal melebihi kredit tersedia dari sumber terpilih (Rp '.pcsRp($available).'). Pilih register historis jika menyelesaikan kredit baseline customer bersaldo positif.');
                    $no='PCS/'.date('Ym',strtotime($settlementDate)).'/'.strtoupper(bin2hex(random_bytes(6)));
                    $d=$settlementDate;$name=(string)$cust['customer'];$user=(string)$_SESSION['username'];$amountFloat=(float)$amount;
                    $st=mysqli_prepare($conn,"INSERT INTO customer_credit_settlement (settlement_no,settlement_date,document_date,customer_id,customer_name,amount,entry_type,register_id,remarks,create_user) VALUES (?,?,?,?,?,?,'SETTLEMENT',?,?,?)");
                    $nullableRegister=$registerId?:null;
                    mysqli_stmt_bind_param($st,'sssssdiss',$no,$d,$documentDate,$selected,$name,$amountFloat,$nullableRegister,$remarks,$user);
                    mysqli_stmt_execute($st);mysqli_stmt_close($st);
                    mysqli_commit($conn);
                    $message='Penyelesaian kredit disimpan: '.$no.' sebesar Rp '.pcsRp($amount).' dari '.($registerId?'register historis':'kredit neto').'.';
                } catch(Throwable $e) {mysqli_rollback($conn);throw $e;}
            } finally {
                $unlock=mysqli_prepare($conn,'SELECT RELEASE_LOCK(?)');
                mysqli_stmt_bind_param($unlock,'s',$lockName);mysqli_stmt_execute($unlock);mysqli_stmt_close($unlock);
            }
        } elseif ($action==='reverse') {
            $id=(int)($_POST['id'] ?? 0);
            if ($id<=0) throw new RuntimeException('ID tidak valid.');
            mysqli_begin_transaction($conn);
            try {
                $st=mysqli_prepare($conn,"SELECT * FROM customer_credit_settlement WHERE id=? AND entry_type='SETTLEMENT' FOR UPDATE");
                mysqli_stmt_bind_param($st,'i',$id);mysqli_stmt_execute($st);
                $orig=mysqli_fetch_assoc(mysqli_stmt_get_result($st));mysqli_stmt_close($st);
                if (!$orig) throw new RuntimeException('Penyelesaian tidak ditemukan.');
                $st=mysqli_prepare($conn,'SELECT id FROM customer_credit_settlement WHERE reversal_of=? LIMIT 1');
                mysqli_stmt_bind_param($st,'i',$id);mysqli_stmt_execute($st);
                $existing=mysqli_fetch_assoc(mysqli_stmt_get_result($st));mysqli_stmt_close($st);
                if ($existing) throw new RuntimeException('Transaksi sudah dibatalkan sebelumnya.');
                $no='PCR/'.date('Ym').'/'.strtoupper(bin2hex(random_bytes(6)));
                $d=date('Y-m-d');$user=(string)$_SESSION['username'];
                $reason=trim((string)($_POST['reverse_reason']??''));
                if ($reason==='') throw new RuntimeException('Alasan pembatalan wajib diisi.');
                $st=mysqli_prepare($conn,"INSERT INTO customer_credit_settlement (settlement_no,settlement_date,document_date,customer_id,customer_name,amount,entry_type,reversal_of,register_id,remarks,create_user) VALUES (?,?,?,?,?,?,'REVERSAL',?,?,?,?)");
                $a=(float)$orig['amount'];$cid=$orig['customer_id'];$cname=$orig['customer_name'];$rid=$orig['register_id']!==null?(int)$orig['register_id']:null;
                mysqli_stmt_bind_param($st,'sssssdiiss',$no,$d,$d,$cid,$cname,$a,$id,$rid,$reason,$user);
                // mysqli bind types do not allow whitespace.
                mysqli_stmt_execute($st);mysqli_stmt_close($st);
                mysqli_commit($conn);
                $message='Jurnal pembalik disimpan. Histori asli dipertahankan.';
            } catch (Throwable $e) { mysqli_rollback($conn);throw $e; }
        } else throw new RuntimeException('Aksi tidak dikenal.');
    } catch(Throwable $e) { $error=$e->getMessage(); }
}
$customerRows=[];
$res=mysqli_query($conn,"SELECT customer_id,customer FROM m_customer WHERE COALESCE(is_active,'Checked')='Checked' ORDER BY customer");
while($r=mysqli_fetch_assoc($res)) $customerRows[]=$r;
$registryRows=($registryReady && $selected!=='' && preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$selected)) ? pcsRegistryRows($conn,$selected) : [];
$balance=null;$lebih=null;$available=null;
if ($tableReady && $selected!=='' && preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$selected)) {
    try {
        $agingSummary=pcsGetPreviousAgingDetails($conn,$selected,$displayEffectiveDate);
        $balance=$agingSummary['akhir'];
        $lebih=$agingSummary['lebih'];
        $available=max(0,round(-$balance-pcsPostedForEffectiveMonth($conn,$selected,$displayEffectiveDate),2));
    }
    catch(Throwable $e){$error='Gagal membaca Aging sumber: '.$e->getMessage();}
}
$reportStart = trim((string)($_GET['start_date'] ?? date('Y-01-01')));
$reportEnd = trim((string)($_GET['end_date'] ?? date('Y-m-d')));
foreach (['reportStart', 'reportEnd'] as $dateVar) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $$dateVar) || !checkdate((int)substr($$dateVar,5,2),(int)substr($$dateVar,8,2),(int)substr($$dateVar,0,4))) {
        $$dateVar = date('Y-m-d');
    }
}
if ($reportStart > $reportEnd) [$reportStart,$reportEnd]=[$reportEnd,$reportStart];
$rows=[];
if ($tableReady) {
    $st=mysqli_prepare($conn,"SELECT s.*, m.customer AS current_customer FROM customer_credit_settlement s LEFT JOIN m_customer m ON m.customer_id COLLATE utf8mb4_general_ci = s.customer_id COLLATE utf8mb4_general_ci WHERE (?='' OR s.customer_id=?) AND s.settlement_date BETWEEN ? AND ? ORDER BY s.id DESC LIMIT 200");
    mysqli_stmt_bind_param($st,'ssss',$selected,$selected,$reportStart,$reportEnd);mysqli_stmt_execute($st);
    $r=mysqli_stmt_get_result($st);while($x=mysqli_fetch_assoc($r))$rows[]=$x;mysqli_stmt_close($st);
}
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<style>
/* Tampilan mengikuti modul titip_uang.php; semua CSS dibatasi namespace pcs-wrap. */
.pcs-wrap *{box-sizing:border-box;font-family:'Segoe UI',Tahoma,Arial,sans-serif}
.pcs-wrap{background:#f0f2f5;padding:12px;color:#212529;font-size:11px}
.pcs-wrap .pcs-header{background:linear-gradient(135deg,#1e3c72 0%,#2a5298 100%);color:#fff;padding:10px 15px;border-radius:5px;display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px}
.pcs-wrap .pcs-header h5{margin:0;font-size:15px;display:flex;align-items:center;gap:7px}
.pcs-wrap .pcs-icon{width:14px;height:14px;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;vertical-align:-2px}
.pcs-wrap .pcs-icon svg{width:14px;height:14px;fill:currentColor}
.pcs-wrap .pcs-card{background:#fff;border:1px solid #dee2e6;border-radius:5px;padding:10px;margin-bottom:10px}
.pcs-wrap .pcs-filter-grid{display:grid;grid-template-columns:1fr 1fr 2fr auto;gap:8px;align-items:end}
.pcs-wrap .pcs-field label{display:block;font-size:10px;font-weight:700;color:#0d6efd;margin-bottom:3px;text-transform:uppercase}
.pcs-wrap .pcs-field input,.pcs-wrap .pcs-field select,.pcs-wrap .pcs-field textarea{width:100%;border:1px solid #ced4da;border-radius:3px;padding:6px 8px;font-size:11px;background:#fff;min-height:30px}
.pcs-wrap .pcs-field textarea{min-height:64px;resize:vertical}
.pcs-wrap .pcs-btn{padding:6px 12px;font-size:11px;font-weight:bold;border:0;border-radius:3px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:5px;line-height:1;min-height:30px;white-space:nowrap}
.pcs-wrap .pcs-btn:hover{filter:brightness(.95);text-decoration:none}
.pcs-wrap .pcs-btn:disabled{opacity:.55;cursor:not-allowed}
.pcs-wrap .pcs-success{background:#198754;color:#fff}.pcs-wrap .pcs-secondary{background:#6c757d;color:#fff}.pcs-wrap .pcs-dark{background:#212529;color:#fff}.pcs-wrap .pcs-danger{background:#dc3545;color:#fff}
.pcs-wrap .pcs-filter-actions{display:flex;gap:6px;align-items:center}
.pcs-wrap .pcs-summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:10px 0}
.pcs-wrap .pcs-sum-item{border:1px solid #dbe3ee;background:#f7f9fc;border-radius:4px;padding:10px}
.pcs-wrap .pcs-sum-item .pcs-sum-title{font-size:10px;color:#445875;font-weight:700;margin-bottom:5px}
.pcs-wrap .pcs-sum-item strong{font-size:18px;color:#1e3c72;display:block}
.pcs-wrap .pcs-title-small{font-size:12px;font-weight:700;color:#2b4c7e;margin:0 0 10px}
.pcs-wrap .pcs-entry-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:8px 0}
.pcs-wrap .pcs-info{color:#5c6573;font-size:10px;margin:8px 0}
.pcs-wrap .pcs-alert{padding:10px;border-radius:4px;margin-bottom:10px;background:#dff3e7;color:#155b36;border:1px solid #b3dfc3}
.pcs-wrap .pcs-alert.error{background:#fde8e8;color:#962e2e;border-color:#f2c4c4}
.pcs-wrap .pcs-table-scroll{max-height:560px;overflow:auto;border:1px solid #c0cddb;background:#fff}
.pcs-wrap .pcs-table{width:100%;min-width:1050px;border-collapse:collapse;font-size:9.5px}
.pcs-wrap .pcs-table th{position:sticky;top:0;background:#e9ecef;color:#2b4c7e;border:1px solid #c0cddb;padding:5px 4px;text-align:center;white-space:nowrap;z-index:2}
.pcs-wrap .pcs-table td{border:1px solid #d3d3d3;padding:4px;vertical-align:middle;white-space:nowrap}
.pcs-wrap .pcs-table tbody tr:hover td{background:#e8f2fe}
.pcs-wrap .pcs-table tfoot td{background:#f8f9fa;font-weight:700}
.pcs-wrap .pcs-text-center{text-align:center}.pcs-wrap .pcs-text-right{text-align:right}.pcs-wrap .pcs-money{font-variant-numeric:tabular-nums;text-align:right;font-family:Arial,Helvetica,sans-serif}
.pcs-wrap .pcs-table .pcs-reason{min-width:200px;max-width:330px;white-space:normal;overflow-wrap:anywhere}
.pcs-wrap .pcs-reverse-form{display:flex;align-items:center;gap:4px;min-width:260px}
.pcs-wrap .pcs-reverse-form input{border:1px solid #ced4da;border-radius:3px;padding:5px 6px;font-size:10px;min-width:145px;flex:1}
.pcs-wrap .select2-container{width:100%!important;font-size:11px}
.pcs-wrap .select2-container--default .select2-selection--single{height:30px;border:1px solid #ced4da;border-radius:3px;display:flex;align-items:center}
.pcs-wrap .select2-container--default .select2-selection--single .select2-selection__rendered{line-height:28px;color:#212529;padding-left:8px;font-size:11px}
.pcs-wrap .select2-container--default .select2-selection--single .select2-selection__arrow{height:28px}
@media(max-width:900px){.pcs-wrap .pcs-filter-grid{grid-template-columns:1fr 1fr}}
@media(max-width:640px){.pcs-wrap .pcs-filter-grid,.pcs-wrap .pcs-entry-grid,.pcs-wrap .pcs-summary{grid-template-columns:1fr}.pcs-wrap .pcs-header{flex-wrap:wrap}}
</style>
<div class="pcs-wrap">
  <div class="pcs-header">
    <h5><span class="pcs-icon"><svg viewBox="0 0 24 24"><path d="M3 6h18v12H3V6Zm2 2v8h14V8H5Zm7 1a3 3 0 1 1 0 6 3 3 0 0 1 0-6Z"/></svg></span>Penyelesaian Kredit Customer</h5>
    <a target="_blank" rel="noopener" href="modul/transaksi/cetak_laporan_penyelesaian_kredit.php?start_date=<?=urlencode($reportStart)?>&amp;end_date=<?=urlencode($reportEnd)?>&amp;customer_id=<?=urlencode($selected)?>" class="pcs-btn pcs-success"><span class="pcs-icon"><svg viewBox="0 0 24 24"><path d="M6 2h12v5H6V2Zm12 7h2a2 2 0 0 1 2 2v7h-4v4H6v-4H2v-7a2 2 0 0 1 2-2h14Zm-2 7H8v4h8v-4Zm3-5a1 1 0 1 0 0 2 1 1 0 0 0 0-2Z"/></svg></span>Cetak Laporan</a>
  </div>
  <?php if (!$registryReady): ?><div class="pcs-alert error">Register Kredit Historis belum aktif. Jalankan SQL migrasi register terlebih dahulu.</div><?php endif; ?>
  <?php if (!$tableReady): ?><div class="pcs-alert error">Tabel <code>customer_credit_settlement</code> belum tersedia. Jalankan migration.sql terlebih dahulu.</div><?php elseif (!$documentDateReady): ?><div class="pcs-alert error">Kolom <code>document_date</code> belum tersedia. Jalankan SQL revisi dua tanggal sebelum menyimpan.</div><?php endif; ?>
  <?php if ($message): ?><div class="pcs-alert"><?= pcsH($message) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="pcs-alert error"><?= pcsH($error) ?></div><?php endif; ?>
  <div class="pcs-card">
    <form method="get" action="index.php">
      <input type="hidden" name="page" value="penyelesaian_kredit"><input type="hidden" name="source_period" class="pcs-source-period-value" value="<?=pcsH($sourcePeriod)?>">
      <div class="pcs-filter-grid">
        <div class="pcs-field"><label>Start Date</label><input type="text" class="pcs-calendar" name="start_date" value="<?= pcsH($reportStart) ?>" autocomplete="off"></div>
        <div class="pcs-field"><label>End Date</label><input type="text" class="pcs-calendar" name="end_date" value="<?= pcsH($reportEnd) ?>" autocomplete="off"></div>
        <div class="pcs-field"><label>Nama Customer</label><select name="customer_id" class="pcs-select-customer"><option value="">-- Semua Customer --</option><?php foreach ($customerRows as $c): ?><option value="<?=pcsH($c['customer_id'])?>" <?=($selected===$c['customer_id']?'selected':'')?>><?=pcsH($c['customer_id'].' - '.$c['customer'])?></option><?php endforeach; ?></select></div>
        <div class="pcs-filter-actions"><button type="submit" class="pcs-btn pcs-dark">Cari</button><a class="pcs-btn pcs-secondary" href="index.php?page=penyelesaian_kredit">Reset</a></div>
      </div>
    </form>
  </div>
  <div class="pcs-card">
    <div class="pcs-title-small">PERIODE AGING SUMBER (REFERENSI HISTORIS)</div>
    <div class="pcs-field" style="max-width:310px">
      <label>Bulan / Tahun Aging</label>
      <select id="pcs-source-period" class="pcs-source-period">
        <?php foreach($sourcePeriodOptions as $p): ?>
        <option value="<?=pcsH($p)?>" <?=$sourcePeriod===$p?'selected':''?>><?=pcsH(date('F Y',strtotime($p.'-01')))?> (<?=pcsH($p)?>)</option>
        <?php endforeach; ?>
      </select>
    </div>
    <div id="pcs-historic-preview" class="pcs-info" aria-live="polite">
      <?php if($selected): ?>Memuat posisi Aging periode sumber...<?php else: ?>Pilih customer pada filter, lalu klik Cari untuk melihat posisi Aging historis.<?php endif; ?>
    </div>
   
  </div>
  <div class="pcs-card" id="pcs-register">
    <div class="pcs-title-small">REGISTER KREDIT HISTORIS — BASELINE 31 AUGUST 2026</div>
    
    <?php if ($selected && $registryReady): ?>
      <form method="post" action="index.php?page=penyelesaian_kredit&amp;customer_id=<?=urlencode($selected)?>#pcs-register" onsubmit="return confirm('Finance telah memeriksa bahwa kredit ini masih belum digunakan dan memang menjadi kewajiban?');">
        <input type="hidden" name="csrf" value="<?=pcsH($_SESSION['csrf_pcs'])?>"><input type="hidden" name="action" value="register"><input type="hidden" name="customer_id" value="<?=pcsH($selected)?>">
        <input type="hidden" name="source_period" value="<?=pcsH($sourcePeriod)?>"><input type="hidden" name="baseline_date" value="2026-08-31">
        <div class="pcs-entry-grid">
          <div class="pcs-field"><label>Nominal Kredit Historis Diverifikasi (Rp)</label><input type="number" name="register_amount" min="1" step="1" placeholder="Contoh KAYU MAS: 480570" required></div>
          <div class="pcs-field"><label>Sumber Kredit</label><input value="Baseline 31-Aug-2026 — bucket LEBIH" readonly></div>
        </div>
        <div class="pcs-field"><label>Keterangan Verifikasi Finance</label><textarea name="register_remarks" maxlength="2000" required placeholder="Jelaskan hasil penelusuran kredit dan alasan masih tercatat sebagai kewajiban"></textarea></div>
        <label style="display:block;margin:9px 0"><input type="checkbox" name="finance_confirmed" value="1" required> Saya telah memeriksa bahwa nominal ini merupakan kewajiban customer yang masih tersedia, belum dipakai untuk invoice, dan belum diselesaikan.</label>
        <button type="submit" class="pcs-btn pcs-dark">Daftarkan Kredit Historis</button>
      </form>
      <div class="pcs-table-scroll" style="margin-top:12px"><table class="pcs-table" style="min-width:700px"><thead><tr><th>No. Register</th><th>Sumber</th><th>Kredit Diverifikasi</th><th>Terpakai</th><th>Sisa</th><th>Petugas</th></tr></thead><tbody>
      <?php if (!$registryRows): ?><tr><td colspan="6" class="pcs-text-center">Belum ada register kredit historis untuk customer ini.</td></tr><?php else: foreach($registryRows as $r): ?><tr><td><?=pcsH($r['register_no'])?></td><td><?=pcsH($r['source_date'].' / '.$r['source_bucket'])?></td><td class="pcs-money">Rp <?=pcsRp($r['credit_amount'])?></td><td class="pcs-money">Rp <?=pcsRp($r['used_amount'])?></td><td class="pcs-money">Rp <?=pcsRp(max(0,(float)$r['credit_amount']-(float)$r['used_amount']))?></td><td><?=pcsH($r['verified_by'])?></td></tr><?php endforeach;endif; ?></tbody></table></div>
    <?php else: ?><p class="pcs-info">Pilih customer dan jalankan SQL register dahulu.</p><?php endif; ?>
  </div>
  <div class="pcs-card" id="pcs-input">
    <div class="pcs-title-small">INPUT PENYELESAIAN KREDIT</div>
    <p class="pcs-info">Tanggal Dokumen adalah tanggal pencatatan administrasi; Tanggal Efektif Aging menentukan periode TITIP khusus. Keduanya tidak harus dalam bulan yang sama.</p>
    <?php if (!$selected): ?>
      <div class="pcs-info">Pilih customer pada filter di atas, lalu klik Cari untuk melihat saldo kredit tersedia.</div>
    <?php elseif ($tableReady && $available !== null): ?>
      <div class="pcs-summary">
        <div class="pcs-sum-item"><div class="pcs-sum-title" id="pcs-historic-akhir-title">SALDO AKHIR AGING PERIODE PILIHAN</div><strong id="pcs-historic-akhir">Memuat...</strong></div>
        <div class="pcs-sum-item"><div class="pcs-sum-title" id="pcs-historic-lebih-title">LEBIH AGING PERIODE PILIHAN</div><strong id="pcs-historic-lebih">Memuat...</strong></div>
      </div>
      <form method="post" action="index.php?page=penyelesaian_kredit&amp;customer_id=<?=urlencode($selected)?>#pcs-input" onsubmit="return confirm('Simpan penyelesaian kredit? Transaksi tidak dapat diedit dan hanya bisa dibalik dengan histori.');">
        <input type="hidden" name="csrf" value="<?=pcsH($_SESSION['csrf_pcs'])?>"><input type="hidden" name="action" value="save"><input type="hidden" name="customer_id" value="<?=pcsH($selected)?>"><input type="hidden" name="source_period" class="pcs-source-period-value" value="<?=pcsH($sourcePeriod)?>">
        <div class="pcs-entry-grid">
          <?php
            // Saat neto customer tidak memiliki kredit, default ke register historis
            // yang masih memiliki sisa. Pilihan tetap bisa diubah oleh user.
            $registerOptions = array_values(array_filter($registryRows, static function($rr) {
                return ((float)$rr['credit_amount'] - (float)$rr['used_amount']) > 0.005;
            }));
            $defaultRegisterId = ($available < 0.005 && count($registerOptions) === 1)
                ? (int)$registerOptions[0]['id'] : 0;
          ?>
          <div class="pcs-field">
            <label>Sumber Kredit untuk Penyelesaian</label>
            <select name="register_id" required>
              <?php if ($available < 0.005 && count($registerOptions) > 1): ?>
                <option value="" selected disabled>-- Pilih register kredit historis --</option>
              <?php endif; ?>
              <option value="0" <?=($defaultRegisterId===0 && !($available < 0.005 && count($registerOptions)>1))?'selected':''?>>Kredit neto customer (existing)<?= $available < 0.005 ? ' — Rp 0,00' : '' ?></option>
              <?php foreach ($registerOptions as $rr):
                $remaining = (float)$rr['credit_amount'] - (float)$rr['used_amount']; ?>
                <option value="<?=(int)$rr['id']?>" <?=($defaultRegisterId===(int)$rr['id'])?'selected':''?>><?=pcsH($rr['register_no'])?> — sisa Rp <?=pcsRp($remaining)?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="pcs-field"><label>Nominal Penyelesaian (Rp)</label><input name="amount" inputmode="numeric" type="number" step="1" min="1" value="" placeholder="Masukkan nominal manual" required></div>
          <div class="pcs-field"><label>Tanggal Dokumen</label><input type="text" class="pcs-document-calendar" name="document_date" value="<?=pcsH($displayDocumentDate)?>" autocomplete="off" required></div>
          <div class="pcs-field"><label>Tanggal Efektif Aging</label><input type="text" class="pcs-settlement-calendar" name="settlement_date" value="<?=pcsH($displayEffectiveDate)?>" autocomplete="off" required></div>
        </div>
        <div class="pcs-field"><label>Alasan Penyelesaian</label><textarea name="remarks" maxlength="2000" required placeholder="Isi alasan penyelesaian kredit customer"></textarea></div>
        <p class="pcs-info">Nominal diisi positif. Tanggal Dokumen dapat dipilih dari bulan sebelumnya; Tanggal Efektif Aging menentukan bulan TITIP negatif dicatat. Contoh dokumen 30-Nov-2026, efektif 01-Dec-2026: TITIP masuk Desember. Titip normal tetap terpisah.</p>
        <?php if ($available < 1): ?>
          
        <?php endif; ?>
        <button type="submit" class="pcs-btn pcs-success">Simpan Penyelesaian Kredit</button>
      </form>
    <?php endif; ?>
  </div>
  <div class="pcs-card">
    <div class="pcs-title-small">LAPORAN PENYELESAIAN KREDIT</div>
    <div class="pcs-table-scroll">
      <table class="pcs-table"><thead><tr><th>No</th><th>Tgl Dokumen</th><th>Tgl Efektif Aging</th><th>No. Dokumen</th><th>Customer ID</th><th>Nama Customer</th><th>Jenis</th><th>Nominal</th><th>Keterangan</th><th>Petugas</th><th>Aksi</th></tr></thead>
      <tbody>
        <?php if (!$rows): ?><tr><td colspan="11" class="pcs-text-center" style="padding:15px;color:#777">Tidak ada data penyelesaian kredit pada filter ini.</td></tr><?php else: ?>
        <?php foreach ($rows as $i=>$r): ?><tr>
          <td class="pcs-text-center"><?= $i+1 ?></td>
          <td class="pcs-text-center"><?=pcsH(date('d-M-Y', strtotime($r['document_date'] ?? $r['settlement_date'])))?></td>
          <td class="pcs-text-center"><?=pcsH(date('d-M-Y', strtotime($r['settlement_date'])))?></td>
          <td><?=pcsH($r['settlement_no'])?></td>
          <td><?=pcsH($r['customer_id'])?></td>
          <td><?=pcsH($r['customer_name'])?></td>
          <td class="pcs-text-center"><?=pcsH($r['entry_type'])?></td>
          <td class="pcs-money"><?=($r['entry_type']==='REVERSAL'?'-':'')?>Rp <?=pcsRp($r['amount'])?></td>
          <td class="pcs-reason"><?=pcsH($r['remarks'])?><?=!empty($r['register_id'])?'<div style="color:#2a5298">Register #'.(int)$r['register_id'].'</div>':''?></td>
          <td><?=pcsH($r['create_user'])?></td>
          <td><?php if ($r['entry_type']==='SETTLEMENT'): ?>
            <form class="pcs-reverse-form" method="post" action="index.php?page=penyelesaian_kredit&amp;customer_id=<?=urlencode($selected)?>" onsubmit="return confirm('Buat jurnal pembalik untuk transaksi ini?');">
              <input type="hidden" name="csrf" value="<?=pcsH($_SESSION['csrf_pcs'])?>"><input type="hidden" name="customer_id" value="<?=pcsH($selected)?>"><input type="hidden" name="source_period" class="pcs-source-period-value" value="<?=pcsH($sourcePeriod)?>"><input type="hidden" name="action" value="reverse"><input type="hidden" name="id" value="<?=(int)$r['id']?>">
              <input name="reverse_reason" placeholder="Alasan pembatalan" required><button type="submit" class="pcs-btn pcs-danger">Reversal</button>
            </form>
          <?php endif; ?></td>
        </tr><?php endforeach; ?><?php endif; ?>
      </tbody></table>
    </div>
  </div>
  <p class="pcs-info">Penyelesaian kredit tercatat terpisah dari uang titip dan pembayaran. Pengakuan pendapatan mengikuti keputusan akuntansi Finance yang sah.</p>
</div>
<script>
(function(){
  if(typeof flatpickr!=='undefined') {
    // Filter tanggal: format database ISO, tampilan d-M-Y seperti modul titip_uang.
    flatpickr('.pcs-wrap .pcs-calendar',{
      dateFormat:'Y-m-d', altInput:true, altFormat:'d-M-Y',
      allowInput:false, disableMobile:true
    });
    // Tanggal Dokumen dipisahkan dari tanggal efektif, tanpa mengubah perhitungan Aging.
    flatpickr('.pcs-wrap .pcs-document-calendar',{
      dateFormat:'Y-m-d', altInput:true, altFormat:'d-M-Y',
      defaultDate:'<?=pcsH($displayDocumentDate)?>',
      minDate:'2026-08-01', maxDate:'<?=date('Y-m-d')?>',
      allowInput:false, disableMobile:true
    });
    // Tanggal efektif: integrasi Aging hanya mendukung mulai Desember 2026.
    flatpickr('.pcs-wrap .pcs-settlement-calendar',{
      dateFormat:'Y-m-d', altInput:true, altFormat:'d-M-Y',
      defaultDate:'<?=pcsH($displayEffectiveDate)?>',
      minDate:'2026-12-01', maxDate:'<?=date('Y-m-d')?>',
      allowInput:false, disableMobile:true
    });
  }
  function pcsUpdateHistoricPreview(){
    var period=document.getElementById('pcs-source-period');
    var target=document.getElementById('pcs-historic-preview');
    if (!period || !target) return;
    document.querySelectorAll('.pcs-source-period-value').forEach(function(el){el.value=period.value;});
    var cid=<?=json_encode($selected, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    if (!cid) {target.textContent='Pilih customer dahulu, lalu klik Cari.';return;}
    target.textContent='Memuat posisi Aging historis...';
    var akhirBox=document.getElementById('pcs-historic-akhir');
    var lebihBox=document.getElementById('pcs-historic-lebih');
    var akhirTitle=document.getElementById('pcs-historic-akhir-title');
    var lebihTitle=document.getElementById('pcs-historic-lebih-title');
    if(akhirBox) akhirBox.textContent='Memuat...';
    if(lebihBox) lebihBox.textContent='Memuat...';
    var url='modul/transaksi/pcs_preview_aging.php?customer_id='+encodeURIComponent(cid)+'&period='+encodeURIComponent(period.value);
    fetch(url,{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(data){
      if(!data.ok) throw Error(data.message||'Aging tidak dapat dibaca.');
      var fmt=function(n){return Number(n).toLocaleString('id-ID',{minimumFractionDigits:2,maximumFractionDigits:2});};
      if(akhirBox) akhirBox.textContent='Rp '+fmt(data.akhir);
      if(lebihBox) lebihBox.textContent='Rp '+fmt(data.lebih);
      if(akhirTitle) akhirTitle.textContent='SALDO AKHIR AGING '+data.period+' (REFERENSI)';
      if(lebihTitle) lebihTitle.textContent='LEBIH AGING '+data.period+' (REFERENSI)';
      target.textContent='Indikasi LEBIH negatif periode '+data.period+': Rp '+fmt(Math.max(0,-data.lebih))+' ';
    }).catch(function(e){
      if(akhirBox) akhirBox.textContent='Tidak tersedia';
      if(lebihBox) lebihBox.textContent='Tidak tersedia';
      target.textContent='Gagal membaca Aging historis: '+e.message;
    });
  }
  var periodSelect=document.getElementById('pcs-source-period');
  if(periodSelect){periodSelect.addEventListener('change',pcsUpdateHistoricPreview);pcsUpdateHistoricPreview();}
  if(typeof jQuery!=='undefined' && jQuery.fn.select2) jQuery(function($){$('.pcs-wrap .pcs-select-customer').select2({placeholder:'-- Pilih Customer --',allowClear:true,width:'100%'});});
})();
</script>
