<?php
// modul/transaksi/register_penjualan_dinamis.php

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
 * register penjualan dinamis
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
    $t=strtotime($d);
    return $t?date('d-M-Y',$t):'';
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

function classifyCategoryDinamisR($inventoryName){
    $n=strtoupper(trim((string)$inventoryName));
    if($n==='') return 'LAIN LAIN';

    /*
     * KHUSUS BAHAN
     * Disamakan dengan Register Global Detail / Register Perincian.
     *
     * Contoh:
     * LLDPE RESIN TITANVENE LL0209 SC
     */
    if(
        strpos($n,'RESIN')!==false ||
        strpos($n,'LLDPE')!==false
    ){
        return 'BAHAN';
    }

    // ============================
    // RULE EXISTING DI BAWAH INI
    // JANGAN DIUBAH
    // ============================

    // SEDOTAN diprioritaskan agar "SEDOTAN BAHAN" tetap masuk SEDOTAN.
    if(strpos($n,'SEDOTAN')!==false) return 'SEDOTAN';

    if(
        preg_match('/(^|[^A-Z])PE([^A-Z]|$)/',$n) &&
        strpos($n,'WARNA')!==false
    ) return 'PE WARNA';

    if(strpos($n,'KERTAS')!==false) return 'KERTAS';

    if(
        preg_match('/(^|[^A-Z])PP([^A-Z]|$)/',$n) &&
        strpos($n,'SABLON')!==false
    ) return 'PP SABLON';

    if(preg_match('/(^|[^A-Z])PP([^A-Z]|$)/',$n)) return 'PP';

    if(
        preg_match('/(^|[^A-Z])HD([^A-Z]|$)/',$n) &&
        strpos($n,'WARNA')!==false
    ) return 'HD WARNA';

    if(
        preg_match('/(^|[^A-Z])HD([^A-Z]|$)/',$n) &&
        strpos($n,'KRESEK')!==false
    ) return 'HD KRESEK';

    if(
        preg_match('/(^|[^A-Z])HD([^A-Z]|$)/',$n) &&
        strpos($n,'SABLON')!==false
    ) return 'HD SABLON';

    if(
        strpos($n,'TALI')!==false &&
        preg_match('/(^|[^A-Z])KG([^A-Z]|$)/',$n)
    ) return 'TALI KG';

    if(
        strpos($n,'TALI')!==false &&
        strpos($n,'LOS')!==false
    ) return 'TALI LOS';

    // Rule BAHAN existing tetap dipertahankan
    if(
        preg_match('/(^|[^A-Z])BAHAN([^A-Z]|$)/',$n)
    ) return 'BAHAN';

    if(strpos($n,'TERPAL')!==false) return 'TERPAL';

    if(
        preg_match('/(^|[^A-Z])BOX([^A-Z]|$)/',$n)
    ) return 'BOX';

    if(
        preg_match('/(^|[^A-Z])HD([^A-Z]|$)/',$n)
    ) return 'HD';

    if(
        preg_match('/(^|[^A-Z])PE([^A-Z]|$)/',$n)
    ) return 'PE';

    return 'LAIN LAIN DETAIL';
}
function emptyCatR(){ return ['qty'=>0.0,'qty_kg'=>0.0,'rp'=>0.0]; }

/*
|--------------------------------------------------------------------------
| KATEGORI TERSEDIA
|--------------------------------------------------------------------------
*/
$allCats = [
    'PP','KERTAS','PE','PE WARNA','LAIN LAIN',
    'HD','HD WARNA','HD KRESEK','HD SABLON','PP SABLON',
    'TALI KG','TALI LOS','BAHAN','TERPAL','BOX','SEDOTAN'
];

// Default awal mengikuti Register Penjualan Global existing.
$defaultCats = ['PP','KERTAS','PE','PE WARNA','LAIN LAIN'];

/*
 * LAIN LAIN pada Register Penjualan Dinamis harus sama maknanya dengan
 * LAIN LAIN pada Register Penjualan Global:
 * yaitu ringkasan seluruh isi Register Penjualan Global Detail.
 *
 * LAIN LAIN DETAIL adalah kategori internal untuk ONGKOS, PELET, dll.
 * Tidak ditampilkan sebagai checkbox terpisah.
 */
