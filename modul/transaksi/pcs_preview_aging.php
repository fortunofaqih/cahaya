<?php
/** Endpoint read-only: satu request = satu include Aging, menghindari function redeclare. */
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');
if (!isset($_SESSION['username'])) { http_response_code(401);echo json_encode(['ok'=>false,'message'=>'Session login berakhir.']);exit; }
$cid=trim((string)($_GET['customer_id']??''));
$period=trim((string)($_GET['period']??''));
$maxPeriod=date('Y-m',strtotime(date('Y-m-01').' -1 day'));
if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/D',$cid) ||
    !preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$period) ||
    $period<'2026-08' || $period>$maxPeriod) {
    http_response_code(400);echo json_encode(['ok'=>false,'message'=>'Customer atau periode tidak valid.']);exit;
}
try {
    require_once __DIR__.'/../../koneksi.php';
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    mysqli_set_charset($conn,'utf8mb4');
    $st=mysqli_prepare($conn,"SELECT customer_id FROM m_customer WHERE customer_id=? AND COALESCE(is_active,'Checked')='Checked' LIMIT 1");
    mysqli_stmt_bind_param($st,'s',$cid);mysqli_stmt_execute($st);
    $valid=mysqli_fetch_assoc(mysqli_stmt_get_result($st));mysqli_stmt_close($st);
    if(!$valid) throw new RuntimeException('Customer tidak aktif / tidak ditemukan.');
    $_GET=['bulan'=>(int)substr($period,5,2),'tahun'=>(int)substr($period,0,4),'filter_by'=>'pelanggan','filter_value'=>$cid];
    ob_start();
    try {
        include __DIR__.'/cetak_aging_piutang_detail.php';
        $amounts=$customers[$cid]['amounts']??[];
        $data=['ok'=>true,'period'=>$period,'akhir'=>(float)($amounts['akhir']??0),'lebih'=>(float)($amounts['b_lebih']??0)];
    } finally {ob_end_clean();}
    echo json_encode($data);
} catch(Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok'=>false,'message'=>'Periksa integrasi Aging dan koneksi database. Detail: '.$e->getMessage()]);
}
