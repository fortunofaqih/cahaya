<?php
// OTHER_CUSTOMER: tagihan tanpa Shipping menggunakan invoice_no dan shipping_no kosong pada pembayaran.
// Validasi tipe invoice di database; invoice normal tetap wajib memiliki Shipping.

/*

 * RULE NILAI RETUR CP-MCP:

 * - CP-MCP memakai grand_total.

 * - Retur normal memakai return_amount.

 */



// modul/transaksi/edit_bayar.php

//

// CUT-OFF PIUTANG:

// - Cutoff resmi = 31-Jul-2026.

// - Invoice <= 31-Jul-2026 tidak boleh ditambahkan sebagai pilihan baru.

// - PENGECUALIAN EDIT: invoice <= cutoff yang SUDAH terikat pada bayar_no

//   yang sedang diedit tetap ditampilkan agar histori existing tidak rusak.

// - Invoice baru yang selectable mulai 01-Aug-2026.

// Edit Pembayaran Multi Invoice / Multi Shipping.

//

// Satu bayar_no dapat memiliki banyak detail_bayar.

// Customer pembayaran tidak diganti saat edit.

// User dapat menambah/mengurangi Invoice/Shipping yang dicentang.

// Checkbox = bayar penuh sebesar sisa shipping sebelum pembayaran ini.

// Retur dipilih standalone berdasarkan Customer; retur yang dipakai pembayaran lain tidak boleh dipilih.



if (session_status() === PHP_SESSION_NONE) {

    session_start();

}



if (!isset($_SESSION['username'])) {

    echo "<script>window.location.href='../../login.php';</script>";

    exit;

}



include __DIR__ . '/../../koneksi.php';



mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

mysqli_set_charset($conn, 'utf8mb4');



function h($value) {

    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');

}



function formatDateDisplay($date) {

    if (empty($date) || $date === '0000-00-00') return '';

    $ts = strtotime($date);

    return $ts ? date('d-M-Y', $ts) : '';

}



function formatMoney($value) {

    return number_format((float)$value, 2, ',', '.');

}



function appIcon($name) {

    $icons = [

        'payment' => '<svg viewBox="0 0 24 24"><path d="M3 5h18v14H3V5Zm2 4h14V7H5v2Zm0 3v5h14v-5H5Zm2 2h5v2H7v-2Z"/></svg>',

        'save' => '<svg viewBox="0 0 24 24"><path d="M17 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7l-4-4ZM5 5h10.2L19 8.8V19H5V5Zm2 8h10v5H7v-5Zm1-6h7v4H8V7Z"/></svg>',

        'back' => '<svg viewBox="0 0 24 24"><path d="M20 11v2H7.83l5.59 5.59L12 20 4 12l8-8 1.42 1.41L7.83 11H20Z"/></svg>',

        'calendar' => '<svg viewBox="0 0 24 24"><path d="M7 2h2v2h6V2h2v2h3v18H4V4h3V2Zm11 8H6v10h12V10ZM6 6v2h12V6H6Z"/></svg>',

    ];

    return $icons[$name] ?? '';

}



$bayarNo = trim((string)($_GET['bayar_no'] ?? ''));



if ($bayarNo === '') {

    echo "<script>alert('No. Bayar tidak ditemukan.');window.location.href='index.php?page=pembayaran';</script>";

    exit;

}



/*

\|--------------------------------------------------------------------------

\| HEAD BAYAR

\|--------------------------------------------------------------------------

*/

$stmt = mysqli_prepare(

    $conn,

    "SELECT *

     FROM head_bayar

     WHERE bayar_no = ?

     LIMIT 1"

);

mysqli_stmt_bind_param($stmt, 's', $bayarNo);

mysqli_stmt_execute($stmt);

$head = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

mysqli_stmt_close($stmt);



if (!$head) {

    echo "<script>alert('Data pembayaran tidak ditemukan.');window.location.href='index.php?page=pembayaran';</script>";

    exit;

}



$customerId = trim((string)$head['customer_id']);



/*

\|--------------------------------------------------------------------------

\| DETAIL BAYAR EXISTING

\|--------------------------------------------------------------------------

*/

$currentDetails = [];

$currentDetailMap = [];

$currentCash = 0.0;

$currentTitip = 0.0;



$stmt = mysqli_prepare(

    $conn,

    "SELECT

        id,

        invoice_no,

        shipping_no,

        opening_id,

        correction_id,

        payment_source,

        opening_effect_piutang,

        return_id,

        invoice_date,

        invoice_amount,

        cash_amount,

        titip_amount,

        bayar_amount,

        sisa_after,

        remarks

     FROM detail_bayar

     WHERE bayar_no = ?

     ORDER BY id ASC"

);

mysqli_stmt_bind_param($stmt, 's', $bayarNo);

mysqli_stmt_execute($stmt);

$res = mysqli_stmt_get_result($stmt);



while ($row = mysqli_fetch_assoc($res)) {

    $currentDetails[] = $row;

    $source = strtoupper(trim((string)($row['payment_source'] ?? 'INVOICE')));

    if ($source === 'CORRECTION' && (int)($row['correction_id'] ?? 0) > 0) {
        $key = 'CORRECTION|' . (int)$row['correction_id'];
    } elseif ($source === 'OPENING' && (int)($row['opening_id'] ?? 0) > 0) {

        $key = 'OPENING|' . (int)$row['opening_id'];

    } else {

        $key = trim((string)$row['invoice_no']) . '|' . trim((string)$row['shipping_no']);

    }

    $currentDetailMap[$key] = $row;

    $currentCash += (float)($row['cash_amount'] ?? 0);

    $currentTitip += (float)($row['titip_amount'] ?? 0);

}

mysqli_stmt_close($stmt);



if (!$currentDetails) {

    die('Detail pembayaran tidak ditemukan.');

}



/*

\|--------------------------------------------------------------------------

\| RETUR EXISTING - SUPPORT MULTI + PARSIAL

\|--------------------------------------------------------------------------

\| Model baru menyimpan setiap pemakaian Retur sebagai detail_bayar:

\| payment_source='RETURN', return_id terisi, bayar_amount NEGATIF.

|

\| Kompatibilitas data lama:

\| bila transaksi lama hanya menyimpan return_id pada detail non-RETURN,

\| currentLegacyReturnIds akan dipertahankan dan pada form edit dianggap

\| memakai nominal Retur yang masih dapat direkonstruksi dari master Retur.

\|--------------------------------------------------------------------------

*/

$currentReturnUsage = [];

$currentLegacyReturnIds = [];



foreach ($currentDetails as $detail) {

    $rid = trim((string)($detail['return_id'] ?? ''));

    if ($rid === '') continue;

    $src = strtoupper(trim((string)($detail['payment_source'] ?? 'INVOICE')));

    if ($src === 'RETURN') {

        $amt = abs((float)($detail['bayar_amount'] ?? 0));

        if ($amt > 0.01) {

            $currentReturnUsage[$rid] = ($currentReturnUsage[$rid] ?? 0) + $amt;

        } else {

            /* Legacy RETURN row: return_id ada tetapi bayar_amount masih 0. */

            $currentLegacyReturnIds[$rid] = true;

        }

    } else {

        $currentLegacyReturnIds[$rid] = true;

    }

}

$currentReturnId = implode(',', array_unique(array_merge(

    array_keys($currentReturnUsage),

    array_keys($currentLegacyReturnIds)

)));



/* Alokasi retur baru disimpan terpisah; transaksi legacy tidak diubah.
 * Kolom diambil dari satu tabel sehingga tidak ada JOIN lintas collation. */