$detailCatsForLainLain = [
    'HD','HD WARNA','HD KRESEK','HD SABLON','PP SABLON',
    'TALI KG','TALI LOS','BAHAN','TERPAL','BOX','SEDOTAN',
    'LAIN LAIN DETAIL'
];

$allocationCats = array_values(array_unique(array_merge(
    $allCats,
    ['LAIN LAIN DETAIL']
)));

/*
|--------------------------------------------------------------------------
| FILTER
|--------------------------------------------------------------------------
*/
$today=date('Y-m-d');
$startDate=parseDateR($_GET['start_date']??'',date('Y-m-01'));
$endDate=parseDateR($_GET['end_date']??'',$today);
if(strtotime($startDate)>strtotime($endDate)) [$startDate,$endDate]=[$endDate,$startDate];

$kategoriSubmitted = isset($_GET['kategori_submitted']);
$postedCats = $_GET['kategori'] ?? null;

if (!$kategoriSubmitted && $postedCats === null) {
    $selectedCats = $defaultCats;
} else {
    $selectedCats = is_array($postedCats) ? $postedCats : [];
    $selectedCats = array_values(array_unique(array_filter(array_map('trim',$selectedCats), function($cat) use ($allCats){
        return in_array($cat,$allCats,true);
    })));
}

/*
|--------------------------------------------------------------------------
| SORTING
|--------------------------------------------------------------------------
*/
$sort = strtolower(trim((string)($_GET['sort'] ?? 'shipping_no')));
$dir  = strtolower(trim((string)($_GET['dir'] ?? 'asc')));

$allowedSort = ['shipping_no','invoice_no'];
$allowedDir  = ['asc','desc'];

if(!in_array($sort,$allowedSort,true)) $sort='shipping_no';
if(!in_array($dir,$allowedDir,true)) $dir='asc';

$orderColumn = $sort === 'invoice_no' ? 'di.invoice_no' : 'di.shipping_no';
$orderDirection = strtoupper($dir);

function sortUrlDinamis($column,$currentSort,$currentDir,$startDate,$endDate,$selectedCats){
    $nextDir = ($currentSort === $column && $currentDir === 'asc') ? 'desc' : 'asc';
    return 'index.php?' . http_build_query([
        'page'=>'register_penjualan_dinamis',
        'start_date'=>fmtDateR($startDate),
        'end_date'=>fmtDateR($endDate),
        'sort'=>$column,
        'dir'=>$nextDir,
        'kategori_submitted'=>1,
        'kategori'=>$selectedCats,
    ]);
}

function sortIconR($column,$currentSort,$currentDir){
    if($currentSort!==$column) return '↕';
    return $currentDir==='asc'?'▲':'▼';
}

/*
|--------------------------------------------------------------------------
| DATA PENJUALAN
|--------------------------------------------------------------------------
| Rule kategori menggabungkan rule Register Penjualan Global dan
| Register Penjualan Global Detail.
|--------------------------------------------------------------------------
*/
/*
|--------------------------------------------------------------------------
| DATA PENJUALAN BERBASIS INVOICE
|--------------------------------------------------------------------------
| TOTAL       = det_invoice.total
| PENJUALAN   = det_invoice.subtotal
| Qty/Qty KG  = det_shipping
| Rp kategori = alokasi dari det_invoice.subtotal
|
| Penting untuk register dinamis:
| alokasi dilakukan ke SELURUH kategori dalam shipping terlebih dahulu.
| Checkbox user hanya mengatur kategori yang ditampilkan, bukan dasar
| pembagian nilai invoice.
|--------------------------------------------------------------------------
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
            THEN COALESCE(qic.qty_invoice,ds.qty_shipping,0)

        WHEN UPPER(TRIM(COALESCE(ds.uom_pack_shipping,'')))='KG'
            THEN COALESCE(ds.qty_pack_shipping,0)

        WHEN UPPER(TRIM(COALESCE(ds.uom_detail_shipping,'')))='KG'
            THEN COALESCE(ds.qty_detail_shipping,0)

        ELSE 0
    END AS category_qty_kg,

    CASE
        WHEN COALESCE(ds.subtotal,0)<>0
            THEN ABS(COALESCE(ds.subtotal,0))

        /*
         * Tambahan untuk item tanpa Qty seperti ONGKOS.
         * Tetap punya basis alokasi dari price_unit / price.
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
/* Koreksi Qty KG invoice: per invoice dan per detail shipping. */
LEFT JOIN invoice_qty_current qic
    ON qic.invoice_no=di.invoice_no
   AND qic.shipping_detail_id=ds.id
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

  /*
   * CP-MCP adalah transaksi khusus return dan sudah dilaporkan
   * di Register Penjualan Global Return.
   */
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
if(!$stmt) die('SQL Cetak Register Penjualan Dinamis Error: '.h(mysqli_error($conn)));
mysqli_stmt_bind_param($stmt, 'ssss', $startDate, $endDate, $startDate, $endDate);
mysqli_stmt_execute($stmt);
$res=mysqli_stmt_get_result($stmt);

