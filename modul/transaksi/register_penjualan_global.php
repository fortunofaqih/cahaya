<?php

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['username'])) {
    echo "<script>window.location.href='../../login.php';</script>";
    exit;
}
include __DIR__ . '/../../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, 'utf8mb4');

function h($v){ return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function parseDateR($v,$f){
    $v=trim((string)$v);
    if($v==='') return $f;
    foreach(['d-M-Y','Y-m-d','d-m-Y','d/m/Y'] as $fmt){
        $d=DateTime::createFromFormat($fmt,$v);
        if($d instanceof DateTime) return $d->format('Y-m-d');
    }
    return $f;
}
/**
 * Register penjualan global
 * Normalisasi tampilan Shipping No menjadi 6 digit.
 * - Jika nilai hanya digit dan panjang < 6 -> pad leading zero.
 * - Jika sudah 6 digit atau mengandung non-digit -> biarkan apa adanya.
 * - NULL / kosong -> biarkan kosong.
 */
function fmtShippingNoR($v) {
    $v = trim((string)($v ?? ''));

    if ($v === '') {
        return '';
    }

    if (ctype_digit($v) && strlen($v) < 6) {
        return str_pad($v, 6, '0', STR_PAD_LEFT);
    }

    return $v;
}
function fmtDateR($d){
    if(empty($d)||$d==='0000-00-00') return '';
    $t=strtotime($d); return $t?date('d-M-Y',$t):'';
}
function fmtMoneyR($v){
    // Buang pecahan desimal tanpa pembulatan.
    // Contoh: 400.412.886,50 -> 400.412.886,00
    $v=(float)$v;
    $whole=$v<0 ? ceil($v) : floor($v);
    return number_format($whole,2,',','.');
}
function fmtQtyR($v){
    $s=number_format((float)$v,2,',','.');
    return rtrim(rtrim($s,'0'),',');
}

function classifyCategoryR($inventoryName){
    $n = strtoupper(trim((string)$inventoryName));
    if($n==='') return 'LAIN LAIN';

    /*
     * LAIN LAIN pada Register Penjualan Global adalah ringkasan seluruh
     * kategori yang ditampilkan di Register Penjualan Global Detail:
     *
     * HD, HD WARNA, HD KRESEK, HD SABLON, PP SABLON,
     * TALI KG, TALI LOS, BAHAN, TERPAL, BOX, SEDOTAN, dan LAIN-LAIN detail.
     *
     * Karena itu kategori detail harus diprioritaskan sebelum PP/PE global.
     * Contoh penting: "PP SABLON" harus masuk LAIN LAIN, bukan PP.
     */
    if(strpos($n,'SEDOTAN')!==false) return 'LAIN LAIN';

    if(
        preg_match('/(^|[^A-Z])PP([^A-Z]|$)/',$n) &&
        strpos($n,'SABLON')!==false
    ) return 'LAIN LAIN';

    if(
        preg_match('/(^|[^A-Z])HD([^A-Z]|$)/',$n)
    ) return 'LAIN LAIN';

    if(
        strpos($n,'TALI')!==false &&
        (
            preg_match('/(^|[^A-Z])KG([^A-Z]|$)/',$n) ||
            strpos($n,'LOS')!==false
        )
    ) return 'LAIN LAIN';

    if(preg_match('/(^|[^A-Z])BAHAN([^A-Z]|$)/',$n)) return 'LAIN LAIN';
    if(strpos($n,'TERPAL')!==false) return 'LAIN LAIN';
    if(preg_match('/(^|[^A-Z])BOX([^A-Z]|$)/',$n)) return 'LAIN LAIN';

    /*
     * Kategori utama Register Penjualan Global tetap seperti existing.
     */
    if(preg_match('/(^|[^A-Z])PE([^A-Z]|$)/',$n) && strpos($n,'WARNA')!==false) return 'PE WARNA';
    if(strpos($n,'KERTAS')!==false) return 'KERTAS';
    if(preg_match('/(^|[^A-Z])PP([^A-Z]|$)/',$n)) return 'PP';
    if(preg_match('/(^|[^A-Z])PE([^A-Z]|$)/',$n)) return 'PE';

    /*
     * Inventory di luar kategori utama di atas adalah LAIN-LAIN detail
     * (contoh: ONGKOS, PELET, dan kategori detail lainnya).
     */
    return 'LAIN LAIN';
}
function emptyCatR(){ return ['qty'=>0.0,'qty_kg'=>0.0,'rp'=>0.0]; }
function emptyGrandR(){
    return [
        'total'=>0.0,'penjualan'=>0.0,
        'PP'=>emptyCatR(),'KERTAS'=>emptyCatR(),'PE'=>emptyCatR(),
        'PE WARNA'=>emptyCatR(),'LAIN LAIN'=>emptyCatR()
    ];
}

$today=date('Y-m-d');
$startDate=parseDateR($_GET['start_date']??'',date('Y-m-01'));
$endDate=parseDateR($_GET['end_date']??'',$today);
if(strtotime($startDate)>strtotime($endDate)) [$startDate,$endDate]=[$endDate,$startDate];

// Sorting hanya untuk Shipping No. dan Invoice No.
$sort = strtolower(trim((string)($_GET['sort'] ?? 'shipping_no')));
$dir  = strtolower(trim((string)($_GET['dir'] ?? 'asc')));

$allowedSort = ['shipping_no', 'invoice_no'];
$allowedDir  = ['asc', 'desc'];

if (!in_array($sort, $allowedSort, true)) {
    $sort = 'shipping_no';
}
if (!in_array($dir, $allowedDir, true)) {
    $dir = 'asc';
}

$orderColumn = $sort === 'invoice_no' ? 'di.invoice_no' : 'di.shipping_no';
$orderDirection = strtoupper($dir);

function sortUrlR($column, $currentSort, $currentDir, $startDate, $endDate) {
    $nextDir = ($currentSort === $column && $currentDir === 'asc') ? 'desc' : 'asc';
    return 'index.php?' . http_build_query([
        'page' => 'register_penjualan_global',
        'start_date' => fmtDateR($startDate),
        'end_date' => fmtDateR($endDate),
        'sort' => $column,
        'dir' => $nextDir,
    ]);
}

function sortIconR($column, $currentSort, $currentDir) {
    if ($currentSort !== $column) return '↕';
    return $currentDir === 'asc' ? '▲' : '▼';
}

/*
 * Register Penjualan Global berbasis INVOICE:
 * - TOTAL       = det_invoice.total
 * - PENJUALAN   = det_invoice.subtotal
 * - Qty         = det_shipping (rule existing)
 * - Qty KG      = invoice_qty_current.qty_invoice bila ada koreksi; jika tidak, det_shipping
 * - Rp kategori = dialokasikan dari det_invoice.subtotal
 *
 * Jika satu shipping hanya berisi satu kategori, seluruh subtotal invoice
 * masuk ke kategori tersebut. Jika suatu saat ada multi kategori dalam satu
 * shipping, subtotal invoice dibagi proporsional berdasarkan nilai referensi
 * detail barang, sehingga total seluruh kategori tetap sama dengan subtotal invoice.
 */
$sql = "
SELECT * FROM (

SELECT
    di.invoice_no,
    di.shipping_no,
    hi.invoice_date,
    hi.customer_name,
    COALESCE(di.total,0) AS total_invoice_shipping,
    COALESCE(di.subtotal,0) AS penjualan_shipping,
    ds.id AS shipping_detail_id,
    COALESCE(
        NULLIF(TRIM(ds.inventory_name),''),
        NULLIF(TRIM(mi.inventory_name),''),
        ''
    ) AS inventory_name,

    CASE
        WHEN UPPER(TRIM(COALESCE(ds.uom_pack_shipping,'')))<>'' 
         AND UPPER(TRIM(COALESCE(ds.uom_pack_shipping,'')))<>'KG'
            THEN COALESCE(ds.qty_pack_shipping,0)
        WHEN UPPER(TRIM(COALESCE(ds.uom_detail_shipping,'')))<>'' 
         AND UPPER(TRIM(COALESCE(ds.uom_detail_shipping,'')))<>'KG'
            THEN COALESCE(ds.qty_detail_shipping,0)
        ELSE COALESCE(ds.qty_shipping,0)
    END AS category_qty,

    CASE
        WHEN UPPER(TRIM(COALESCE(ds.uom_shipping,'')))='KG'
            THEN COALESCE(qic.qty_invoice, ds.qty_shipping, 0)
        WHEN UPPER(TRIM(COALESCE(ds.uom_pack_shipping,'')))='KG'
            THEN COALESCE(qic.qty_invoice, ds.qty_pack_shipping, 0)
        WHEN UPPER(TRIM(COALESCE(ds.uom_detail_shipping,'')))='KG'
            THEN COALESCE(qic.qty_invoice, ds.qty_detail_shipping, 0)
        ELSE 0
    END AS category_qty_kg,

    CASE
        WHEN COALESCE(ds.subtotal,0)<>0
            THEN ABS(COALESCE(ds.subtotal,0))

        /*
         * Tambahan untuk item detail tanpa Qty (contoh ONGKOS):
         * nilai tetap mempunyai basis alokasi dari price_unit / price.
         * Rule existing selain kondisi ini tidak diubah.
         */
        WHEN COALESCE(ds.qty_shipping,0)=0
         AND COALESCE(ds.qty_pack_shipping,0)=0
         AND COALESCE(ds.qty_detail_shipping,0)=0
            THEN ABS(
                CASE
                    WHEN COALESCE(dso.price_unit,0)<>0 THEN COALESCE(dso.price_unit,0)
                    WHEN COALESCE(dso.price,0)<>0 THEN COALESCE(dso.price,0)
                    ELSE 0
                END
            )

        WHEN COALESCE(dso.price,0)<>0
            THEN ABS(
                COALESCE(dso.price,0) *
                CASE
                    WHEN COALESCE(ds.qty_pack_shipping,0)>0
                        THEN COALESCE(ds.qty_pack_shipping,0)
                    ELSE COALESCE(ds.qty_shipping,0)
                END
            )
        ELSE 0
    END AS allocation_basis, NULL AS manual_category

FROM det_invoice di
INNER JOIN head_invoice hi
    ON TRIM(hi.invoice_no)=TRIM(di.invoice_no)
INNER JOIN hed_shipping hs
    ON TRIM(hs.shipping_no)=TRIM(di.shipping_no)
INNER JOIN det_shipping ds
    ON TRIM(ds.shipping_no)=TRIM(di.shipping_no)
/* Satu koreksi aktif per invoice + detail shipping; tidak menggandakan baris. */
LEFT JOIN invoice_qty_current qic
    ON qic.invoice_no = di.invoice_no
   AND qic.shipping_detail_id = ds.id
LEFT JOIN m_inventory mi
    ON TRIM(mi.inventory_id)=TRIM(ds.inventory_id)
LEFT JOIN detail_sales_order dso
    ON dso.id=(
        SELECT MIN(dso2.id)
        FROM detail_sales_order dso2
        WHERE TRIM(dso2.order_no)=TRIM(hs.order_no)
          AND TRIM(dso2.inventory_id)=TRIM(ds.inventory_id)
    )

WHERE hi.invoice_date BETWEEN ? AND ?
  AND UPPER(COALESCE(di.invoice_no,'')) NOT LIKE '%CP-MCP%'
  AND UPPER(COALESCE(di.shipping_no,'')) NOT LIKE '%CP-MCP%'
  AND UPPER(COALESCE(hs.order_no,'')) NOT LIKE '%CP-MCP%'
 AND COALESCE(hi.invoice_type,'NORMAL') <> 'OTHER_CUSTOMER'

UNION ALL
SELECT hi.invoice_no, NULL, hi.invoice_date, hi.customer_name,
 COALESCE(hi.grand_total,0), COALESCE(hi.subtotal,0), im.id, im.inventory_name,
 CASE WHEN im.qty_pack>0 AND UPPER(TRIM(COALESCE(im.uom_pack,''))) NOT IN ('','KG') THEN im.qty_pack ELSE im.qty END,
 CASE WHEN UPPER(TRIM(im.uom))='KG' THEN im.qty WHEN UPPER(TRIM(im.uom_pack))='KG' THEN im.qty_pack ELSE 0 END,
 ABS(im.subtotal), im.category
 FROM head_invoice hi INNER JOIN det_invoice_manual im ON im.invoice_no=hi.invoice_no
 WHERE hi.invoice_date BETWEEN ? AND ? AND hi.invoice_type='OTHER_CUSTOMER'
 AND UPPER(COALESCE(hi.invoice_no,'')) NOT LIKE '%CP-MCP%'
) report_rows

ORDER BY
    CASE
        WHEN '{$sort}' = 'shipping_no'
            THEN LPAD(shipping_no, 6, '0')
        WHEN '{$sort}' = 'invoice_no'
            THEN invoice_no
        ELSE shipping_no
    END {$orderDirection},
    invoice_date ASC,
    shipping_no ASC,
    invoice_no ASC,
    shipping_detail_id ASC
";

$stmt=mysqli_prepare($conn,$sql);
if(!$stmt) die('SQL Register Penjualan Global Error: '.h(mysqli_error($conn)));
mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
mysqli_stmt_execute($stmt);
$res=mysqli_stmt_get_result($stmt);

$rows=[];
$grand=emptyGrandR();
$shippingGroups=[];

while($item=mysqli_fetch_assoc($res)){
    $key=trim((string)$item['invoice_no']).'|'.trim((string)$item['shipping_no']);

    if(!isset($shippingGroups[$key])){
        $shippingGroups[$key]=[
            'shipping_no'=>$item['shipping_no'],
            'invoice_no'=>$item['invoice_no'],
            'customer_name'=>$item['customer_name'],
            'total'=>(float)$item['total_invoice_shipping'],
            'penjualan'=>(float)$item['penjualan_shipping'],
            'items'=>[]
        ];
    }

    $manualCategory = strtoupper(trim((string)($item['manual_category'] ?? '')));
    $g = in_array($manualCategory,['PP','KERTAS','PE','PE WARNA','HD','HD WARNA','HD KRESEK','HD SABLON','PP SABLON','TALI KG','TALI LOS','BAHAN','TERPAL','BOX','SEDOTAN','LAIN-LAIN'],true) ? (in_array($manualCategory,['PP','KERTAS','PE','PE WARNA'],true) ? $manualCategory : 'LAIN LAIN') : classifyCategoryR($item['inventory_name']);

    $shippingGroups[$key]['items'][]=[
        'category'=>$g,
        'qty'=>(float)$item['category_qty'],
        'qty_kg'=>(float)$item['category_qty_kg'],
        'basis'=>(float)$item['allocation_basis']
    ];
}

mysqli_stmt_close($stmt);

foreach($shippingGroups as $key=>$ship){
    $rows[$key]=[
        'shipping_no'=>$ship['shipping_no'],
        'invoice_no'=>$ship['invoice_no'],
        'customer_name'=>$ship['customer_name'],
        'total'=>$ship['total'],
        'penjualan'=>$ship['penjualan'],
        'PP'=>emptyCatR(),'KERTAS'=>emptyCatR(),'PE'=>emptyCatR(),
        'PE WARNA'=>emptyCatR(),'LAIN LAIN'=>emptyCatR()
    ];

    $grand['total'] += $ship['total'];
    $grand['penjualan'] += $ship['penjualan'];

    $basisByCat=[];
    $totalBasis=0.0;

    foreach($ship['items'] as $it){
        $g=$it['category'];
        if(!isset($rows[$key][$g])) $g='LAIN LAIN';

        $rows[$key][$g]['qty'] += $it['qty'];
        $rows[$key][$g]['qty_kg'] += $it['qty_kg'];

        if(!isset($basisByCat[$g])) $basisByCat[$g]=0.0;
        $basisByCat[$g] += abs($it['basis']);
        $totalBasis += abs($it['basis']);
    }

    $catsInShipping=array_keys($basisByCat);

    if(count($catsInShipping)===1){
        $rows[$key][$catsInShipping[0]]['rp'] += $ship['penjualan'];
    } elseif($totalBasis>0){
        $allocated=0.0;
        $last=count($catsInShipping)-1;

        foreach($catsInShipping as $i=>$g){
            if($i===$last){
                $amount=$ship['penjualan']-$allocated;
            }else{
                $amount=$ship['penjualan']*($basisByCat[$g]/$totalBasis);
                $allocated += $amount;
            }
            $rows[$key][$g]['rp'] += $amount;
        }
    } elseif(!empty($catsInShipping)){
        /*
         * Safety fallback: bila satu shipping multi kategori tetapi seluruh
         * harga referensi 0, subtotal invoice tetap tidak boleh hilang.
         */
        $rows[$key][$catsInShipping[0]]['rp'] += $ship['penjualan'];
    }

    foreach(['PP','KERTAS','PE','PE WARNA','LAIN LAIN'] as $g){
        $grand[$g]['qty'] += $rows[$key][$g]['qty'];
        $grand[$g]['qty_kg'] += $rows[$key][$g]['qty_kg'];
        $grand[$g]['rp'] += $rows[$key][$g]['rp'];
    }
}

/*
 * KOREKSI INVOICE
 * ------------------------------------------------------------
 * Source of truth: invoice_correction.
 *
 * Rule:
 * - correction_amount sudah signed NEGATIF;
 * - Qty dan Qty KG selalu 0 karena koreksi adalah mutasi nilai;
 * - PP/KERTAS/PE/PE WARNA masuk ke kolom utama masing-masing;
 * - kategori detail (HD, TALI, BAHAN, TERPAL, BOX, SEDOTAN, ONGKOS, dll)
 *   masuk ke LAIN LAIN, mengikuti rule existing Register Penjualan Global;
 * - invoice_no / shipping_no memakai referensi koreksi bila diisi;
 * - customer_name diambil dari m_customer;
 * - hanya status Active dan correction_date dalam periode filter.
 */
$sqlCorrection = "
    SELECT
        ic.correction_id,
        ic.correction_no,
        ic.correction_date,
        ic.customer_id,
        COALESCE(mc.customer, ic.customer_id) AS customer_name,
        COALESCE(ic.invoice_no,'') AS invoice_no,
        COALESCE(ic.shipping_no,'') AS shipping_no,
        UPPER(TRIM(COALESCE(ic.category,''))) AS category,
        COALESCE(ic.correction_amount,0) AS correction_amount
    FROM invoice_correction ic
    LEFT JOIN m_customer mc
        ON mc.customer_id COLLATE utf8mb4_general_ci
         = ic.customer_id COLLATE utf8mb4_general_ci
    WHERE ic.correction_date BETWEEN ? AND ?
      AND LOWER(COALESCE(ic.status,'Active'))='active'
";

if ($sort === 'invoice_no') {
    $sqlCorrection .= " ORDER BY ic.invoice_no " . $orderDirection . ", ic.correction_date ASC, ic.correction_id ASC ";
} else {
    $sqlCorrection .= " ORDER BY ic.shipping_no " . $orderDirection . ", ic.correction_date ASC, ic.correction_id ASC ";
}

$stmtCorrection = mysqli_prepare($conn, $sqlCorrection);
if(!$stmtCorrection){
    die('SQL Koreksi Invoice Register Penjualan Global Error: '.h(mysqli_error($conn)));
}
mysqli_stmt_bind_param($stmtCorrection,'ss',$startDate,$endDate);
mysqli_stmt_execute($stmtCorrection);
$resCorrection = mysqli_stmt_get_result($stmtCorrection);

while($corr = mysqli_fetch_assoc($resCorrection)){
    $rawCat = strtoupper(trim((string)($corr['category'] ?? '')));

    if(in_array($rawCat, ['PP','KERTAS','PE','PE WARNA'], true)){
        $g = $rawCat;
    } else {
        $g = 'LAIN LAIN';
    }

    $amount = (float)($corr['correction_amount'] ?? 0);

    /*
     * Key khusus supaya tidak bertabrakan dengan invoice/shipping normal
     * atau koreksi lain dengan referensi yang sama/kosong.
     */
    $key = 'CORRECTION|' . (int)$corr['correction_id'];

    $rows[$key] = [
        'shipping_no' => (string)($corr['shipping_no'] ?? ''),
        'invoice_no' => (string)($corr['invoice_no'] ?? ''),
        'customer_name' => (string)($corr['customer_name'] ?? ''),
        'total' => $amount,
        'penjualan' => $amount,
        'PP' => emptyCatR(),
        'KERTAS' => emptyCatR(),
        'PE' => emptyCatR(),
        'PE WARNA' => emptyCatR(),
        'LAIN LAIN' => emptyCatR()
    ];

    $rows[$key][$g]['rp'] = $amount;

    $grand['total'] += $amount;
    $grand['penjualan'] += $amount;
    $grand[$g]['rp'] += $amount;
}

mysqli_stmt_close($stmtCorrection);
$cats=['PP','KERTAS','PE','PE WARNA','LAIN LAIN'];
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<style>
.rpg-wrap *{box-sizing:border-box;font-family:'Segoe UI',Tahoma,Arial,sans-serif}
.rpg-wrap{padding:12px;background:#f0f2f5;color:#212529;font-size:11px}
.rpg-head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px;padding:11px 15px;border-radius:5px;color:#fff;background:linear-gradient(135deg,#1e3c72,#2a5298)}
.rpg-head h5{margin:0;font-size:15px}
.filter-card{margin-bottom:10px;padding:10px;border:1px solid #dee2e6;border-radius:5px;background:#fff}
.filter-grid{display:grid;grid-template-columns:1fr 1fr auto;gap:8px;align-items:end}
.ff label{display:block;margin-bottom:3px;color:#0d6efd;font-size:10px;font-weight:700;text-transform:uppercase}
.ff input{width:100%;padding:6px 8px;border:1px solid #ced4da;border-radius:3px;font-size:11px}
.btn-vs{display:inline-flex;align-items:center;justify-content:center;min-height:30px;padding:6px 12px;border:0;border-radius:3px;color:#fff;font-size:11px;font-weight:bold;text-decoration:none;cursor:pointer}
.btn-dark{background:#212529}.btn-secondary{background:#6c757d}.btn-success{background:#198754}
.table-wrap{max-height:610px;overflow:auto;border:1px solid #bac7d5;background:#fff}
.report-table{width:100%;min-width:1850px;border-collapse:collapse;font-size:9px}
.report-table th{position:sticky;z-index:3;padding:5px 3px;border:1px solid #9faebd;background:#e9ecef;color:#253c5c;text-align:center;white-space:nowrap}
.report-table thead tr:first-child th{top:0}
.report-table thead tr:nth-child(2) th{top:27px}
.report-table td{padding:4px 3px;border:1px solid #d3d3d3;white-space:nowrap}
.report-table tbody tr:hover td{background:#e8f2fe}
.report-table tfoot td{position:sticky;bottom:0;z-index:2;padding:5px 3px;border:1px solid #9faebd;background:#f2f2f2;font-weight:bold}
.money-cell,.qty-cell{text-align:right;font-variant-numeric:tabular-nums}
.text-center{text-align:center}.customer-cell{max-width:230px;overflow:hidden;text-overflow:ellipsis}
.sort-link{display:inline-flex;align-items:center;gap:4px;color:#253c5c;text-decoration:none;font-weight:700}
.sort-link:hover{color:#0d6efd;text-decoration:none}
.sort-icon{font-size:9px;line-height:1}
@media(max-width:800px){.filter-grid{grid-template-columns:1fr}.rpg-head{align-items:flex-start;flex-direction:column}}
</style>
<div class="rpg-wrap">
    <div class="rpg-head">
        <h5>Register Penjualan Global</h5>
        <a class="btn-vs btn-success"
           href="modul/transaksi/cetak_register_penjualan_global.php?start_date=<?=urlencode(fmtDateR($startDate))?>&end_date=<?=urlencode(fmtDateR($endDate))?>&sort=<?=urlencode($sort)?>&dir=<?=urlencode($dir)?>"
           target="_blank">Cetak Register</a>
    </div>

    <div class="filter-card">
        <form method="GET" action="index.php">
            <input type="hidden" name="page" value="register_penjualan_global">
            <input type="hidden" name="sort" value="<?=h($sort)?>">
            <input type="hidden" name="dir" value="<?=h($dir)?>">
            <div class="filter-grid">
                <div class="ff">
                    <label>Start Date</label>
                    <input type="text" name="start_date" class="date-picker" value="<?=h(fmtDateR($startDate))?>" autocomplete="off">
                </div>
                <div class="ff">
                    <label>End Date</label>
                    <input type="text" name="end_date" class="date-picker" value="<?=h(fmtDateR($endDate))?>" autocomplete="off">
                </div>
                <div style="display:flex;gap:6px">
                    <button type="submit" class="btn-vs btn-dark">Search</button>
                    <a href="index.php?page=register_penjualan_global" class="btn-vs btn-secondary">Reset</a>
                </div>
            </div>
        </form>
    </div>

    <div class="table-wrap">
        <table class="report-table">
            <thead>
                <tr>
                    <th rowspan="2">
                        <a class="sort-link" href="<?=h(sortUrlR('shipping_no',$sort,$dir,$startDate,$endDate))?>" title="Urutkan Shipping No.">
                            SHIPPING NO. <span class="sort-icon"><?=h(sortIconR('shipping_no',$sort,$dir))?></span>
                        </a>
                    </th>
                    <th rowspan="2">
                        <a class="sort-link" href="<?=h(sortUrlR('invoice_no',$sort,$dir,$startDate,$endDate))?>" title="Urutkan Invoice No.">
                            INVOICE NO. <span class="sort-icon"><?=h(sortIconR('invoice_no',$sort,$dir))?></span>
                        </a>
                    </th>
                    <th rowspan="2">NAMA CUST.</th>
                    <th rowspan="2">TOTAL</th>
                    <th rowspan="2">PENJUALAN</th>
                    <?php foreach($cats as $cat): ?>
                        <th colspan="3"><?=h($cat)?></th>
                    <?php endforeach; ?>
                </tr>
                <tr>
                    <?php foreach($cats as $cat): ?>
                        <th>Qty</th><th>Qty KG</th><th>Rp</th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php if(empty($rows)): ?>
                <tr><td colspan="20" class="text-center" style="padding:18px;color:#777">Tidak ada data invoice pada periode ini.</td></tr>
            <?php else: foreach($rows as $row): ?>
                <tr>
                    <td><?=h(fmtShippingNoR($row['shipping_no']))?></td>
                    <td><?=h($row['invoice_no'])?></td>
                    <td class="customer-cell" title="<?=h($row['customer_name'])?>"><?=h($row['customer_name'])?></td>
                    <td class="money-cell"><?=h(fmtMoneyR($row['total']))?></td>
                    <td class="money-cell"><?=h(fmtMoneyR($row['penjualan']))?></td>
                    <?php foreach($cats as $cat): ?>
                        <td class="qty-cell"><?=h(fmtQtyR($row[$cat]['qty']))?></td>
                        <td class="qty-cell"><?=h(fmtQtyR($row[$cat]['qty_kg']))?></td>
                        <td class="money-cell"><?=h(fmtMoneyR($row[$cat]['rp']))?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="3" style="text-align:right">TOTAL</td>
                    <td class="money-cell"><?=h(fmtMoneyR($grand['total']))?></td>
                    <td class="money-cell"><?=h(fmtMoneyR($grand['penjualan']))?></td>
                    <?php foreach($cats as $cat): ?>
                        <td class="qty-cell"><?=h(fmtQtyR($grand[$cat]['qty']))?></td>
                        <td class="qty-cell"><?=h(fmtQtyR($grand[$cat]['qty_kg']))?></td>
                        <td class="money-cell"><?=h(fmtMoneyR($grand[$cat]['rp']))?></td>
                    <?php endforeach; ?>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
<script>
if(typeof flatpickr!=='undefined'){
    flatpickr('.date-picker',{dateFormat:'d-M-Y',allowInput:true,disableMobile:true});
}
</script>