$existingReturnAllocations = [];
$hasAllocationTable = false;
$checkAllocationTable = mysqli_query($conn, "SHOW TABLES LIKE 'bayar_return_allocation'");
$hasAllocationTable = $checkAllocationTable && mysqli_num_rows($checkAllocationTable) > 0;
if ($hasAllocationTable) {
    $stmtAllocation = mysqli_prepare($conn, "SELECT return_id, target_source, invoice_no, shipping_no, opening_id, allocated_amount
        FROM bayar_return_allocation WHERE bayar_no = ?");
    mysqli_stmt_bind_param($stmtAllocation, 's', $bayarNo);
    mysqli_stmt_execute($stmtAllocation);
    $allocationResult = mysqli_stmt_get_result($stmtAllocation);
    while ($ar = mysqli_fetch_assoc($allocationResult)) {
        $arSource = strtoupper((string)$ar['target_source']);
        $arKey = $arSource === 'OPENING' ? 'OPENING|' . (int)$ar['opening_id']
            : 'INVOICE|' . trim((string)$ar['invoice_no']) . '|' . trim((string)$ar['shipping_no']);
        $rid = trim((string)$ar['return_id']);
        $existingReturnAllocations[$rid][$arKey] = ($existingReturnAllocations[$rid][$arKey] ?? 0)
            + (float)$ar['allocated_amount'];
    }
    mysqli_stmt_close($stmtAllocation);
}

$bayarNoEsc = mysqli_real_escape_string($conn, $bayarNo);



/*

\|--------------------------------------------------------------------------

\| DAFTAR INVOICE/SHIPPING CUSTOMER

\|--------------------------------------------------------------------------

\| Sisa untuk edit dihitung dengan mengabaikan pembayaran bayar_no ini.

\| Jadi tagihan yang saat ini sudah lunas karena pembayaran ini tetap dapat

\| ditampilkan dan tetap tercentang saat halaman edit dibuka.

\|--------------------------------------------------------------------------

*/

$sqlShipping = "

    SELECT

        src.invoice_no,

        src.invoice_date,

        src.customer_id,

        src.customer_name,

        src.customer_address,

        src.customer_city,

        src.shipping_no,

        src.shipping_date,

        src.order_no,

        src.shipping_amount,



        CASE

            WHEN src.shipping_count = 1

                THEN COALESCE(inv_pay_other.total_paid_invoice, 0)

            ELSE COALESCE(pay_shipping_other.paid_amount, 0)

        END AS paid_except_current,



        CASE

            WHEN src.shipping_count = 1

                THEN COALESCE(ret_used_invoice_other.return_amount, 0)

            ELSE COALESCE(ret_used_shipping_other.return_amount, 0)

        END AS retur_except_current,



        /*

         * Sisa sebelum transaksi yang sedang diedit:

         * Nilai Shipping - pembayaran lain - retur terpakai pada pembayaran lain.

         *

         * Efek bayar_no yang sedang diedit sengaja dikeluarkan agar

         * item existing tetap bisa tampil dan tetap tercentang.

         */

        CASE

            WHEN src.shipping_count = 1

                THEN GREATEST(

                    src.shipping_amount

                    - COALESCE(inv_pay_other.total_paid_invoice, 0)

                    - COALESCE(ret_used_invoice_other.return_amount, 0),

                    0

                )

            ELSE GREATEST(

                src.shipping_amount

                - COALESCE(pay_shipping_other.paid_amount, 0)

                - COALESCE(ret_used_shipping_other.return_amount, 0),

                0

            )

        END AS sisa_before_current



    FROM

    (

        SELECT

            hi.invoice_no,

            hi.invoice_date,

            hi.customer_id,

            hi.customer_name,

            hi.customer_address,

            hi.customer_city,

            COALESCE(TRIM(di.shipping_no), '') AS shipping_no,

            MAX(di.shipping_date) AS shipping_date,

            MAX(di.order_no) AS order_no,



            SUM(

                CASE

                    WHEN COALESCE(di.total, 0) > 0

                        THEN COALESCE(di.total, 0)

                    ELSE COALESCE(di.subtotal, 0)

                END

            ) AS shipping_amount,



            CASE WHEN hi.invoice_type = 'OTHER_CUSTOMER' THEN 1 ELSE (
                SELECT COUNT(DISTINCT TRIM(di_count.shipping_no))

                FROM det_invoice di_count

                WHERE di_count.invoice_no = hi.invoice_no

                  AND COALESCE(TRIM(di_count.shipping_no), '') <> ''

            ) END AS shipping_count



        FROM head_invoice hi

        INNER JOIN det_invoice di

            ON di.invoice_no = hi.invoice_no



        WHERE hi.customer_id = ?

          AND ((COALESCE(hi.invoice_type, 'NORMAL') <> 'OTHER_CUSTOMER' AND COALESCE(TRIM(di.shipping_no), '') <> '')
               OR (hi.invoice_type = 'OTHER_CUSTOMER' AND di.shipping_no IS NULL))



          /*

           * CUT-OFF 31-Jul-2026:

           * - invoice mulai 01-Aug-2026 boleh dipilih normal;

           * - invoice lama <= cutoff hanya tetap ditampilkan bila memang

           *   sudah menjadi detail pada bayar_no yang sedang diedit.

           */

          AND (

                hi.invoice_date >= '2026-08-01'

                OR EXISTS (

                    SELECT 1

                    FROM detail_bayar db_current_cutoff

                    WHERE db_current_cutoff.bayar_no = '{$bayarNoEsc}'

                      AND db_current_cutoff.invoice_no = hi.invoice_no

                      AND TRIM(COALESCE(db_current_cutoff.shipping_no,'')) = COALESCE(TRIM(di.shipping_no), '')

                      AND UPPER(COALESCE(NULLIF(TRIM(db_current_cutoff.payment_source),''),'INVOICE')) = 'INVOICE'

                )

          )



          AND UPPER(COALESCE(hi.invoice_no, '')) NOT LIKE '%CP-MCP%'

          AND UPPER(COALESCE(TRIM(di.shipping_no), '')) NOT LIKE '%CP-MCP%'



        GROUP BY

            hi.invoice_no,

            hi.invoice_date,

            hi.customer_id,

            hi.customer_name,

            hi.customer_address,

            hi.customer_city,

            hi.invoice_type, COALESCE(TRIM(di.shipping_no), '')

    ) src



    LEFT JOIN

    (

        SELECT

            db.invoice_no,

            TRIM(db.shipping_no) AS shipping_no,

            SUM(COALESCE(db.bayar_amount, 0)) AS paid_amount

        FROM detail_bayar db

        WHERE db.bayar_no <> ?

          AND COALESCE(TRIM(db.shipping_no), '') <> ''

        GROUP BY db.invoice_no, TRIM(db.shipping_no)

    ) pay_shipping_other

        ON pay_shipping_other.invoice_no = src.invoice_no

       AND pay_shipping_other.shipping_no = src.shipping_no



    LEFT JOIN

    (

        SELECT

            db.invoice_no,

            SUM(COALESCE(db.bayar_amount, 0)) AS total_paid_invoice

        FROM detail_bayar db

        WHERE db.bayar_no <> ?

        GROUP BY db.invoice_no

    ) inv_pay_other

        ON inv_pay_other.invoice_no = src.invoice_no



    LEFT JOIN

    (

        SELECT

            used.invoice_no,

            used.shipping_no,

            SUM(

                CASE

                    WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'

                      OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'

                        THEN COALESCE(hri.grand_total, 0)

                    ELSE COALESCE(hri.return_amount, 0)

                END

            ) AS return_amount

        FROM

        (

            SELECT DISTINCT

                db.invoice_no,

                TRIM(db.shipping_no) AS shipping_no,

                TRIM(db.return_id) AS return_id

            FROM detail_bayar db

            WHERE db.bayar_no <> ?

              AND COALESCE(TRIM(db.shipping_no), '') <> ''

              AND COALESCE(TRIM(db.return_id), '') <> ''

        ) used

        INNER JOIN head_retur_invoice hri

            ON TRIM(hri.return_id) = used.return_id

           AND LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'

        GROUP BY used.invoice_no, used.shipping_no

    ) ret_used_shipping_other

        ON ret_used_shipping_other.invoice_no = src.invoice_no

       AND ret_used_shipping_other.shipping_no = src.shipping_no



    LEFT JOIN

    (

        SELECT

            used.invoice_no,

            SUM(

                CASE

                    WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'

                      OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'

                        THEN COALESCE(hri.grand_total, 0)

                    ELSE COALESCE(hri.return_amount, 0)

                END

            ) AS return_amount

        FROM

        (

            SELECT DISTINCT

                db.invoice_no,

                TRIM(db.return_id) AS return_id

            FROM detail_bayar db

            WHERE db.bayar_no <> ?

              AND COALESCE(TRIM(db.return_id), '') <> ''

        ) used

        INNER JOIN head_retur_invoice hri

            ON TRIM(hri.return_id) = used.return_id

           AND LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'

        GROUP BY used.invoice_no

    ) ret_used_invoice_other

        ON ret_used_invoice_other.invoice_no = src.invoice_no



    WHERE

        src.shipping_amount > 0

        AND (

            CASE

                WHEN src.shipping_count = 1

                    THEN GREATEST(

                        src.shipping_amount

                        - COALESCE(inv_pay_other.total_paid_invoice, 0)

                        - COALESCE(ret_used_invoice_other.return_amount, 0),

                        0

                    )

                ELSE GREATEST(

                    src.shipping_amount

                    - COALESCE(pay_shipping_other.paid_amount, 0)

                    - COALESCE(ret_used_shipping_other.return_amount, 0),

                    0

                )

            END

        ) > 0.01



    ORDER BY

        src.invoice_date DESC,

        src.shipping_date DESC,

        src.shipping_no DESC

";



$stmt = mysqli_prepare($conn, $sqlShipping);

mysqli_stmt_bind_param($stmt, 'sssss', $customerId, $bayarNo, $bayarNo, $bayarNo, $bayarNo);

mysqli_stmt_execute($stmt);

$res = mysqli_stmt_get_result($stmt);



$rows = [];

while ($row = mysqli_fetch_assoc($res)) {

    $rows[] = $row;

}

mysqli_stmt_close($stmt);



/*

\|--------------------------------------------------------------------------

\| SALDO AWAL CUSTOMER UNTUK EDIT

\|--------------------------------------------------------------------------

\| Saldo awal positif = piutang historis.

\| Saldo awal negatif = kredit customer.

\| Pembayaran dari bayar_no ini dikeluarkan agar item existing tetap tampil.

\|--------------------------------------------------------------------------

*/

$openingRows = [];



$stmt = mysqli_prepare(

    $conn,

    "SELECT

        cob.opening_id,

        cob.opening_date,

        cob.customer_id,

        cob.customer_name,

        cob.customer_city,

        cob.opening_balance,

        COALESCE((

            SELECT SUM(ABS(COALESCE(db.bayar_amount,0)))

            FROM detail_bayar db

            WHERE db.payment_source = 'OPENING'

              AND db.opening_id = cob.opening_id

              AND db.bayar_no <> ?

        ),0) AS paid_except_current,

        GREATEST(

            ABS(cob.opening_balance) - COALESCE((

                SELECT SUM(ABS(COALESCE(db2.bayar_amount,0)))

                FROM detail_bayar db2

                WHERE db2.payment_source = 'OPENING'

                  AND db2.opening_id = cob.opening_id

                  AND db2.bayar_no <> ?

            ),0),

            0

        ) AS sisa_before_current

     FROM customer_opening_balance cob

     WHERE cob.customer_id = ?

       AND LOWER(COALESCE(cob.status,'Active')) = 'active'

       AND ABS(cob.opening_balance) > 0.01

     HAVING sisa_before_current > 0.01

     ORDER BY cob.opening_date ASC, cob.opening_id ASC"

);



if ($stmt) {

    mysqli_stmt_bind_param($stmt,'sss',$bayarNo,$bayarNo,$customerId);

    mysqli_stmt_execute($stmt);

    $res = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($res)) {

        $openingRows[] = $row;

    }

    mysqli_stmt_close($stmt);

}