/*
|--------------------------------------------------------------------------
| BUILD DATA DINAMIS
|--------------------------------------------------------------------------
*/
$rows=[];
$grand=['total'=>0.0,'penjualan'=>0.0];
foreach($selectedCats as $cat) $grand[$cat]=emptyCatR();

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

    $shippingGroups[$key]['items'][]=[
        'category'=>(in_array(strtoupper(trim((string)($item['manual_category'] ?? ''))),['PP','KERTAS','PE','PE WARNA','HD','HD WARNA','HD KRESEK','HD SABLON','PP SABLON','TALI KG','TALI LOS','BAHAN','TERPAL','BOX','SEDOTAN','LAIN-LAIN'],true) ? (strtoupper(trim((string)($item['manual_category'] ?? ''))) === 'LAIN-LAIN' ? 'LAIN LAIN DETAIL' : strtoupper(trim((string)($item['manual_category'] ?? '')))) : classifyCategoryDinamisR($item['inventory_name'])),
        'qty'=>(float)$item['category_qty'],
        'qty_kg'=>(float)$item['category_qty_kg'],
        'basis'=>(float)$item['allocation_basis']
    ];
}

mysqli_stmt_close($stmt);

/*
 * Alokasi subtotal invoice dilakukan ke seluruh kategori terlebih dahulu.
 */
foreach($shippingGroups as $key=>$ship){
    $allCategoryData=[];

    foreach($allocationCats as $cat){
        $allCategoryData[$cat]=emptyCatR();
    }

    $basisByCat=[];
    $totalBasis=0.0;

    foreach($ship['items'] as $it){
        $g=$it['category'];
        if(!isset($allCategoryData[$g])) $g='LAIN LAIN DETAIL';

        $allCategoryData[$g]['qty'] += $it['qty'];
        $allCategoryData[$g]['qty_kg'] += $it['qty_kg'];

        if(!isset($basisByCat[$g])) $basisByCat[$g]=0.0;
        $basisByCat[$g] += abs($it['basis']);
        $totalBasis += abs($it['basis']);
    }

    $catsInShipping=array_keys($basisByCat);

    if(count($catsInShipping)===1){
        $allCategoryData[$catsInShipping[0]]['rp'] += $ship['penjualan'];

    }elseif($totalBasis>0){
        $allocated=0.0;
        $last=count($catsInShipping)-1;

        foreach($catsInShipping as $i=>$g){
            if($i===$last){
                $amount=$ship['penjualan']-$allocated;
            }else{
                $amount=$ship['penjualan']*($basisByCat[$g]/$totalBasis);
                $allocated += $amount;
            }

            $allCategoryData[$g]['rp'] += $amount;
        }

    }elseif(!empty($catsInShipping)){
        // Safety fallback bila seluruh basis harga kosong/0.
        $allCategoryData[$catsInShipping[0]]['rp'] += $ship['penjualan'];
    }

    /*
     * Sinkronisasi LAIN LAIN dengan Register Penjualan Global:
     * LAIN LAIN = jumlah seluruh kategori Register Penjualan Global Detail.
     *
     * Kategori detail individual tetap tersedia untuk checkbox dinamis.
     * Ini hanya membuat checkbox LAIN LAIN menjadi kolom ringkasan.
     */
    $allCategoryData['LAIN LAIN'] = emptyCatR();

    foreach($detailCatsForLainLain as $detailCat){
        if(!isset($allCategoryData[$detailCat])) continue;

        $allCategoryData['LAIN LAIN']['qty'] += $allCategoryData[$detailCat]['qty'];
        $allCategoryData['LAIN LAIN']['qty_kg'] += $allCategoryData[$detailCat]['qty_kg'];
        $allCategoryData['LAIN LAIN']['rp'] += $allCategoryData[$detailCat]['rp'];
    }

    /*
     * Tampilkan invoice/shipping bila minimal satu kategori yang dipilih
     * memang ada pada shipping tersebut.
     */
    $hasSelectedData=false;

    foreach($selectedCats as $cat){
        if(
            abs((float)$allCategoryData[$cat]['qty'])>0.000001 ||
            abs((float)$allCategoryData[$cat]['qty_kg'])>0.000001 ||
            abs((float)$allCategoryData[$cat]['rp'])>0.000001
        ){
            $hasSelectedData=true;
            break;
        }
    }

    if(!$hasSelectedData){
        continue;
    }

    $rows[$key]=[
        'shipping_no'=>$ship['shipping_no'],
        'invoice_no'=>$ship['invoice_no'],
        'customer_name'=>$ship['customer_name'],
        'total'=>$ship['total'],
        'penjualan'=>$ship['penjualan'],
    ];

    foreach($selectedCats as $cat){
        $rows[$key][$cat]=$allCategoryData[$cat];
    }

    $grand['total'] += $ship['total'];
    $grand['penjualan'] += $ship['penjualan'];

    foreach($selectedCats as $cat){
        $grand[$cat]['qty'] += $rows[$key][$cat]['qty'];
        $grand[$cat]['qty_kg'] += $rows[$key][$cat]['qty_kg'];
        $grand[$cat]['rp'] += $rows[$key][$cat]['rp'];
    }
}

