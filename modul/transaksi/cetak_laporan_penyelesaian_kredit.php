<?php
// Cetak laporan penyelesaian kredit; baca tabel khusus, tidak mengubah saldo titip normal.
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['username'])) {
    echo "<script>window.location.href='../../login.php';</script>";
    exit;
}
require_once __DIR__ . '/../../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, 'utf8mb4');
date_default_timezone_set('Asia/Jakarta');
function pcsPrintH($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function pcsPrintMoney($v) { return number_format((float)$v, 2, ',', '.'); }
function pcsPrintDate($v) { return date('d-M-Y', strtotime((string)$v)); }
function pcsPrintInputDate($v, $default) {
    $v = trim((string)$v);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v)) return $default;
    [$y,$m,$d] = array_map('intval', explode('-', $v));
    return checkdate($m,$d,$y) ? $v : $default;
}
$start = pcsPrintInputDate($_GET['start_date'] ?? '', date('Y-01-01'));
$end = pcsPrintInputDate($_GET['end_date'] ?? '', date('Y-m-d'));
if ($start > $end) [$start,$end] = [$end,$start];
$cid = trim((string)($_GET['customer_id'] ?? ''));
if ($cid !== '' && !preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $cid)) { http_response_code(400); exit('Customer tidak valid.'); }
$customerLabel = 'Semua Customer';
if ($cid !== '') {
    $st = mysqli_prepare($conn, 'SELECT customer FROM m_customer WHERE customer_id = ? LIMIT 1');
    mysqli_stmt_bind_param($st, 's', $cid);
    mysqli_stmt_execute($st);
    $c = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    mysqli_stmt_close($st);
    $customerLabel = $cid . ' - ' . ($c['customer'] ?? 'Customer tidak ditemukan');
}
$sql = "SELECT document_date, settlement_date, settlement_no, customer_id, customer_name, amount, entry_type, remarks, create_user
        FROM customer_credit_settlement
        WHERE settlement_date BETWEEN ? AND ?";
if ($cid !== '') $sql .= ' AND customer_id = ?';
$sql .= ' ORDER BY settlement_date ASC, id ASC';
$st = mysqli_prepare($conn, $sql);
if ($cid === '') mysqli_stmt_bind_param($st, 'ss', $start, $end);
else mysqli_stmt_bind_param($st, 'sss', $start, $end, $cid);
mysqli_stmt_execute($st);
$res = mysqli_stmt_get_result($st);
$rows=[]; $total=0.0;
while ($r = mysqli_fetch_assoc($res)) {
    $signed = (float)$r['amount'] * ($r['entry_type'] === 'REVERSAL' ? -1 : 1);
    $r['signed'] = $signed; $total += $signed; $rows[]=$r;
}
mysqli_stmt_close($st);
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><title>Cetak Laporan Penyelesaian Kredit</title>
<style>
@page{size:A4 landscape;margin:12mm}
*{box-sizing:border-box}body{font-family:Arial,sans-serif;color:#000;margin:0;padding:16px;font-size:11px}
.toolbar{text-align:right;margin-bottom:12px}.toolbar button{border:0;background:#1e3c72;color:#fff;padding:9px 18px;cursor:pointer;border-radius:4px}
h2{text-align:center;font-size:17px;margin:0 0 6px}.subtitle{text-align:center;margin-bottom:16px;line-height:1.5}
table{width:100%;border-collapse:collapse;font-size:10px}th,td{border:1px solid #444;padding:5px 6px;vertical-align:top}
th{background:#e9ecef;text-align:center}td.money{text-align:right;white-space:nowrap}td.center{text-align:center;white-space:nowrap}
tfoot td{font-weight:bold;background:#f3f4f6}.remarks{overflow-wrap:anywhere;max-width:260px}
@media print{body{padding:0}.toolbar{display:none}thead{display:table-header-group}tr{break-inside:avoid;page-break-inside:avoid}th{background:#eee!important;color:#000!important}}
</style></head><body>
<div class="toolbar"><button type="button" onclick="window.print()">Cetak / Print</button></div>
<h2>LAPORAN PENYELESAIAN KREDIT CUSTOMER</h2>
<div class="subtitle">Periode: <?=pcsPrintH(pcsPrintDate($start))?> s/d <?=pcsPrintH(pcsPrintDate($end))?><br>Customer: <?=pcsPrintH($customerLabel)?></div>
<table><thead><tr><th>No.</th><th>Tgl Dokumen</th><th>Tgl Efektif Aging</th><th>No. Dokumen</th><th>ID Customer</th><th>Nama Customer</th><th>Jenis</th><th>Nominal Penyelesaian</th><th>Keterangan</th><th>Petugas</th></tr></thead><tbody>
<?php if (!$rows): ?><tr><td colspan="10" class="center">Tidak ada transaksi pada periode yang dipilih.</td></tr><?php else: foreach ($rows as $i=>$r): ?>
<tr><td class="center"><?=$i+1?></td><td class="center"><?=pcsPrintH(pcsPrintDate($r['document_date'] ?: $r['settlement_date']))?></td><td class="center"><?=pcsPrintH(pcsPrintDate($r['settlement_date']))?></td><td><?=pcsPrintH($r['settlement_no'])?></td><td><?=pcsPrintH($r['customer_id'])?></td><td><?=pcsPrintH($r['customer_name'])?></td><td class="center"><?=pcsPrintH($r['entry_type']==='REVERSAL'?'Pembatalan':'Penyelesaian')?></td><td class="money"><?=($r['signed']<0?'-':'')?>Rp <?=pcsPrintMoney(abs($r['signed']))?></td><td class="remarks"><?=pcsPrintH($r['remarks'])?></td><td><?=pcsPrintH($r['create_user'])?></td></tr>
<?php endforeach; endif; ?></tbody><tfoot><tr><td colspan="7" style="text-align:right">TOTAL BERSIH PENYELESAIAN</td><td class="money"><?=($total<0?'-':'')?>Rp <?=pcsPrintMoney(abs($total))?></td><td colspan="2"></td></tr></tfoot></table>
<p style="font-size:10px;margin-top:12px">Nominal pada laporan ini adalah nilai penyelesaian kredit. Pada Aging, transaksi penyelesaian ditampilkan sebagai TITIP negatif; reversal membalikkan efeknya. Transaksi tidak mengubah saldo titip uang normal.</p>
</body></html>