/*

\|--------------------------------------------------------------------------

\| RETUR AKTIF CUSTOMER - SUPPORT MULTI + PARSIAL

\|--------------------------------------------------------------------------

\| Availability saat edit = nilai Retur - pemakaian oleh bayar_no LAIN.

\| Pemakaian oleh bayar_no yang sedang diedit otomatis ditambahkan kembali.

\|--------------------------------------------------------------------------

*/

$returnOptions = [];

$currentReturnAmount = 0.0;



$stmt = mysqli_prepare(

    $conn,

    "SELECT

        hri.return_id,

        hri.return_date,

        hri.return_amount,

        hri.grand_total,

        hri.invoice_no,

        hri.shipping_no,

        hri.reason_return,

        CASE

            WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'

              OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'

                THEN COALESCE(hri.grand_total, 0)

            ELSE COALESCE(hri.return_amount, 0)

        END AS effective_return_amount

     FROM head_retur_invoice hri

     WHERE hri.customer_id = ?

       AND LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'

       AND (

            hri.return_date >= '2026-08-01'

            OR EXISTS (

                SELECT 1

                FROM detail_bayar db_current_return

                WHERE db_current_return.bayar_no = '{$bayarNoEsc}'

                  AND TRIM(COALESCE(db_current_return.return_id,'')) = TRIM(hri.return_id)

            )

       )

     ORDER BY hri.return_date ASC, hri.return_id ASC"

);

mysqli_stmt_bind_param($stmt, 's', $customerId);

mysqli_stmt_execute($stmt);

$res = mysqli_stmt_get_result($stmt);



while ($ret = mysqli_fetch_assoc($res)) {

    $rid = trim((string)$ret['return_id']);

    $face = (float)($ret['effective_return_amount'] ?? 0);



    $stmtUse = mysqli_prepare($conn, "SELECT

        COALESCE(SUM(CASE

            WHEN UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE'))='RETURN'

                THEN ABS(COALESCE(bayar_amount,0))

            ELSE 0 END),0) AS used_new,

        MAX(CASE

            WHEN UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE'))<>'RETURN'

              OR ABS(COALESCE(bayar_amount,0))<=0.0001

                THEN 1 ELSE 0 END) AS legacy_used

        FROM detail_bayar

        WHERE TRIM(COALESCE(return_id,''))=TRIM(?)

          AND bayar_no<>?");

    mysqli_stmt_bind_param($stmtUse,'ss',$rid,$bayarNo);

    mysqli_stmt_execute($stmtUse);

    $useRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtUse));

    mysqli_stmt_close($stmtUse);



    $usedOther = (float)($useRow['used_new'] ?? 0);

    $legacyUsedOther = (int)($useRow['legacy_used'] ?? 0) > 0;

    $available = $legacyUsedOther ? 0.0 : max($face - $usedOther, 0);



    $currentUse = (float)($currentReturnUsage[$rid] ?? 0);

    if ($currentUse <= 0.01 && isset($currentLegacyReturnIds[$rid])) {

        $currentUse = min($face, $available > 0 ? $available : $face);

    }



    if ($available > 0.01 || $currentUse > 0.01) {

        $ret['used_other'] = $usedOther;

        $ret['available_amount'] = max($available, $currentUse);

        $ret['current_use'] = $currentUse;

        $returnOptions[] = $ret;

        $currentReturnAmount += $currentUse;

    }

}

mysqli_stmt_close($stmt);