/*
 * KOREKSI INVOICE
 * --------------------------------------------------------------------------
 * Source of truth: invoice_correction.
 *
 * Rule mengikuti Register Penjualan Dinamis existing:
 * - correction_amount sudah signed NEGATIF;
 * - Qty dan Qty KG selalu 0 karena koreksi adalah mutasi nilai;
 * - kategori utama PP/KERTAS/PE/PE WARNA masuk langsung ke kategorinya;
 * - kategori detail HD/.../SEDOTAN tetap masuk kategori detail masing-masing;
 * - kategori detail juga ikut membentuk LAIN LAIN sebagai ringkasan,
 *   sama seperti rule existing Register Penjualan Global;
 * - ONGKOS diperlakukan sebagai LAIN LAIN DETAIL;
 * - baris hanya tampil bila kategori koreksi relevan dengan checkbox yang dipilih;
 * - TOTAL/PENJUALAN dihitung satu kali per koreksi, walaupun detail + LAIN LAIN
 *   sama-sama sedang dipilih.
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

$stmtCorrection = mysqli_prepare($conn,$sqlCorrection);
if(!$stmtCorrection){
    die('SQL Koreksi Invoice Register Penjualan Dinamis Error: '.h(mysqli_error($conn)));
}
mysqli_stmt_bind_param($stmtCorrection,'ss',$startDate,$endDate);
mysqli_stmt_execute($stmtCorrection);
$resCorrection = mysqli_stmt_get_result($stmtCorrection);

while($corr=mysqli_fetch_assoc($resCorrection)){
    $rawCat = strtoupper(trim((string)($corr['category'] ?? '')));

    /*
     * Mapping kategori koreksi ke kategori internal Dinamis.
     */
    if($rawCat === 'ONGKOS'){
        $corrCat = 'LAIN LAIN DETAIL';
    } elseif(in_array($rawCat, $allocationCats, true)) {
        $corrCat = $rawCat;
    } else {
        $corrCat = 'LAIN LAIN DETAIL';
    }

    $amount = (float)($corr['correction_amount'] ?? 0);

    /*
     * Bentuk data seluruh kategori dahulu, sama seperti invoice normal.
     */
    $allCategoryData = [];
    foreach($allocationCats as $cat){
        $allCategoryData[$cat] = emptyCatR();
    }

    if(!isset($allCategoryData[$corrCat])){
        $corrCat = 'LAIN LAIN DETAIL';
    }

    $allCategoryData[$corrCat]['rp'] = $amount;

    /*
     * LAIN LAIN adalah ringkasan seluruh kategori detail.
     * Jadi koreksi HD/BAHAN/TALI/ONGKOS/dll otomatis ikut LAIN LAIN.
     */
    $allCategoryData['LAIN LAIN'] = emptyCatR();
    foreach($detailCatsForLainLain as $detailCat){
        if(!isset($allCategoryData[$detailCat])) continue;

        $allCategoryData['LAIN LAIN']['qty'] += $allCategoryData[$detailCat]['qty'];
        $allCategoryData['LAIN LAIN']['qty_kg'] += $allCategoryData[$detailCat]['qty_kg'];
        $allCategoryData['LAIN LAIN']['rp'] += $allCategoryData[$detailCat]['rp'];
    }

    /*
     * Hormati checkbox user: jangan tampilkan koreksi bila tidak ada kategori
     * yang dipilih yang relevan dengan koreksi tersebut.
     */
    $hasSelectedData = false;
    foreach($selectedCats as $cat){
        if(
            abs((float)($allCategoryData[$cat]['qty'] ?? 0)) > 0.000001 ||
            abs((float)($allCategoryData[$cat]['qty_kg'] ?? 0)) > 0.000001 ||
            abs((float)($allCategoryData[$cat]['rp'] ?? 0)) > 0.000001
        ){
            $hasSelectedData = true;
            break;
        }
    }

    if(!$hasSelectedData){
        continue;
    }

    $key = 'CORRECTION|' . (int)$corr['correction_id'];

    $rows[$key] = [
        'shipping_no' => (string)($corr['shipping_no'] ?? ''),
        'invoice_no' => (string)($corr['invoice_no'] ?? ''),
        'customer_name' => (string)($corr['customer_name'] ?? ''),
        'total' => $amount,
        'penjualan' => $amount,
    ];

    foreach($selectedCats as $cat){
        $rows[$key][$cat] = $allCategoryData[$cat];
    }

    /*
     * Grand TOTAL/PENJUALAN hanya sekali per koreksi.
     * Grand kategori mengikuti setiap kolom yang memang sedang ditampilkan.
     */
    $grand['total'] += $amount;
    $grand['penjualan'] += $amount;

    foreach($selectedCats as $cat){
        $grand[$cat]['qty'] += $rows[$key][$cat]['qty'];
        $grand[$cat]['qty_kg'] += $rows[$key][$cat]['qty_kg'];
        $grand[$cat]['rp'] += $rows[$key][$cat]['rp'];
    }
}

mysqli_stmt_close($stmtCorrection);

$totalColumns = 5 + (count($selectedCats) * 3);
$minWidth = max(900, 500 + (count($selectedCats) * 270));
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>

<style>
.rpd-wrap *{box-sizing:border-box;font-family:'Segoe UI',Tahoma,Arial,sans-serif}
.rpd-wrap{padding:12px;background:#f0f2f5;color:#212529;font-size:11px}
.rpd-head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px;padding:11px 15px;border-radius:5px;color:#fff;background:linear-gradient(135deg,#1e3c72,#2a5298)}
.rpd-head h5{margin:0;font-size:15px}
.filter-card{margin-bottom:10px;padding:10px;border:1px solid #dee2e6;border-radius:5px;background:#fff}
.filter-grid{display:grid;grid-template-columns:180px 180px 1fr auto;gap:8px;align-items:end}
.ff label,.category-label{display:block;margin-bottom:3px;color:#0d6efd;font-size:10px;font-weight:700;text-transform:uppercase}
.ff input{width:100%;padding:6px 8px;border:1px solid #ced4da;border-radius:3px;font-size:11px}
.category-box{border:1px solid #ced4da;border-radius:4px;background:#fff;padding:7px 8px}
.category-actions{display:flex;gap:5px;margin-bottom:6px}
.category-grid{display:flex;flex-wrap:wrap;gap:5px 12px;align-items:center}
.category-item{display:inline-flex;align-items:center;gap:4px;white-space:nowrap;font-size:10.5px;color:#333}
.category-item input{margin:0;width:14px;height:14px}
.btn-vs{display:inline-flex;align-items:center;justify-content:center;min-height:30px;padding:6px 12px;border:0;border-radius:3px;color:#fff;font-size:11px;font-weight:bold;text-decoration:none;cursor:pointer}
.btn-mini{min-height:23px;padding:3px 7px;font-size:9px}
.btn-dark{background:#212529}.btn-secondary{background:#6c757d}.btn-primary{background:#0d6efd}
.table-wrap{max-height:610px;overflow:auto;border:1px solid #bac7d5;background:#fff}
.report-table{width:100%;min-width:<?= (int)$minWidth ?>px;border-collapse:collapse;font-size:9px}
.report-table th{position:sticky;z-index:3;padding:5px 3px;border:1px solid #9faebd;background:#e9ecef;color:#253c5c;text-align:center;white-space:nowrap}
.report-table thead tr:first-child th{top:0}
.report-table thead tr:nth-child(2) th{top:27px}
.report-table td{padding:4px 3px;border:1px solid #d3d3d3;white-space:nowrap}
.report-table tbody tr:hover td{background:#e8f2fe}
.report-table tfoot td{position:sticky;bottom:0;z-index:2;padding:5px 3px;border:1px solid #9faebd;background:#f2f2f2;font-weight:bold}
.money-cell,.qty-cell{text-align:right;font-variant-numeric:tabular-nums}
.text-center{text-align:center}.customer-cell{max-width:230px;overflow:hidden;text-overflow:ellipsis}
.sort-link{display:inline-flex;align-items:center;gap:4px;color:#253c5c;text-decoration:none;font-weight:700}
.sort-link:hover{color:#0d6efd;text-decoration:none}.sort-icon{font-size:9px;line-height:1}
.info-box{padding:8px 10px;margin-bottom:10px;border:1px solid #b6d4fe;background:#e7f1ff;color:#084298;border-radius:4px;font-size:10.5px}
@media(max-width:1100px){.filter-grid{grid-template-columns:1fr 1fr}.category-field,.filter-actions{grid-column:1/-1}}
@media(max-width:700px){.filter-grid{grid-template-columns:1fr}.category-field,.filter-actions{grid-column:auto}.rpd-head{align-items:flex-start;flex-direction:column}}
</style>

<?php
$printQuery = http_build_query([
    'start_date' => fmtDateR($startDate),
    'end_date' => fmtDateR($endDate),
    'sort' => $sort,
    'dir' => $dir,
    'kategori_submitted' => 1,
    'kategori' => $selectedCats
]);
?>

<div class="rpd-head">
    <h5>Register Penjualan Dinamis</h5>

    <a class="btn-vs btn-primary"
       href="modul/transaksi/cetak_register_penjualan_dinamis.php?<?=h($printQuery)?>"
       target="_blank">
        Cetak Register
    </a>
</div>

    <div class="filter-card">
        <form method="GET" action="index.php" id="formRegisterDinamis">
            <input type="hidden" name="page" value="register_penjualan_dinamis">
            <input type="hidden" name="sort" value="<?=h($sort)?>">
            <input type="hidden" name="dir" value="<?=h($dir)?>">
            <input type="hidden" name="kategori_submitted" value="1">

            <div class="filter-grid">
                <div class="ff">
                    <label>Start Date</label>
                    <input type="text" name="start_date" class="date-picker" value="<?=h(fmtDateR($startDate))?>" autocomplete="off">
                </div>

                <div class="ff">
                    <label>End Date</label>
                    <input type="text" name="end_date" class="date-picker" value="<?=h(fmtDateR($endDate))?>" autocomplete="off">
                </div>

                <div class="category-field">
                    <span class="category-label">Kategori Yang Ditampilkan</span>
                    <div class="category-box">
                        <div class="category-actions">
                            <button type="button" class="btn-vs btn-mini btn-primary" id="checkAllCat">Pilih Semua</button>
                            <button type="button" class="btn-vs btn-mini btn-secondary" id="clearAllCat">Kosongkan</button>
                        </div>
                        <div class="category-grid">
                            <?php foreach($allCats as $cat): ?>
                                <label class="category-item">
                                    <input type="checkbox" name="kategori[]" value="<?=h($cat)?>" <?=in_array($cat,$selectedCats,true)?'checked':''?>>
                                    <span><?=h($cat)?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="filter-actions" style="display:flex;gap:6px">
                    <button type="submit" class="btn-vs btn-dark">Search</button>
                    <a href="index.php?page=register_penjualan_dinamis" class="btn-vs btn-secondary">Reset</a>
                </div>
            </div>
        </form>
    </div>

    <?php if(empty($selectedCats)): ?>
        <div class="info-box">Pilih minimal satu kategori untuk menampilkan register.</div>
    <?php endif; ?>

    <div class="table-wrap">
        <table class="report-table">
            <thead>
                <tr>
                    <th rowspan="2">
                        <a class="sort-link" href="<?=h(sortUrlDinamis('shipping_no',$sort,$dir,$startDate,$endDate,$selectedCats))?>" title="Urutkan Shipping No.">
                            SHIPPING NO. <span class="sort-icon"><?=h(sortIconR('shipping_no',$sort,$dir))?></span>
                        </a>
                    </th>
                    <th rowspan="2">
                        <a class="sort-link" href="<?=h(sortUrlDinamis('invoice_no',$sort,$dir,$startDate,$endDate,$selectedCats))?>" title="Urutkan Invoice No.">
                            INVOICE NO. <span class="sort-icon"><?=h(sortIconR('invoice_no',$sort,$dir))?></span>
                        </a>
                    </th>
                    <th rowspan="2">NAMA CUST.</th>
                    <th rowspan="2">TOTAL</th>
                    <th rowspan="2">PENJUALAN</th>

                    <?php foreach($selectedCats as $cat): ?>
                        <th colspan="3"><?=h($cat)?></th>
                    <?php endforeach; ?>
                </tr>
                <tr>
                    <?php foreach($selectedCats as $cat): ?>
                        <th>Qty</th><th>Qty KG</th><th>Rp</th>
                    <?php endforeach; ?>
                </tr>
            </thead>

            <tbody>
            <?php if(empty($selectedCats)): ?>
                <tr><td colspan="5" class="text-center" style="padding:18px;color:#777">Belum ada kategori yang dipilih.</td></tr>
            <?php elseif(empty($rows)): ?>
                <tr><td colspan="<?=h($totalColumns)?>" class="text-center" style="padding:18px;color:#777">Tidak ada data pada periode dan kategori yang dipilih.</td></tr>
            <?php else: foreach($rows as $row): ?>
                <tr>
                    <td><?=h(fmtShippingNoR($row['shipping_no']))?></td>
                    <td><?=h($row['invoice_no'])?></td>
                    <td class="customer-cell" title="<?=h($row['customer_name'])?>"><?=h($row['customer_name'])?></td>
                    <td class="money-cell"><?=h(fmtMoneyR($row['total']))?></td>
                    <td class="money-cell"><?=h(fmtMoneyR($row['penjualan']))?></td>

                    <?php foreach($selectedCats as $cat): ?>
                        <td class="qty-cell"><?=h(fmtQtyR($row[$cat]['qty']))?></td>
                        <td class="qty-cell"><?=h(fmtQtyR($row[$cat]['qty_kg']))?></td>
                        <td class="money-cell"><?=h(fmtMoneyR($row[$cat]['rp']))?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>

            <?php if(!empty($selectedCats)): ?>
            <tfoot>
                <tr>
                    <td colspan="3" style="text-align:right">TOTAL</td>
                    <td class="money-cell"><?=h(fmtMoneyR($grand['total']))?></td>
                    <td class="money-cell"><?=h(fmtMoneyR($grand['penjualan']))?></td>

                    <?php foreach($selectedCats as $cat): ?>
                        <td class="qty-cell"><?=h(fmtQtyR($grand[$cat]['qty']))?></td>
                        <td class="qty-cell"><?=h(fmtQtyR($grand[$cat]['qty_kg']))?></td>
                        <td class="money-cell"><?=h(fmtMoneyR($grand[$cat]['rp']))?></td>
                    <?php endforeach; ?>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>

<script>
if(typeof flatpickr!=='undefined'){
    flatpickr('.date-picker',{dateFormat:'d-M-Y',allowInput:true,disableMobile:true});
}

document.getElementById('checkAllCat')?.addEventListener('click',function(){
    document.querySelectorAll('input[name="kategori[]"]').forEach(function(cb){ cb.checked=true; });
});

document.getElementById('clearAllCat')?.addEventListener('click',function(){
    document.querySelectorAll('input[name="kategori[]"]').forEach(function(cb){ cb.checked=false; });
});

document.getElementById('formRegisterDinamis')?.addEventListener('submit',function(e){
    const checked=document.querySelectorAll('input[name="kategori[]"]:checked').length;
    if(checked<1){
        alert('Pilih minimal 1 kategori yang ingin ditampilkan.');
        e.preventDefault();
    }
});
</script>