/* KOREKSI INVOICE EDIT: keluarkan pemakaian oleh bayar_no ini dari saldo terpakai. */
$correctionOptions = [];
$stmtCorrectionOptions = mysqli_prepare($conn, "
    SELECT ic.correction_id, ic.correction_no, ic.correction_date,
           ic.correction_amount, ic.invoice_no, ic.shipping_no, ic.category,
           COALESCE(u.used_other,0) AS used_other,
           GREATEST(ROUND(ABS(ic.correction_amount),0) - COALESCE(u.used_other,0),0) AS available_amount
    FROM invoice_correction ic
    LEFT JOIN (
        SELECT correction_id, SUM(ABS(bayar_amount)) AS used_other
        FROM detail_bayar
        WHERE payment_source='CORRECTION' AND bayar_no<>?
        GROUP BY correction_id
    ) u ON u.correction_id=ic.correction_id
    WHERE ic.customer_id=?
      AND LOWER(COALESCE(ic.status,'Active'))='active'
      AND ic.correction_amount<0
      AND (ic.correction_date>='2026-08-01'
           OR EXISTS(SELECT 1 FROM detail_bayar dc
                     WHERE dc.bayar_no=? AND dc.payment_source='CORRECTION'
                       AND dc.correction_id=ic.correction_id))
    HAVING available_amount>0.01
    ORDER BY ic.correction_date,ic.correction_id
");
mysqli_stmt_bind_param($stmtCorrectionOptions, 'sss', $bayarNo, $customerId, $bayarNo);
mysqli_stmt_execute($stmtCorrectionOptions);
$resCorrectionOptions = mysqli_stmt_get_result($stmtCorrectionOptions);
while ($cor = mysqli_fetch_assoc($resCorrectionOptions)) {
    $k = 'CORRECTION|' . (int)$cor['correction_id'];
    $cor['current_use'] = isset($currentDetailMap[$k])
        ? abs((float)$currentDetailMap[$k]['bayar_amount']) : 0.0;
    $correctionOptions[] = $cor;
}
mysqli_stmt_close($stmtCorrectionOptions);

/*

\|--------------------------------------------------------------------------

\| SALDO TITIP YANG TERSEDIA UNTUK EDIT

\|--------------------------------------------------------------------------

\| Current titip usage sudah mengurangi head_titip.

\| Saat edit, hak pemakaian lama perlu ditambahkan kembali sebagai available.

\|--------------------------------------------------------------------------

*/

$stmt = mysqli_prepare(

    $conn,

    "SELECT COALESCE(SUM(balance_amount), 0) AS saldo

     FROM head_titip

     WHERE customer_id = ?

       AND balance_amount > 0"

);

mysqli_stmt_bind_param($stmt, 's', $customerId);

mysqli_stmt_execute($stmt);

$saldoRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

mysqli_stmt_close($stmt);



$saldoTitipAvailable =

    (float)($saldoRow['saldo'] ?? 0) +

    $currentTitip;

?>



<link rel="stylesheet" href="https\://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

<script src="https\://cdn.jsdelivr.net/npm/flatpickr"></script>

<script src="https\://code.jquery.com/jquery-3.7.1.min.js"></script>



<style>

.pay-form-wrap *{box-sizing:border-box;font-family:'Segoe UI',Tahoma,Arial,sans-serif}

.pay-form-wrap{background:#f0f2f5;padding:12px;color:#212529;font-size:11px}

.app-icon{width:14px;height:14px;display:inline-flex;align-items:center;justify-content:center;vertical-align:-2px}

.app-icon svg{width:14px;height:14px;fill:currentColor}.title-icon svg{width:18px;height:18px}

.crystal-header{background:linear-gradient(135deg,#1e3c72 0%,#2a5298 100%);color:#fff;padding:10px 15px;border-radius:5px}

.form-card{background:#fff;border:1px solid #dee2e6;border-radius:5px;padding:12px;margin-top:10px}

.form-section{border:1px solid #d8e2ef;border-radius:6px;background:#fff;margin-bottom:12px;overflow:hidden}

.form-section-title{background:linear-gradient(135deg,#eef5ff 0%,#f8fbff 100%);color:#1e3c72;font-size:11px;font-weight:800;padding:8px 10px;border-bottom:1px solid #d8e2ef;text-transform:uppercase}

.form-section-body{padding:10px}

.form-grid-2{display:grid;grid-template-columns:repeat(2,1fr);gap:10px}

.form-grid-3{display:grid;grid-template-columns:2fr 1fr 1fr;gap:10px}

.form-grid-4{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}

.field-full{grid-column:1/-1}

.ff label{display:block;font-size:10px;font-weight:700;color:#0d6efd;margin-bottom:3px;text-transform:uppercase}

.ff input,.ff select,.ff textarea{width:100%;border:1px solid #ced4da;border-radius:3px;padding:6px 8px;font-size:11px;background:#fff}

.ff input[readonly],.ff textarea[readonly]{background:#f8f9fa}

.readonly-highlight{background:#f8f9fa!important;font-weight:700;color:#1e3c72}

.payment-summary-input{background:#eaf7ef!important;font-weight:800;color:#0f5132}

.btn-vs{padding:6px 12px;font-size:11px;font-weight:bold;border:none;border-radius:3px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:5px;line-height:1;min-height:30px}

.btn-success{background:#198754;color:#fff}.btn-secondary{background:#6c757d;color:#fff}

.checkbox-line{display:flex;align-items:center;gap:8px;min-height:30px;padding:6px 8px;border:1px solid #ced4da;border-radius:3px;background:#fff}

.checkbox-line input{width:auto!important;margin:0}

.invoice-table-wrap{overflow:auto;max-height:430px;border:1px solid #c9d5e2}

.invoice-pay-table{width:100%;min-width:1250px;border-collapse:collapse;font-size:10px}

.invoice-pay-table th{position:sticky;top:0;background:#e9ecef;color:#2b4c7e;border:1px solid #c0cddb;padding:6px 5px;white-space:nowrap;text-align:center;z-index:2}

.invoice-pay-table td{border:1px solid #d3d3d3;padding:5px;white-space:nowrap}

.invoice-pay-table tr.selected-row td{background:#eaf7ef}

.money{text-align:right}.pay-now-input{width:125px!important;text-align:right;font-weight:700;border:1px solid #8fb6e8!important;background:#fffdf2!important}.pay-now-input:disabled{background:#f1f3f5!important;color:#999}.text-center{text-align:center}.row-checkbox{width:16px;height:16px}

.return-allocation-table{width:100%;border-collapse:collapse;font-size:10px}.return-allocation-table th,.return-allocation-table td{border:1px solid #d3d3d3;padding:6px}.return-allocation-table th{background:#e9ecef;color:#2b4c7e}.allocation-input{width:120px!important;text-align:right;font-weight:700}.allocation-note{font-size:11px;color:#665200;margin-top:7px}
.return-select{min-width:210px}

.return-use-table{width:100%;border-collapse:collapse;font-size:10px}.return-use-table th,.return-use-table td{border:1px solid #d3d3d3;padding:5px}.return-use-table th{background:#e9ecef;color:#2b4c7e}.return-use-input{width:120px!important;text-align:right}.return-use-row.selected-row td{background:#fff3cd}

.warning-box{display:none;margin-top:6px;padding:7px;border-radius:3px;font-size:11px;font-weight:bold}

.warning-danger{display:block;background:#f8d7da;color:#842029;border:1px solid #f5c2c7}

.warning-info{display:block;background:#fff3cd;color:#664d03;border:1px solid #ffecb5}

.warning-ok{display:block;background:#d1e7dd;color:#0f5132;border:1px solid #badbcc}

@media(max-width:1100px){.form-grid-4{grid-template-columns:repeat(2,1fr)}}

@media(max-width:900px){.form-grid-2,.form-grid-3,.form-grid-4{grid-template-columns:1fr}}

</style>



<div class="pay-form-wrap">

<?php if (isset($_SESSION['alert'])): ?>

    <?= $_SESSION['alert']; unset($_SESSION['alert']); ?>

<?php endif; ?>



<div class="crystal-header" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">

    <h5 style="margin:0;display:flex;align-items:center;gap:7px;">

        <span class="app-icon title-icon"><?= appIcon('payment') ?></span>

        Edit Pembayaran Multi Invoice

    </h5>

    <a class="btn-vs btn-secondary" href="index.php?page=pembayaran">

        <span class="app-icon"><?= appIcon('back') ?></span>

        Kembali

    </a>

</div>



<?php
$bkkKayuSpecial=false;$bkkKayuState=['create'=>false,'settle'=>false];
if($customerId==='C0000035' && $bayarNo==='B-000000804') {
    require_once __DIR__.'/bayar_kredit_khusus.php';
    try { $bkkKayuState=bkk_kayu_state($conn); $bkkKayuSpecial=bkk_kayu_matches($conn); if(!$bkkKayuSpecial) throw new RuntimeException('Pembayaran OPENING asli berubah.'); bkk_kayu_form('create',$bkkKayuState); }
    catch(Throwable $e) {echo '<div class="warning-box warning-danger">'.bkk_escape($e->getMessage()).'</div>';}
}
?>
<form method="POST" action="modul/transaksi/update_bayar.php" id="formBayar">

<input type="hidden" name="bayar_no" value="<?= h($bayarNo) ?>">



<div class="form-card">



<div class="form-section">

    <div class="form-section-title">1. Data Pembayaran & Customer</div>

    <div class="form-section-body">

        <div class="form-grid-3">

            <div class="ff">

                <label>No. Bayar</label>

                <input type="text" value="<?= h($bayarNo) ?>" class="readonly-highlight" readonly>

            </div>

            <div class="ff">

                <label>Tanggal Bayar</label>

                <input type="text" name="bayar_date" class="js-date-picker"

                       value="<?= h(formatDateDisplay($head['bayar_date'])) ?>"

                       required autocomplete="off">

            </div>

            <div class="ff">

                <label>Customer ID</label>

                <input type="text" name="customer_id"

                       value="<?= h($head['customer_id']) ?>"

                       class="readonly-highlight" readonly>

            </div>

        </div>

        <div class="form-grid-2" style="margin-top:10px;">

            <div class="ff">

                <label>Nama Customer</label>

                <input type="text" value="<?= h($head['customer_name']) ?>" readonly>

            </div>

            <div class="ff">

                <label>Customer City</label>

                <input type="text" value="<?= h($head['customer_city']) ?>" readonly>

            </div>

            <div class="ff field-full">

                <label>Customer Address</label>

                <textarea rows="2" readonly><?= h($head['customer_address']) ?></textarea>

            </div>

        </div>

    </div>

</div>



<div class="form-section">

    <div class="form-section-title">

        2. Piutang Pembayaran

        <span id="selected_count_label" style="float:right;font-weight:800;color:#0d6efd;">0 dipilih</span>

    </div>

    <div class="form-section-body">

        <div class="invoice-table-wrap">

            <table class="invoice-pay-table">

                <thead>

                    <tr>

                        <th>Pilih</th>

                        <th>Sumber</th>

                        <th>Invoice No.</th>

                        <th>Invoice Date</th>

                        <th>Shipping No.</th>

                        <th>Shipping Date</th>

                        <th>Nilai Shipping</th>

                        <th>Dibayar Selain Transaksi Ini</th>

                        <th>Sisa Sebelum Transaksi Ini</th>

                        <th>Bayar Sekarang</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (empty($rows)): ?>

                    <tr>

                        <td colspan="10" class="text-center" style="padding:12px;color:#777;">

                            Tidak ada invoice/shipping NON CP-MCP atau saldo awal outstanding.

                            Transaksi tetap dapat diedit sebagai Retur Customer standalone.

                        </td>

                    </tr>

                <?php endif; ?>

                <?php foreach ($rows as $i => $row): ?>

                    <?php

                        $key = trim((string)$row['invoice_no']) . '|' . trim((string)$row['shipping_no']);

                        $current = $currentDetailMap[$key] ?? null;

                        $checked = $current !== null;

                    ?>

                    <tr class="invoice-row <?= $checked ? 'selected-row' : '' ?>"
                         data-invoice-no="<?= h($row['invoice_no']) ?>"
                         data-shipping-no="<?= h($row['shipping_no']) ?>"
                         data-sisa="<?= h($row['sisa_before_current']) ?>">

                        <td class="text-center">

                            <input type="checkbox"

                                   class="row-checkbox js-select-invoice"

                                   name="items[<?= $i ?>][selected]"

                                   value="1"

                                   <?= $checked ? 'checked' : '' ?>>



                            <input type="hidden" name="items[<?= $i ?>][source]" value="INVOICE">

                            <input type="hidden" name="items[<?= $i ?>][opening_id]" value="">

                            <input type="hidden"

                                   name="items[<?= $i ?>][invoice_no]"

                                   value="<?= h($row['invoice_no']) ?>">

                            <input type="hidden"

                                   name="items[<?= $i ?>][shipping_no]"

                                   value="<?= h($row['shipping_no']) ?>">

                        </td>

                        <td><strong><?= $row['shipping_no'] === '' ? 'OTHER CUSTOMER' : 'INVOICE' ?></strong></td>

                        <td><?= h($row['invoice_no']) ?></td>

                        <td><?= h(formatDateDisplay($row['invoice_date'])) ?></td>

                        <td><?= h($row['shipping_no'] === '' ? '-' : $row['shipping_no']) ?></td>

                        <td><?= h(formatDateDisplay($row['shipping_date'])) ?></td>

                        <td class="money">Rp <?= h(formatMoney($row['shipping_amount'])) ?></td>

                        <td class="money">Rp <?= h(formatMoney($row['paid_except_current'])) ?></td>

                        <td class="money"><strong>Rp <?= h(formatMoney($row['sisa_before_current'])) ?></strong></td>

                        <td class="money">

                            <input type="text"

                                   class="pay-now-input js-pay-now"

                                   name="items[<?= $i ?>][pay_now]"

                                   value="<?= h(formatMoney($checked ? (float)($current['bayar_amount'] ?? 0) : 0)) ?>"

                                   autocomplete="off"

                                   <?= $checked ? '' : 'disabled' ?>>

                        </td>

                    </tr>

                <?php endforeach; ?>



                <?php $openingIndexBase = count($rows); ?>

                <?php foreach ($openingRows as $j => $opening): ?>

                    <?php

                        $itemIndex = $openingIndexBase + $j;

                        $openingKey = 'OPENING|' . (int)$opening['opening_id'];

                        $currentOpening = $currentDetailMap[$openingKey] ?? null;

                        $openingChecked = $currentOpening !== null;

                    ?>

                    <tr class="invoice-row opening-row <?= $openingChecked ? 'selected-row' : '' ?>"

                        data-sisa="<?= h($opening['sisa_before_current']) ?>"

                        data-opening-sign="<?= ((float)$opening['opening_balance'] < 0) ? '-1' : '1' ?>"
                         data-opening-id="<?= (int)$opening['opening_id'] ?>">

                        <td class="text-center">

                            <input type="checkbox" class="row-checkbox js-select-invoice"

                                   name="items[<?= $itemIndex ?>][selected]" value="1"

                                   <?= $openingChecked ? 'checked' : '' ?>>

                            <input type="hidden" name="items[<?= $itemIndex ?>][source]" value="OPENING">

                            <input type="hidden" name="items[<?= $itemIndex ?>][opening_id]" value="<?= h($opening['opening_id']) ?>">

                            <input type="hidden" name="items[<?= $itemIndex ?>][opening_sign]" value="<?= ((float)$opening['opening_balance'] < 0) ? '-1' : '1' ?>">

                            <input type="hidden" name="items[<?= $itemIndex ?>][invoice_no]" value="">

                            <input type="hidden" name="items[<?= $itemIndex ?>][shipping_no]" value="">

                        </td>

                        <td>

                            <strong>

                                <?= ((float)$opening['opening_balance'] < 0)

                                    ? 'SALDO AWAL (-) / KREDIT'

                                    : 'SALDO AWAL (+) / PIUTANG' ?>

                            </strong>

                        </td>

                        <td>-</td>

                        <td><?= h(formatDateDisplay($opening['opening_date'])) ?></td>

                        <td>-</td>

                        <td>-</td>

                        <td class="money">

                            <?= ((float)$opening['opening_balance'] < 0) ? '- ' : '' ?>Rp <?= h(formatMoney(abs((float)$opening['opening_balance']))) ?>

                        </td>

                        <td class="money">Rp <?= h(formatMoney($opening['paid_except_current'])) ?></td>

                        <td class="money">

                            <strong>

                                <?= ((float)$opening['opening_balance'] < 0) ? '- ' : '' ?>Rp <?= h(formatMoney($opening['sisa_before_current'])) ?>

                            </strong>

                        </td>

                        <td class="money">

                            <?php if($bkkKayuSpecial && (int)$opening['opening_id']===14 && $openingChecked): ?>
                            <input type="text" class="pay-now-input" id="bkk-kayu-amount" form="bkk-kayu-edit" value="<?= $bkkKayuState['create']?'32.530.600,00':'32.050.030,00' ?>" <?= $bkkKayuState['create']?'readonly':'required' ?> autocomplete="off">
                            <small>Penyesuaian non-kas; simpan lewat tombol Update Penyesuaian Kayu Mas.</small>
                            <?php endif; ?>
                            <input type="<?= ($bkkKayuSpecial && (int)$opening['opening_id']===14 && $openingChecked)?'hidden':'text' ?>"

                                   class="pay-now-input js-pay-now"

                                   name="items[<?= $itemIndex ?>][pay_now]"

                                   value="<?= h(formatMoney(

                                       $openingChecked

                                           ? (

                                               ((float)$opening['opening_balance'] < 0)

                                                   ? -abs((float)($currentOpening['bayar_amount'] ?? 0))

                                                   : abs((float)($currentOpening['bayar_amount'] ?? 0))

                                             )

                                           : 0

                                   )) ?>"

                                   autocomplete="off"

                                   <?= $openingChecked ? '' : 'disabled' ?>>

                        </td>

                    </tr>

                <?php endforeach; ?>
                <?php $correctionIndexBase = count($rows) + count($openingRows); ?>
                <?php foreach ($correctionOptions as $k => $cor): ?>
                    <?php
                        $itemIndex = $correctionIndexBase + $k;
                        $corKey = 'CORRECTION|' . (int)$cor['correction_id'];
                        $corCurrent = $currentDetailMap[$corKey] ?? null;
                        $corChecked = $corCurrent !== null;
                    ?>
                    <tr class="invoice-row correction-row <?= $corChecked ? 'selected-row' : '' ?>"
                        data-sisa="<?= h($cor['available_amount']) ?>">
                        <td class="text-center">
                            <input type="checkbox" class="row-checkbox js-select-invoice"
                                name="items[<?= $itemIndex ?>][selected]" value="1"
                                <?= $corChecked ? 'checked' : '' ?>>
                            <input type="hidden" name="items[<?= $itemIndex ?>][source]" value="CORRECTION">
                            <input type="hidden" name="items[<?= $itemIndex ?>][correction_id]" value="<?= (int)$cor['correction_id'] ?>">
                        </td>
                        <td><strong>KOREKSI (-)</strong></td>
                        <td><?= h($cor['correction_no']) ?></td>
                        <td><?= h(formatDateDisplay($cor['correction_date'])) ?></td>
                        <td><?= h($cor['shipping_no'] ?: '-') ?></td>
                        <td>-</td>
                        <td class="money">- Rp <?= h(formatMoney(abs((float)$cor['correction_amount']))) ?></td>
                        <td class="money">Rp <?= h(formatMoney($cor['used_other'])) ?></td>
                        <td class="money">- Rp <?= h(formatMoney($cor['available_amount'])) ?></td>
                        <td class="money">
                            <input type="text" class="pay-now-input js-pay-now"
                                name="items[<?= $itemIndex ?>][pay_now]"
                                value="<?= h(formatMoney($corChecked ? (float)$corCurrent['bayar_amount'] : 0)) ?>"
                                autocomplete="off" <?= $corChecked ? '' : 'disabled' ?>>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>



<div class="form-section">

    <div class="form-section-title">3. Retur Customer (Opsional - Bisa Multi & Parsial)</div>

    <div class="form-section-body">

        <input type="hidden" name="return_id" id="return_id" value="<?= h($currentReturnId) ?>">

        <input type="hidden" name="retur_invoice" id="retur_invoice" value="<?= h($currentReturnAmount) ?>">



        <div class="invoice-table-wrap" style="max-height:280px;">

            <table class="return-use-table">

                <thead><tr>

                    <th>Pilih</th><th>No. Retur</th><th>Tanggal</th><th>Nilai Retur</th>

                    <th>Dipakai Pembayaran Lain</th><th>Sisa Tersedia</th><th>Dipakai Sekarang</th><th>Alasan</th>

                </tr></thead>

                <tbody>

                <?php foreach ($returnOptions as $ri => $ret): ?>

                    <?php $curUse=(float)($ret['current_use'] ?? 0); $checked=$curUse>0.01; ?>

                    <tr class="return-use-row <?= $checked ? 'selected-row' : '' ?>"

                        data-return-id="<?= h($ret['return_id']) ?>"

                        data-available="<?= h($ret['available_amount']) ?>">

                        <td class="text-center">

                            <input type="checkbox" class="row-checkbox js-select-return"

                                   name="returns[<?= $ri ?>][selected]" value="1" <?= $checked?'checked':'' ?>>

                            <input type="hidden" name="returns[<?= $ri ?>][return_id]" value="<?= h($ret['return_id']) ?>">

                        </td>

                        <td><strong><?= h($ret['return_id']) ?></strong></td>

                        <td><?= h(formatDateDisplay($ret['return_date'])) ?></td>

                        <td class="money">- Rp <?= h(formatMoney($ret['effective_return_amount'])) ?></td>

                        <td class="money">Rp <?= h(formatMoney($ret['used_other'])) ?></td>

                        <td class="money"><strong>Rp <?= h(formatMoney($ret['available_amount'])) ?></strong></td>

                        <td class="money"><input type="text" class="return-use-input js-return-use"

                            name="returns[<?= $ri ?>][use_amount]"

                            value="<?= h(formatMoney($curUse)) ?>" <?= $checked?'':'disabled' ?>></td>

                        <td><?= h($ret['reason_return']) ?></td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        </div>

        <div class="form-grid-2" style="margin-top:10px;">

            <div class="ff"><label>Total Nilai Retur Terpilih</label>

                <input type="text" id="retur_amount_display" class="readonly-highlight"

                       value="<?= $currentReturnAmount>0.01 ? '- Rp ' : 'Rp ' ?><?= h(formatMoney($currentReturnAmount)) ?>" readonly>

            </div>

            <div class="ff"><label>Jumlah Retur Dipilih</label>

                <input type="text" id="return_count_display" class="readonly-highlight" value="0 retur" readonly>

            </div>

            <div class="ff field-full"><div id="returnInfo" class="warning-box warning-info" style="display:none;"></div></div>

        </div>

    </div>

</div>



<div class="form-section" id="returnAllocationSection" style="display:none;">
    <div class="form-section-title">Alokasi Retur ke Invoice / Saldo Awal (+) (Sesuai Sales / Customer)</div>
    <div class="form-section-body">
        <p class="allocation-note">Tentukan invoice tujuan retur. Total alokasi per retur harus sama dengan Dipakai Sekarang. Untuk transaksi lama yang hanya memiliki RETURN standalone, tabel tidak muncul dan histori tidak diubah.</p>
        <div class="invoice-table-wrap"><table class="return-allocation-table">
            <thead><tr><th>No. Retur</th><th>Invoice / Shipping Tujuan</th><th>Bayar Sekarang</th><th>Alokasi Retur</th></tr></thead>
            <tbody id="returnAllocationRows"></tbody>
        </table></div>
        <div id="returnAllocationWarning" class="warning-box warning-info" style="display:none;"></div>
    </div>
</div>

<div class="form-section">
    <div class="form-section-title">4. Perhitungan Pembayaran</div>

    <div class="form-section-body">

        <div class="form-grid-4">

            <div class="ff">

                <label>Total Tagihan Terpilih</label>

                <input type="text" id="selected_total_display" class="readonly-highlight" readonly>

                <input type="hidden" id="selected_total" value="0">

            </div>



            <div class="ff">

                <label>Total Setelah Retur</label>

                <input type="text" id="net_payable_display" class="payment-summary-input" readonly>

                <input type="hidden" id="net_payable" value="0">

            </div>



            <div class="ff">

                <label>Jumlah Titip Uang Tersedia</label>

                <input type="text" id="saldo_titip_display"

                       value="Rp <?= h(formatMoney($saldoTitipAvailable)) ?>"

                       class="readonly-highlight" readonly>

                <input type="hidden" id="saldo_titip" value="<?= h($saldoTitipAvailable) ?>">

            </div>



            <div class="ff">

                <label>Pakai Titip Uang</label>

                <div class="checkbox-line">

                    <input type="checkbox" name="pakai_titip" id="pakai_titip" value="1"

                           <?= $currentTitip > 0 ? 'checked' : '' ?>>

                    <span>Gunakan titip uang customer</span>

                </div>

            </div>



            <div class="ff">

                <label>Nominal Titip</label>

                <input type="text" name="nominal_titip" id="nominal_titip"

                       value="<?= h(formatMoney($currentTitip)) ?>"

                       <?= $currentTitip > 0 ? '' : 'disabled' ?>>

            </div>



            <div class="ff">

                <label>Nominal Cash / Transfer</label>

                <input type="text" name="nominal_bayar" id="nominal_bayar"

                       value="<?= h(formatMoney($currentCash)) ?>" required>

            </div>



            <div class="ff">

                <label>Total Bayar<?= ($bkkKayuSpecial && $bkkKayuState['create']) ? ' (Termasuk Penyesuaian)' : '' ?></label>

                <input type="text" id="total_bayar_display" class="payment-summary-input" readonly>
                <?php if ($bkkKayuSpecial && $bkkKayuState['create']): ?>
                    <small>Total pembayaran efektif, termasuk penyesuaian non-kas Kayu Mas.</small>
                <?php endif; ?>

            </div>



            <?php if ($bkkKayuSpecial && $bkkKayuState['create']): ?>
            <div class="ff">
                <label>Penyesuaian Kredit Historis (Non-kas)</label>
                <input type="text" class="readonly-highlight" value="Rp <?= h(formatMoney(bkk_case('KAYU')['amount'])) ?>" readonly>
                <small><?= $bkkKayuState['settle'] ? 'Kredit telah diselesaikan melalui Add Bayar terpisah.' : 'Kredit tersedia untuk penyelesaian melalui Add Bayar.' ?></small>
            </div>
            <?php endif; ?>
            <div class="ff field-full">

                <div id="warningNominal" class="warning-box"></div>

            </div>

        </div>

    </div>

</div>



<div class="form-section">

    <div class="form-section-title">5. Metode Pembayaran & Keterangan</div>

    <div class="form-section-body">

        <div class="form-grid-2">

            <div class="ff">

                <label>Keterangan</label>

                <select name="keterangan" id="keterangan" required>

                    <option value="">-- Pilih --</option>

                    <option value="Cash" <?= $head['keterangan'] === 'Cash' ? 'selected' : '' ?>>Cash</option>

                    <option value="Transfer" <?= $head['keterangan'] === 'Transfer' ? 'selected' : '' ?>>Transfer</option>

                    <option value="Retur" <?= $head['keterangan'] === 'Retur' ? 'selected' : '' ?>>Retur / Cross-check</option>

                </select>

            </div>



            <div class="ff">

                <label>Nama Bank</label>

                <input type="text" name="bank_name" id="bank_name"

                       value="<?= h($head['bank_name']) ?>">

            </div>



            <div class="ff field-full">

                <label>Remarks</label>

                <textarea name="remarks" rows="3"><?= h($head['remarks']) ?></textarea>

            </div>

        </div>

    </div>

</div>



<div style="display:flex;gap:6px;justify-content:flex-end;">

    <a href="index.php?page=pembayaran" class="btn-vs btn-secondary">Batal</a>

    <button type="submit" class="btn-vs btn-success">

        <span class="app-icon"><?= appIcon('save') ?></span>

        Update Pembayaran

    </button>

</div>



</div>

</form>

</div>



<script>

function parseNumber(value) {

    value = String(value || '').replace(/[^0-9,-]/g, '');

    value = value.replace(/\./g, '').replace(',', '.');

    return parseFloat(value) || 0;

}



function formatRupiah(value) {

    return (parseFloat(value) || 0).toLocaleString('id-ID', {

        minimumFractionDigits: 2,

        maximumFractionDigits: 2

    });

}



/*

 * Format nominal signed untuk field seperti TOTAL SETELAH RETUR.

 * Contoh:

 *   940000  -> Rp 940.000,00

 *  -940000  -> - Rp 940.000,00

 */

function formatSignedRupiah(value) {

    value = Math.round(parseFloat(value) || 0);



    if (value < 0) {

        return '- Rp ' + formatRupiah(Math.abs(value));

    }



    return 'Rp ' + formatRupiah(value);

}



/* Nilai alokasi tersimpan pada pembayaran ini (tidak mengubah transaksi lama). */
const savedReturnAllocations = <?= json_encode($existingReturnAllocations, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
let initialAllocationsPending = true;
function rebuildReturnAllocations() {
    const oldValues = {};
    $('.js-return-allocation').each(function () { oldValues[this.name] = $(this).val(); });
    const targets = [];
    $('.invoice-row').each(function () {
        const row = $(this);
        if (!row.find('.js-select-invoice').is(':checked')) return;
        const source = String(row.find('input[name$="[source]"]').val() || 'INVOICE').toUpperCase();
        const sign = source === 'OPENING' ? parseInt(row.find('input[name$="[opening_sign]"]').val() || '1', 10) : 1;
        if (source !== 'INVOICE' && !(source === 'OPENING' && sign > 0)) return;
        const idxMatch = (row.find('.js-select-invoice').attr('name') || '').match(/^items\[(\d+)\]/);
        const pay = parseNumber(row.find('.js-pay-now').val());
        if (!idxMatch || pay <= 0) return;
        const key = source === 'OPENING' ? 'OPENING|' + String(row.data('opening-id'))
            : 'INVOICE|' + String(row.data('invoice-no')) + '|' + String(row.data('shipping-no'));
        const title = source === 'OPENING' ? 'Saldo Awal (+) #' + row.data('opening-id')
            : String(row.data('invoice-no')) + ' / ' + String(row.data('shipping-no'));
        targets.push({index: idxMatch[1], key, title, pay});
    });
    const returns = [];
    $('.return-use-row').each(function () {
        const row = $(this);
        if (!row.find('.js-select-return').is(':checked')) return;
        const match = (row.find('.js-select-return').attr('name') || '').match(/^returns\[(\d+)\]/);
        if (match) returns.push({index:match[1], id:String(row.data('return-id')), use:parseNumber(row.find('.js-return-use').val())});
    });
    const visible = targets.length > 0 && returns.length > 0;
    $('#returnAllocationSection').toggle(visible);
    const tbody = $('#returnAllocationRows').empty();
    if (!visible) return;
    returns.forEach(ret => targets.forEach(target => {
        const name = 'return_allocations[' + ret.index + '][' + target.index + ']';
        let value = '0,00';
        if (Object.prototype.hasOwnProperty.call(oldValues, name)) value = oldValues[name];
        else if (initialAllocationsPending && savedReturnAllocations[ret.id] && savedReturnAllocations[ret.id][target.key] !== undefined)
            value = formatRupiah(savedReturnAllocations[ret.id][target.key]);
        const tr = $('<tr>');
        $('<td>').text(ret.id).appendTo(tr);
        $('<td>').text(target.title).appendTo(tr);
        $('<td class="money">').text('Rp ' + formatRupiah(target.pay)).appendTo(tr);
        $('<td>').append($('<input>', {type:'text', class:'allocation-input js-return-allocation', name, value, autocomplete:'off'})).appendTo(tr);
        tbody.append(tr);
    }));
    initialAllocationsPending = false;
}
function validateReturnAllocations() {
    const amountByReturn = {}, amountByItem = {};
    let error = '';
    $('.js-return-allocation').each(function () {
        const match = this.name.match(/^return_allocations\[(\d+)\]\[(\d+)\]$/);
        if (!match) return;
        const val = parseNumber($(this).val());
        if (val < 0) error = 'Alokasi retur tidak boleh negatif.';
        amountByReturn[match[1]] = (amountByReturn[match[1]] || 0) + val;
        amountByItem[match[2]] = (amountByItem[match[2]] || 0) + val;
    });
    if ($('#returnAllocationSection').is(':visible')) {
        $('.return-use-row').each(function () {
            if (!$(this).find('.js-select-return').is(':checked')) return;
            const idx = ($(this).find('.js-select-return').attr('name') || '').match(/^returns\[(\d+)\]/);
            if (!idx) return;
            const wanted = parseNumber($(this).find('.js-return-use').val());
            if (Math.abs((amountByReturn[idx[1]] || 0) - wanted) > 0.01) error = 'Jumlah alokasi per Retur harus sama dengan nominal Dipakai Sekarang.';
        });
        $('.invoice-row').each(function () {
            if (!$(this).find('.js-select-invoice').is(':checked')) return;
            const idx = ($(this).find('.js-select-invoice').attr('name') || '').match(/^items\[(\d+)\]/);
            if (idx && (amountByItem[idx[1]] || 0) > parseNumber($(this).find('.js-pay-now').val()) + 0.01)
                error = 'Alokasi retur pada satu invoice melebihi Bayar Sekarang.';
        });
    }
    const warn = $('#returnAllocationWarning');
    if (error) warn.text(error).removeClass('warning-ok').addClass('warning-info').show();
    else warn.hide();
    return error;
}

function syncSelectedReturns() {

    let total=0, count=0, invalid=false; const ids=[];

    $('.return-use-row').each(function(){

        const row=$(this), checked=row.find('.js-select-return').is(':checked');

        if(!checked) return;

        const available=parseFloat(row.data('available'))||0;

        const used=parseNumber(row.find('.js-return-use').val());

        if(used<=0.01 || used>available+0.01) invalid=true;

        total += Math.max(used,0); count++; ids.push(String(row.data('return-id')||''));

    });

    $('#return_id').val(ids.filter(Boolean).join(','));

    $('#retur_invoice').val(total);

    $('#retur_amount_display').val((total>0.01?'- Rp ':'Rp ')+formatRupiah(total));

    $('#return_count_display').val(count+' retur');

    return {total,count,invalid,ids};

}



function selectedOpeningDirection() {

    let hasNegativeOpening = false;

    let hasPositiveDebt = false;



    $('.invoice-row').each(function () {

        const checkbox = $(this).find('.js-select-invoice');

        if (!checkbox.is(':checked')) return;



        const source = String(

            $(this).find('input[name$="[source]"]').val() || 'INVOICE'

        ).toUpperCase();



        if (source === 'CORRECTION') {
            hasNegativeOpening = true;
        } else if (source === 'OPENING') {
            const sign = parseInt(

                $(this).find('input[name$="[opening_sign]"]').val() || '1',

                10

            );

            if (sign < 0) {

                hasNegativeOpening = true;

            } else {

                hasPositiveDebt = true;

            }

        } else {

            hasPositiveDebt = true;

        }

    });



    /*

     * Saldo Awal (-) adalah kredit customer dan boleh digabung

     * dengan Invoice / Saldo Awal (+) sebagai pengurang piutang.

     */

    return {

        hasNegativeOpening,

        hasPositiveDebt,

        invalidMix: false

    };

}



function selectedSummary() {

    let total = 0;

    let payNowTotal = 0;

    let absolutePayNowTotal = 0;

    let count = 0;

    let invalidPayNow = false;

    let positiveTotal = 0;

    let creditTotal = 0;



    $('.invoice-row').each(function () {

        const $row = $(this);

        const checked = $row.find('.js-select-invoice').is(':checked');

        if (!checked) return;



        const sisa = parseFloat($row.data('sisa')) || 0;

        const payNow = parseNumber($row.find('.js-pay-now').val());



        const source = String(

            $row.find('input[name$="[source]"]').val() || 'INVOICE'

        ).toUpperCase();



        const openingSign = source === 'OPENING'

            ? parseInt(

                $row.find('input[name$="[opening_sign]"]').val() || '1',

                10

            )

            : 1;



        const isNegativeOpening =

            (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';



        if (isNegativeOpening) {

            total -= sisa;

            creditTotal += sisa;



            if (payNow > 0.01 || Math.abs(payNow) > sisa + 0.01) {

                invalidPayNow = true;

            }

        } else {

            total += sisa;

            positiveTotal += sisa;



            if (payNow < -0.01 || payNow > sisa + 0.01) {

                invalidPayNow = true;

            }

        }



        payNowTotal += payNow;

        absolutePayNowTotal += Math.abs(payNow);

        count++;

    });



    return {

        total,

        payNowTotal,

        absolutePayNowTotal,

        count,

        invalidPayNow,

        positiveTotal,

        creditTotal

    };

}



/*

 * Checkbox mengisi Bayar Sekarang sebesar seluruh sisa. Jika ada retur,

 * batasi otomatis nominal cash per baris agar Invoice = Retur menghasilkan

 * Bayar Sekarang Rp 0,00 dan tidak memicu validasi maksimum Rp 0,00.

 */

function capPayNowAfterReturn() {

    /*

     * Retur tidak mengubah nilai Bayar Sekarang.

     *

     * Bayar Sekarang = nilai piutang yang ingin diselesaikan.

     * Retur = salah satu komponen penyelesaian pembayaran.

     *

     * Contoh:

     * Sisa           : 940.000

     * Bayar Sekarang : 940.000

     * Retur          : 940.000

     * Cash/Transfer  : 0

     */

    return;

}



function syncCashFromPayNow() {

    const selected = selectedSummary();

    const saldo = parseFloat($('#saldo_titip').val()) || 0;

    const returAmount = parseFloat($('#retur_invoice').val()) || 0;



    /*

     * Bayar Sekarang adalah nilai piutang yang diselesaikan.

     * Retur terlebih dahulu menjadi komponen penyelesaian,

     * sisanya baru dibayar melalui Cash/Transfer atau Titip.

     */

    const returDipakai = Math.min(returAmount, Math.max(selected.payNowTotal, 0));

    const kebutuhanCashTitip = Math.max(

        selected.payNowTotal - returDipakai,

        0

    );



    if ($('#pakai_titip').is(':checked')) {

        const currentTitip = Math.min(

            parseNumber($('#nominal_titip').val()),

            saldo,

            kebutuhanCashTitip

        );



        $('#nominal_titip')

            .prop('disabled', false)

            .val(formatRupiah(currentTitip));



        $('#nominal_bayar').val(

            formatRupiah(Math.max(kebutuhanCashTitip - currentTitip, 0))

        );

    } else {

        $('#nominal_titip').prop('disabled', true).val('0,00');

        $('#nominal_bayar').val(formatRupiah(kebutuhanCashTitip));

    }

}



function checkNominal() {
    rebuildReturnAllocations();
    validateReturnAllocations();

    const selected = selectedSummary();

    const returAmount = parseFloat($('#retur_invoice').val()) || 0;

    /*

     * TOTAL SETELAH RETUR boleh negatif.

     * Contoh retur-only Rp940.000 tanpa tagihan:

     * 0 - 940.000 = -940.000

     */

    const target = selected.total - returAmount;

    const returDipakai = Math.min(returAmount, Math.max(selected.payNowTotal, 0));

    const kebutuhanCashTitip = Math.max(

        selected.payNowTotal - returDipakai,

        0

    );



    const saldoTitip = parseFloat($('#saldo_titip').val()) || 0;

    const cash = parseNumber($('#nominal_bayar').val());

    const titip = $('#pakai_titip').is(':checked')

        ? parseNumber($('#nominal_titip').val())

        : 0;

    const total = cash + titip;



    $('#selected_total').val(selected.total);

    $('#selected_total_display').val('Rp ' + formatRupiah(selected.total));

    $('#net_payable').val(target);

    $('#net_payable_display').val(formatSignedRupiah(target));

    $('#selected_count_label').text(selected.count + ' dipilih');

    const selectedReturnId = String($('#return_id').val() || '').trim();

    const transactionTotal =

        selected.count < 1 && selectedReturnId !== ''

            ? returAmount

            : total;



    // Tampilan saja: adjustment CREATE sudah diverifikasi oleh bkk_kayu_state().
    // Jangan menambah nominal_bayar, item OPENING, titip, atau nilai POST.
    const savedKayuAdjustment = <?= json_encode(($bkkKayuSpecial && $bkkKayuState['create']) ? (float)bkk_case('KAYU')['amount'] : 0.0) ?>;
    const savedKayuBaseTotal = <?= json_encode((float)($currentCash + $currentTitip)) ?>;
    const displayTotal = savedKayuAdjustment > 0
        ? savedKayuBaseTotal + savedKayuAdjustment
        : transactionTotal;
    $('#total_bayar_display').val('Rp ' + formatRupiah(displayTotal));



    const warning = $('#warningNominal');

    warning.removeClass('warning-danger warning-info warning-ok').hide();



    const direction = selectedOpeningDirection();



    if (selected.invalidPayNow) {

        warning.addClass('warning-danger')

            .html('Nilai Bayar Sekarang tidak sesuai arah saldo atau melebihi Sisa Sebelum Transaksi Ini.')

            .show();

        return;

    }



    if (titip > saldoTitip + 0.01) {

        warning.addClass('warning-danger')

            .html('Nominal titip melebihi saldo titip tersedia.')

            .show();

        return;

    }



    if (!(selected.positiveTotal <= 0.01 && $('.correction-row .js-select-invoice:checked').length > 0) &&
        selected.payNowTotal > selected.total + 0.01) {

        warning.addClass('warning-danger')

            .html(

                'Total Bayar Sekarang melebihi sisa tagihan terpilih. Maksimal: Rp ' +

                formatRupiah(selected.total)

            )

            .show();

        return;

    }



    if (Math.abs(total - kebutuhanCashTitip) > 0.01) {

        warning.addClass('warning-danger')

            .html(

                'Total Cash/Transfer + Titip harus sama dengan sisa pembayaran setelah Retur. ' +

                'Bayar Sekarang: Rp ' + formatRupiah(selected.payNowTotal) +

                ' | Retur: Rp ' + formatRupiah(returDipakai) +

                ' | Harus Cash/Titip: Rp ' + formatRupiah(kebutuhanCashTitip) +

                ' | Cash/Titip: Rp ' + formatRupiah(total)

            )

            .show();

        return;

    }



    if (selected.count < 1) return;



    const sisaSetelah = Math.max(selected.total - selected.payNowTotal, 0);

    if (sisaSetelah <= 0.01) {

        warning.addClass('warning-ok')

            .html('Pembayaran sesuai. Seluruh tagihan terpilih setelah Retur terselesaikan.')

            .show();

    } else {

        warning.addClass('warning-info')

            .html('Pembayaran parsial. Masih tersisa Rp ' + formatRupiah(sisaSetelah) + ' dari tagihan terpilih setelah Retur.')

            .show();

    }

}



$(document).ready(function () {

    if (typeof flatpickr !== 'undefined') {

        flatpickr('.js-date-picker', {

            dateFormat: 'd-M-Y',

            allowInput: true,

            disableMobile: true

        });

    }



    $('.js-select-invoice').on('change', function () {

        const $row = $(this).closest('.invoice-row');

        const $payNow = $row.find('.js-pay-now');

        const sisa = parseFloat($row.data('sisa')) || 0;



        if ($(this).is(':checked')) {

            $row.addClass('selected-row');

            $payNow.prop('disabled', false);



            const source = String(

                $row.find('input[name$="[source]"]').val() || 'INVOICE'

            ).toUpperCase();



            const openingSign = source === 'OPENING'

                ? parseInt(

                    $row.find('input[name$="[opening_sign]"]').val() || '1',

                    10

                )

                : 1;



            const isNegativeOpening =

                (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';



            if (Math.abs(parseNumber($payNow.val())) <= 0.01) {

                $payNow.val(

                    formatRupiah(isNegativeOpening ? -sisa : sisa)

                );

            }

        } else {

            $row.removeClass('selected-row');

            $payNow.val('0,00').prop('disabled', true);

        }



        capPayNowAfterReturn();

        syncCashFromPayNow();

        checkNominal();

    });



    $(document).on('input keyup', '.js-pay-now', function () {

        syncCashFromPayNow();

        checkNominal();

    });



    $(document).on('blur', '.js-pay-now', function () {

        const $row = $(this).closest('.invoice-row');

        const sisa = parseFloat($row.data('sisa')) || 0;

        let value = parseNumber($(this).val());



        const source = String(

            $row.find('input[name$="[source]"]').val() || 'INVOICE'

        ).toUpperCase();



        const openingSign = source === 'OPENING'

            ? parseInt(

                $row.find('input[name$="[opening_sign]"]').val() || '1',

                10

            )

            : 1;



        const isNegativeOpening =

            (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';



        if (isNegativeOpening) {

            if (value > 0) value = -value;

            if (Math.abs(value) > sisa) value = -sisa;

        } else {

            if (value < 0) value = 0;

            if (value > sisa) value = sisa;

        }



        $(this).val(formatRupiah(value));

        syncCashFromPayNow();

        checkNominal();

    });



    $(document).on('change', '.js-select-return', function(){

        const row=$(this).closest('.return-use-row');

        const input=row.find('.js-return-use');

        const available=parseFloat(row.data('available'))||0;

        if($(this).is(':checked')) { row.addClass('selected-row'); input.prop('disabled',false); if(parseNumber(input.val())<=0.01) input.val(formatRupiah(available)); }

        else { row.removeClass('selected-row'); input.prop('disabled',true).val('0,00'); }

        syncSelectedReturns(); syncCashFromPayNow(); checkNominal();

    });



    $(document).on('input keyup', '.js-return-use', function(){ syncSelectedReturns(); syncCashFromPayNow(); checkNominal(); });

    $(document).on('blur', '.js-return-use', function(){

        const row=$(this).closest('.return-use-row'); const available=parseFloat(row.data('available'))||0;

        let v=parseNumber($(this).val()); if(v<0)v=Math.abs(v); if(v>available)v=available;

        $(this).val(formatRupiah(v)); syncSelectedReturns(); syncCashFromPayNow(); checkNominal();

    });



    $('#pakai_titip').on('change', function () {

        const selected = selectedSummary();

        const saldo = parseFloat($('#saldo_titip').val()) || 0;

        const returAmount = parseFloat($('#retur_invoice').val()) || 0;

        const returDipakai = Math.min(returAmount, Math.max(selected.payNowTotal, 0));

        const kebutuhanCashTitip = Math.max(

            selected.payNowTotal - returDipakai,

            0

        );



        if ($(this).is(':checked')) {

            const useTitip = Math.min(saldo, kebutuhanCashTitip);

            $('#nominal_titip').prop('disabled', false).val(formatRupiah(useTitip));

            $('#nominal_bayar').val(formatRupiah(Math.max(kebutuhanCashTitip - useTitip, 0)));

        } else {

            $('#nominal_titip').prop('disabled', true).val('0,00');

            $('#nominal_bayar').val(formatRupiah(kebutuhanCashTitip));

        }

        checkNominal();

    });



    $(document).on('input keyup blur', '.js-return-allocation', validateReturnAllocations);
    $('#nominal_bayar,#nominal_titip').on('input keyup blur', checkNominal);



    $('#nominal_bayar,#nominal_titip').on('blur', function () {

        $(this).val(formatRupiah(parseNumber($(this).val())));

    });



    $('#keterangan').on('change', function () {

        if ($(this).val() === 'Cash') $('#bank_name').val('');

    });



    // Kirim nominal dari baris OPENING melalui field milik form khusus Kayu Mas.
    const kayuSpecialForm = document.getElementById('bkk-kayu-edit');
    if (kayuSpecialForm) {
        kayuSpecialForm.addEventListener('submit', function (event) {
            const source = document.getElementById('bkk-kayu-amount');
            const target = document.getElementById('bkk-kayu-requested');
            if (!source || !target) {
                event.preventDefault();
                alert('Input Bayar Sekarang Kayu Mas tidak ditemukan. Muat ulang halaman.');
                return;
            }
            target.value = source.value.trim();
        });
    }

    $('#formBayar').on('submit', function (e) {
        const special=document.getElementById('bkk-kayu-amount');
        if(special && parseNumber(special.value)!==32050030) { alert('Gunakan Update Penyesuaian Kayu Mas untuk nominal khusus.'); e.preventDefault(); return false; }


        const selected = selectedSummary();

        const saldo = parseFloat($('#saldo_titip').val()) || 0;

        const returAmount = parseFloat($('#retur_invoice').val()) || 0;

        const target = selected.total - returAmount;

        const returDipakai = Math.min(returAmount, Math.max(selected.payNowTotal, 0));

        const kebutuhanCashTitip = Math.max(

            selected.payNowTotal - returDipakai,

            0

        );

        const cash = parseNumber($('#nominal_bayar').val());

        const titip = $('#pakai_titip').is(':checked') ? parseNumber($('#nominal_titip').val()) : 0;

        const total = cash + titip;

        const selectedReturn = syncSelectedReturns();
        rebuildReturnAllocations();
        const allocationError = validateReturnAllocations();
        if (allocationError) { alert(allocationError); e.preventDefault(); return false; }

        const selectedReturnId = String($('#return_id').val() || '').trim();

        const direction = selectedOpeningDirection();



        if (selectedReturn.invalid) {

            alert('Nominal Retur yang dipakai harus lebih dari Rp 0,00 dan tidak boleh melebihi Sisa Retur.');

            e.preventDefault(); return false;

        }



        if (direction.hasNegativeOpening && titip > 0.01) {

            alert('Saldo Awal (-) / Kredit tidak boleh digabung dengan Titip Customer.');

            e.preventDefault(); return false;

        }



        if (selected.count < 1 && selectedReturnId === '') {

            alert('Minimal pilih Invoice/Shipping, Saldo Awal, Koreksi Invoice, atau Retur Customer.');

            e.preventDefault(); return false;

        }



        if (selected.invalidPayNow) {

            alert('Ada nilai Bayar Sekarang yang tidak valid, salah arah saldo, atau melebihi sisa.');

            e.preventDefault(); return false;

        }



        /*

         * Jangan memakai payNowTotal (signed/net) untuk menentukan apakah user

         * sudah mengisi Bayar Sekarang.

         *

         * Contoh valid:

         *   Invoice          +2.595.000

         *   Saldo Awal (-)   -2.595.000

         *   Net                       0

         *

         * Walaupun net = 0, kedua item benar-benar sedang diselesaikan.

         */

        if (

            selected.count > 0 &&

            selected.absolutePayNowTotal <= 0.01 &&

            selectedReturnId === ''

        ) {

            alert('Isi Bayar Sekarang minimal pada satu item.');

            e.preventDefault(); return false;

        }



        if (!(selected.positiveTotal <= 0.01 && $('.correction-row .js-select-invoice:checked').length > 0) &&
        selected.payNowTotal > selected.total + 0.01) {

            alert(

                'Total Bayar Sekarang tidak boleh melebihi sisa tagihan terpilih. Maksimal: Rp ' +

                formatRupiah(selected.total)

            );

            e.preventDefault(); return false;

        }



        if (titip > saldo + 0.01) {

            alert('Nominal titip melebihi saldo titip tersedia.');

            e.preventDefault(); return false;

        }



        if (Math.abs(total - kebutuhanCashTitip) > 0.01) {

            alert(

                'Total Cash/Transfer + Titip harus sama dengan sisa pembayaran setelah Retur. ' +

                'Bayar Sekarang: Rp ' + formatRupiah(selected.payNowTotal) +

                ' | Retur: Rp ' + formatRupiah(returDipakai) +

                ' | Harus Cash/Titip: Rp ' + formatRupiah(kebutuhanCashTitip)

            );

            e.preventDefault(); return false;

        }



        $('#nominal_bayar').val(cash);

        $('#nominal_titip').prop('disabled', false).val(titip);

        $('#return_id').prop('disabled', false);



        /* Hindari max_input_vars: hanya item terpilih yang dikirim. */

        $('.invoice-row').each(function () {

            const $row = $(this);

            if (!$row.find('.js-select-invoice').is(':checked')) {

                $row.find('input[name^="items["]').prop('disabled', true);

            } else {

                $row.find('.js-pay-now').prop('disabled', false);

            }

        });

        $('.js-pay-now').each(function () { $(this).val(String($(this).val() || '').replace(/\./g, '')); });

        $('.return-use-row').each(function(){

            const row=$(this), checked=row.find('.js-select-return').is(':checked');

            if(!checked) row.find('input[name^="returns["]').prop('disabled',true);

            else { row.find('input[name^="returns["]').prop('disabled',false); row.find('.js-return-use').val(parseNumber(row.find('.js-return-use').val())); }

        });



        return true;

    });



    syncSelectedReturns();

    checkNominal();

});

$(document).on('input', '.js-pay-now', function () {

    const $row = $(this).closest('.invoice-row');



    const source = String(

        $row.find('input[name$="[source]"]').val() || 'INVOICE'

    ).toUpperCase();



    const openingSign = source === 'OPENING'

        ? parseInt(

            $row.find('input[name$="[opening_sign]"]').val() || '1',

            10

        )

        : 1;



    const isNegativeOpening =

        (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';



    let value = String($(this).val() || '');

    let digits = value.replace(/\D/g, '');



    if (digits === '') {

        $(this).val(isNegativeOpening ? '-' : '');

        return;

    }



    let formatted = parseInt(digits, 10).toLocaleString('id-ID');



    if (isNegativeOpening) {

        formatted = '-' + formatted;

    }



    $(this).val(formatted);

});

</script>
