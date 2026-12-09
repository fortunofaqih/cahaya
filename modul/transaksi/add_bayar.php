<?php
// OTHER_CUSTOMER: tagihan tanpa Shipping menggunakan invoice_no dan shipping_no kosong pada pembayaran.
// Validasi tipe invoice di database; invoice normal tetap wajib memiliki Shipping.
/*
 * RULE NILAI RETUR CP-MCP:
 * - Retur CP-MCP memakai grand_total sebagai nominal kredit customer.
 * - Retur normal tetap memakai return_amount.
 */

// modul/transaksi/add_bayar.php
//
// CUT-OFF PIUTANG:
// - Cutoff resmi = 31-Jul-2026.
// - Invoice dengan invoice_date <= 31-Jul-2026 sudah masuk Opening Balance,
//   sehingga TIDAK boleh muncul sebagai pilihan Invoice baru di Add Bayar.
// - Invoice normal yang selectable mulai 01-Aug-2026.
// - Opening Balance / Titip mengikuti rule existing.
// - Retur <= 31-Jul-2026 sudah masuk Opening Balance dan tidak boleh dipilih lagi.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['username'])) {
    echo "<script>window.location.href='../../login.php';</script>";
    exit;
}

include __DIR__ . '/../../koneksi.php';


function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function formatDateDisplay($date) {
    if (empty($date) || $date === '0000-00-00') return '';
    $ts = strtotime($date);
    return $ts ? date('d-M-Y', $ts) : '';
}

function formatMoney($value) {
    $value = round((float)$value, 0, PHP_ROUND_HALF_UP);
    return number_format($value, 2, ',', '.');
}

function generateBayarNo($conn) {
    $prefix = 'B-';
    $sql = "
        SELECT bayar_no 
        FROM head_bayar 
        WHERE bayar_no LIKE 'B-%'
        ORDER BY CAST(SUBSTRING(bayar_no, 3) AS UNSIGNED) DESC
        LIMIT 1
    ";
    $res = mysqli_query($conn, $sql);
    $lastNumber = 0;

    if ($res && $row = mysqli_fetch_assoc($res)) {
        $lastNumber = (int)substr($row['bayar_no'], 2);
    }

    return $prefix . str_pad($lastNumber + 1, 9, '0', STR_PAD_LEFT);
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

$bayar_no = generateBayarNo($conn);

$shippings = [];

/*
 * Dropdown pembayaran dihitung per pasangan invoice_no + shipping_no.
 * Rule:
 * - Belum pernah dibayar: tampil.
 * - Sudah dibayar sebagian: tampil dengan sisa terbaru.
 * - Total pembayaran >= nilai shipping: tidak tampil.
 * - Retur yang sudah dipakai ikut mengurangi sisa efektif.
 * - Shipping/customer dengan sisa efektif <= Rp 0,01 tidak tampil.
 * - Invoice / Shipping yang mengandung string CP-MCP tidak boleh menjadi transaksi pembayaran.
 * - Retur customer tetap berdiri sendiri; referensi invoice/shipping asal retur tidak dipakai di UI.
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

        /*
         * Retur yang SUDAH BENAR-BENAR DIPAKAI pada detail_bayar.
         * Bukan seluruh retur yang kebetulan berasal dari invoice/shipping ini.
         */
        CASE
            WHEN src.shipping_count = 1
                THEN COALESCE(ret_used_invoice.return_amount, 0)
            ELSE COALESCE(ret_used_shipping.return_amount, 0)
        END AS retur_amount,

        CASE
            WHEN src.shipping_count = 1
                THEN COALESCE(inv_pay.total_paid_invoice, 0)
            ELSE COALESCE(pay_shipping.paid_amount, 0)
        END AS paid_amount,

        /*
         * SISA EFEKTIF:
         * Nilai resmi Shipping dari det_invoice
         * - Pembayaran aktual
         * - Retur yang sudah dipakai.
         *
         * sisa_after tidak lagi membatasi outstanding.
         * Semua nominal invoice/outstanding dibulatkan ke Rupiah penuh.
         * Tampilan tetap 2 digit desimal sehingga hasilnya selalu ,00.
         *
         * Invoice single-shipping:
         * pembayaran/retur legacy pada level invoice tetap ikut dihitung.
         *
         * Invoice multi-shipping:
         * pembayaran/retur dihitung khusus pasangan invoice + shipping.
         */
        ROUND(
            CASE
                WHEN src.shipping_count = 1
                    THEN GREATEST(
                        src.shipping_amount
                        - COALESCE(inv_pay.total_paid_invoice, 0)
                        - COALESCE(ret_used_invoice.return_amount, 0),
                        0
                    )
                ELSE GREATEST(
                    src.shipping_amount
                    - COALESCE(pay_shipping.paid_amount, 0)
                    - COALESCE(ret_used_shipping.return_amount, 0),
                    0
                )
            END,
            0
        ) AS sisa_shipping,

        COALESCE((
            SELECT SUM(ht.balance_amount)
            FROM head_titip ht
            WHERE ht.customer_id = src.customer_id
              AND ht.balance_amount > 0
        ), 0) AS saldo_titip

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

            /*
             * SOURCE OF TRUTH NILAI INVOICE:
             * det_invoice.total, fallback det_invoice.subtotal.
             * Save/Update Invoice sekarang bertanggung jawab memastikan
             * kedua nilai ini selalu sinkron dengan head_invoice.
             */
            ROUND(
                SUM(
                    CASE
                        WHEN COALESCE(di.total, 0) > 0
                            THEN COALESCE(di.total, 0)
                        ELSE COALESCE(di.subtotal, 0)
                    END
                ),
                0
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

        WHERE ((COALESCE(hi.invoice_type, 'NORMAL') <> 'OTHER_CUSTOMER' AND COALESCE(TRIM(di.shipping_no), '') <> '')
               OR (hi.invoice_type = 'OTHER_CUSTOMER' AND di.shipping_no IS NULL))

          /*
           * CUT-OFF 31-Jul-2026:
           * invoice Juli dan sebelumnya sudah tercakup di Opening Balance.
           * Karena itu invoice baru yang boleh dipilih mulai 01-Aug-2026.
           */
          AND hi.invoice_date >= '2026-08-01'

          /*
           * CP-MCP adalah dokumen internal untuk kebutuhan Sales Return,
           * bukan piutang normal yang boleh dipilih sebagai transaksi pembayaran.
           */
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

    /* Pembayaran modern per pasangan invoice + shipping. */
    LEFT JOIN
    (
        SELECT
            db.invoice_no,
            TRIM(db.shipping_no) AS shipping_no,
            SUM(COALESCE(db.bayar_amount, 0)) AS paid_amount
        FROM detail_bayar db
        WHERE COALESCE(TRIM(db.shipping_no), '') <> ''
        GROUP BY db.invoice_no, TRIM(db.shipping_no)
    ) pay_shipping
        ON pay_shipping.invoice_no = src.invoice_no
       AND pay_shipping.shipping_no = src.shipping_no

    /* Semua pembayaran invoice, termasuk legacy shipping_no kosong. */
    LEFT JOIN
    (
        SELECT
            db.invoice_no,
            SUM(COALESCE(db.bayar_amount, 0)) AS total_paid_invoice
        FROM detail_bayar db
        GROUP BY db.invoice_no
    ) inv_pay
        ON inv_pay.invoice_no = src.invoice_no

    /*
     * sisa_after tidak lagi dipakai sebagai source of truth outstanding.
     * Nilai resmi invoice berasal dari det_invoice, sedangkan outstanding
     * dihitung dari nilai invoice resmi - pembayaran aktual - retur terpakai.
     */

    /*
     * Retur yang sudah dipakai untuk pasangan invoice + shipping.
     * DISTINCT mencegah return_id yang sama terhitung dua kali
     * bila ada data historis duplikat.
     */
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
            WHERE COALESCE(TRIM(db.shipping_no), '') <> ''
              AND COALESCE(TRIM(db.return_id), '') <> ''
        ) used
        INNER JOIN head_retur_invoice hri
            ON TRIM(hri.return_id) = used.return_id
           AND LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
        GROUP BY used.invoice_no, used.shipping_no
    ) ret_used_shipping
        ON ret_used_shipping.invoice_no = src.invoice_no
       AND ret_used_shipping.shipping_no = src.shipping_no

    /*
     * Retur terpakai level invoice untuk kompatibilitas single-shipping legacy.
     */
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
            WHERE COALESCE(TRIM(db.return_id), '') <> ''
        ) used
        INNER JOIN head_retur_invoice hri
            ON TRIM(hri.return_id) = used.return_id
           AND LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
        GROUP BY used.invoice_no
    ) ret_used_invoice
        ON ret_used_invoice.invoice_no = src.invoice_no

    WHERE
        src.shipping_amount > 0
        AND UPPER(COALESCE(src.invoice_no, '')) NOT LIKE '%CP-MCP%'
        AND UPPER(COALESCE(src.shipping_no, '')) NOT LIKE '%CP-MCP%'
        AND ROUND(
            CASE
                WHEN src.shipping_count = 1
                    THEN GREATEST(
                        src.shipping_amount
                        - COALESCE(inv_pay.total_paid_invoice, 0)
                        - COALESCE(ret_used_invoice.return_amount, 0),
                        0
                    )
                ELSE GREATEST(
                    src.shipping_amount
                    - COALESCE(pay_shipping.paid_amount, 0)
                    - COALESCE(ret_used_shipping.return_amount, 0),
                    0
                )
            END,
            0
        ) > 0

    ORDER BY
        src.invoice_date DESC,
        src.shipping_date DESC,
        src.shipping_no DESC
";

$resShipping = mysqli_query($conn, $sqlShipping);
if (!$resShipping) {
    die('Query dropdown pembayaran gagal: ' . mysqli_error($conn));
}

while ($row = mysqli_fetch_assoc($resShipping)) {
    $shippings[] = $row;
}


/*
|--------------------------------------------------------------------------
| SALDO AWAL YANG MASIH BELUM NOL
|--------------------------------------------------------------------------
| opening_balance > 0 = piutang lama customer.
| opening_balance < 0 = kredit / lebih customer yang juga dapat diselesaikan.
|
| Nilai transaksi pembayaran/refund selalu diinput POSITIF.
| Sisa yang dapat diproses = ABS(opening_balance) - total settlement OPENING.
|--------------------------------------------------------------------------
*/
$openingBalances = [];

$sqlOpening = "
    SELECT
        cob.opening_id,
        cob.opening_date,
        cob.customer_id,
        COALESCE(NULLIF(TRIM(mc.customer), ''), cob.customer_name, '') AS customer_name,
        COALESCE(mc.address, '') AS customer_address,
        COALESCE(NULLIF(TRIM(mc.city), ''), cob.customer_city, '') AS customer_city,
        cob.opening_balance,

        CASE
            WHEN cob.opening_balance < 0 THEN 'KREDIT / LEBIH'
            ELSE 'PIUTANG'
        END AS opening_type,

        COALESCE((
            SELECT SUM(ABS(COALESCE(db.bayar_amount, 0)))
            FROM detail_bayar db
            WHERE db.payment_source = 'OPENING'
              AND db.opening_id = cob.opening_id
        ), 0) AS paid_amount,

        GREATEST(
            ABS(cob.opening_balance)
            - COALESCE((
                SELECT SUM(ABS(COALESCE(db2.bayar_amount, 0)))
                FROM detail_bayar db2
                WHERE db2.payment_source = 'OPENING'
                  AND db2.opening_id = cob.opening_id
            ), 0),
            0
        ) AS sisa_opening,

        COALESCE((
            SELECT SUM(ht.balance_amount)
            FROM head_titip ht
            WHERE ht.customer_id = cob.customer_id
              AND ht.balance_amount > 0
        ), 0) AS saldo_titip

    FROM customer_opening_balance cob
    LEFT JOIN m_customer mc
        ON mc.customer_id = cob.customer_id

    WHERE LOWER(COALESCE(cob.status, 'Active')) = 'active'
      AND ABS(cob.opening_balance) > 0.01

    HAVING sisa_opening > 0.01

    ORDER BY
        cob.opening_date ASC,
        cob.opening_id ASC
";

$resOpening = mysqli_query($conn, $sqlOpening);

if (!$resOpening) {
    die('Query saldo awal pembayaran gagal: ' . mysqli_error($conn));
}

while ($row = mysqli_fetch_assoc($resOpening)) {
    $openingBalances[] = $row;
}

/* KOREKSI INVOICE: kredit standalone, parsial, dan tidak boleh dipakai ganda. */
$corrections = [];
$sqlCorrections = "
    SELECT ic.correction_id, ic.correction_no, ic.correction_date,
           ic.customer_id, ic.category, ic.invoice_no, ic.shipping_no,
           ic.correction_amount,
           COALESCE(used.used_amount,0) AS used_amount,
           GREATEST(ROUND(ABS(ic.correction_amount),0) - COALESCE(used.used_amount,0),0) AS available_amount
    FROM invoice_correction ic
    LEFT JOIN (
        SELECT correction_id, SUM(ABS(bayar_amount)) AS used_amount
        FROM detail_bayar
        WHERE payment_source='CORRECTION' AND correction_id IS NOT NULL
        GROUP BY correction_id
    ) used ON used.correction_id = ic.correction_id
    WHERE LOWER(COALESCE(ic.status,'Active'))='active'
      AND ic.correction_date >= '2026-08-01'
      AND ic.correction_amount < 0
    HAVING available_amount > 0.01
    ORDER BY ic.correction_date ASC, ic.correction_id ASC
";
$resCorrections = mysqli_query($conn, $sqlCorrections);
while ($c = mysqli_fetch_assoc($resCorrections)) { $corrections[] = $c; }

/*
 * Daftar Retur aktif per customer - SUPPORT MULTI + PARSIAL.
 *
 * Rule Finance:
 * - Retur boleh dipilih lebih dari satu.
 * - Retur boleh dipakai sebagian.
 * - Sisa Retur boleh dipakai lagi pada pembayaran berikutnya.
 * - Retur selalu ditampilkan sebagai nilai NEGATIF, tetapi nilai yang
 *   disimpan pada perhitungan form memakai magnitudo positif.
 *
 * Kompatibilitas data lama:
 * - detail_bayar payment_source='RETURN' yang baru: pemakaian dihitung dari
 *   ABS(bayar_amount).
 * - link return_id lama pada detail non-RETURN dianggap sudah memakai retur
 *   secara penuh agar transaksi lama tidak tiba-tiba tersedia kembali.
 */
$returnsByCustomer = [];

$sqlReturnList = "
    SELECT
        src.*,
        GREATEST(src.effective_return_amount - src.used_amount, 0) AS available_amount
    FROM (
        SELECT
            hri.return_id,
            hri.return_date,
            hri.customer_id,
            hri.customer_name,
            hri.invoice_no,
            TRIM(hri.shipping_no) AS shipping_no,
            hri.return_amount,
            hri.grand_total,
            CASE
                WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'
                  OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'
                    THEN COALESCE(hri.grand_total, 0)
                ELSE COALESCE(hri.return_amount, 0)
            END AS effective_return_amount,
            CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM detail_bayar db_legacy
                    WHERE TRIM(COALESCE(db_legacy.return_id,'')) = TRIM(hri.return_id)
                      AND (
                            UPPER(COALESCE(NULLIF(TRIM(db_legacy.payment_source),''),'INVOICE')) <> 'RETURN'
                         OR ABS(COALESCE(db_legacy.bayar_amount,0)) <= 0.0001
                      )
                ) THEN
                    CASE
                        WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'
                          OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'
                            THEN COALESCE(hri.grand_total, 0)
                        ELSE COALESCE(hri.return_amount, 0)
                    END
                ELSE COALESCE((
                    SELECT SUM(ABS(COALESCE(db_used.bayar_amount,0)))
                    FROM detail_bayar db_used
                    WHERE TRIM(COALESCE(db_used.return_id,'')) = TRIM(hri.return_id)
                      AND UPPER(COALESCE(NULLIF(TRIM(db_used.payment_source),''),'INVOICE')) = 'RETURN'
                ),0)
            END AS used_amount,
            hri.reason_return,
            hri.remarks_return
        FROM head_retur_invoice hri
        WHERE LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
          AND COALESCE(hri.customer_id, '') <> ''
          AND hri.return_date >= '2026-08-01'
    ) src
    WHERE GREATEST(src.effective_return_amount - src.used_amount, 0) > 0.01
    ORDER BY src.return_date ASC, src.return_id ASC
";

$resReturnList = mysqli_query($conn, $sqlReturnList);
if (!$resReturnList) {
    die('Query daftar retur gagal: ' . mysqli_error($conn));
}
while ($ret = mysqli_fetch_assoc($resReturnList)) {
    $customerKey = trim((string)($ret['customer_id'] ?? ''));
    if ($customerKey === '') continue;
    if (!isset($returnsByCustomer[$customerKey])) $returnsByCustomer[$customerKey] = [];
    $returnsByCustomer[$customerKey][] = [
        'return_id' => (string)($ret['return_id'] ?? ''),
        'return_date' => (string)($ret['return_date'] ?? ''),
        'return_amount' => (float)($ret['effective_return_amount'] ?? 0),
        'used_amount' => (float)($ret['used_amount'] ?? 0),
        'available_amount' => (float)($ret['available_amount'] ?? 0),
        'reason_return' => (string)($ret['reason_return'] ?? ''),
    ];
}

/*
|--------------------------------------------------------------------------
| CUSTOMER YANG BOLEH DIPROSES
|--------------------------------------------------------------------------
| Customer muncul apabila:
| 1. punya invoice/shipping NON CP-MCP dengan sisa efektif > 0; ATAU
| 2. punya saldo awal positif/negatif yang masih belum nol; ATAU
| 3. punya Retur Customer aktif yang belum pernah dipakai.
|
| Jadi customer seperti SARMIN tetap muncul walaupun invoice/shipping yang
| tersisa hanya CP-MCP, selama masih mempunyai retur standalone.
|--------------------------------------------------------------------------
*/
$paymentCustomers = [];

/* Customer dari piutang normal NON CP-MCP. */
foreach ($shippings as $ship) {
    $cid = trim((string)($ship['customer_id'] ?? ''));

    if ($cid === '') {
        continue;
    }

    if (!isset($paymentCustomers[$cid])) {
        $paymentCustomers[$cid] = [
            'customer_id' => $cid,
            'customer_name' => (string)($ship['customer_name'] ?? ''),
            'customer_address' => (string)($ship['customer_address'] ?? ''),
            'customer_city' => (string)($ship['customer_city'] ?? ''),
            'saldo_titip' => (float)($ship['saldo_titip'] ?? 0),
        ];
    }
}


/* Customer dari saldo awal positif/negatif yang masih outstanding. */
foreach ($openingBalances as $opening) {
    $cid = trim((string)($opening['customer_id'] ?? ''));

    if ($cid === '') {
        continue;
    }

    if (!isset($paymentCustomers[$cid])) {
        $paymentCustomers[$cid] = [
            'customer_id' => $cid,
            'customer_name' => (string)($opening['customer_name'] ?? ''),
            'customer_address' => (string)($opening['customer_address'] ?? ''),
            'customer_city' => (string)($opening['customer_city'] ?? ''),
            'saldo_titip' => (float)($opening['saldo_titip'] ?? 0),
        ];
    } else {
        /*
         * Bila customer juga punya invoice, pastikan saldo titip terbaru
         * tetap terbaca.
         */
        $paymentCustomers[$cid]['saldo_titip'] = max(
            (float)($paymentCustomers[$cid]['saldo_titip'] ?? 0),
            (float)($opening['saldo_titip'] ?? 0)
        );
    }
}

/*
 * Tambahkan customer retur-only.
 * SELECT * dipakai agar tetap kompatibel bila nama kolom alamat berbeda.
 */
$stmtMasterCustomer = mysqli_prepare(
    $conn,
    "SELECT * FROM m_customer WHERE customer_id = ? LIMIT 1"
);

$stmtSaldoTitipCustomer = mysqli_prepare(
    $conn,
    "
    SELECT COALESCE(SUM(balance_amount), 0) AS saldo_titip
    FROM head_titip
    WHERE customer_id = ?
      AND balance_amount > 0
    "
);

foreach ($returnsByCustomer as $cid => $returnRows) {
    $cid = trim((string)$cid);

    if ($cid === '' || isset($paymentCustomers[$cid])) {
        continue;
    }

    $customerName = '';
    $customerAddress = '';
    $customerCity = '';
    $saldoTitip = 0.0;

    if ($stmtMasterCustomer) {
        mysqli_stmt_bind_param(
            $stmtMasterCustomer,
            's',
            $cid
        );

        mysqli_stmt_execute(
            $stmtMasterCustomer
        );

        $masterCustomer = mysqli_fetch_assoc(
            mysqli_stmt_get_result($stmtMasterCustomer)
        );

        if ($masterCustomer) {
            $customerName = (string)(
                $masterCustomer['customer']
                ?? $masterCustomer['customer_name']
                ?? ''
            );

            $customerAddress = (string)(
                $masterCustomer['address']
                ?? $masterCustomer['customer_address']
                ?? ''
            );

            $customerCity = (string)(
                $masterCustomer['city']
                ?? $masterCustomer['customer_city']
                ?? ''
            );
        }
    }

    /* Fallback nama dari head_retur_invoice. */
    if ($customerName === '') {
        $stmtRetName = mysqli_prepare(
            $conn,
            "
            SELECT customer_name
            FROM head_retur_invoice
            WHERE customer_id = ?
              AND LOWER(COALESCE(status, 'Open')) <> 'cancelled'
            ORDER BY return_date DESC
            LIMIT 1
            "
        );

        if ($stmtRetName) {
            mysqli_stmt_bind_param(
                $stmtRetName,
                's',
                $cid
            );

            mysqli_stmt_execute(
                $stmtRetName
            );

            $retNameRow = mysqli_fetch_assoc(
                mysqli_stmt_get_result($stmtRetName)
            );

            $customerName = (string)(
                $retNameRow['customer_name']
                ?? ''
            );

            mysqli_stmt_close(
                $stmtRetName
            );
        }
    }

    if ($stmtSaldoTitipCustomer) {
        mysqli_stmt_bind_param(
            $stmtSaldoTitipCustomer,
            's',
            $cid
        );

        mysqli_stmt_execute(
            $stmtSaldoTitipCustomer
        );

        $saldoRow = mysqli_fetch_assoc(
            mysqli_stmt_get_result($stmtSaldoTitipCustomer)
        );

        $saldoTitip = (float)(
            $saldoRow['saldo_titip']
            ?? 0
        );
    }

    $paymentCustomers[$cid] = [
        'customer_id' => $cid,
        'customer_name' => $customerName,
        'customer_address' => $customerAddress,
        'customer_city' => $customerCity,
        'saldo_titip' => $saldoTitip,
    ];
}

/* Customer yang hanya mempunyai Koreksi Invoice tetap dapat dipilih. */
foreach ($corrections as $correction) {
    $cid = trim((string)$correction['customer_id']);
    if ($cid === '' || isset($paymentCustomers[$cid])) continue;
    mysqli_stmt_bind_param($stmtMasterCustomer, 's', $cid);
    mysqli_stmt_execute($stmtMasterCustomer);
    $master = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtMasterCustomer));
    if (!$master) continue;
    mysqli_stmt_bind_param($stmtSaldoTitipCustomer, 's', $cid);
    mysqli_stmt_execute($stmtSaldoTitipCustomer);
    $titip = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSaldoTitipCustomer));
    $paymentCustomers[$cid] = [
        'customer_id' => $cid,
        'customer_name' => (string)($master['customer'] ?? ''),
        'customer_address' => (string)($master['address'] ?? ''),
        'customer_city' => (string)($master['city'] ?? ''),
        'saldo_titip' => (float)($titip['saldo_titip'] ?? 0)
    ];
}

if ($stmtMasterCustomer) {
    mysqli_stmt_close(
        $stmtMasterCustomer
    );
}

if ($stmtSaldoTitipCustomer) {
    mysqli_stmt_close(
        $stmtSaldoTitipCustomer
    );
}

/* KHUSUS SIGIT: daftar customer untuk panel adjustment non-kas. */
require_once __DIR__ . '/bayar_kredit_khusus.php';
$bkkSigit = false; $bkkSigitExisting = null; $bkkSigitError = '';
try {
    $bkkSigitMaster = bkk_one($conn, "SELECT customer_id, customer, address, city FROM m_customer WHERE customer_id='C0000029' AND COALESCE(is_active,'Checked')='Checked' LIMIT 1");
    if ($bkkSigitMaster) {
        $bkkSigitExisting = bkk_existing($conn,bkk_case('SIGIT'));
        $bkkSigit = !$bkkSigitExisting;
        if ($bkkSigit && !isset($paymentCustomers['C0000029'])) {
            $bkkSigitTitip=bkk_one($conn,"SELECT COALESCE(SUM(balance_amount),0) AS saldo FROM head_titip WHERE customer_id='C0000029' AND balance_amount>0");
            $paymentCustomers['C0000029'] = ['customer_id'=>'C0000029','customer_name'=>$bkkSigitMaster['customer'],'customer_address'=>$bkkSigitMaster['address'],'customer_city'=>$bkkSigitMaster['city'],'saldo_titip'=>(float)($bkkSigitTitip['saldo']??0)];
        }
    }
} catch (Throwable $e) { error_log('Panel Sigit: '.$e->getMessage()); $bkkSigit=false; }

$bkkKayuAvailable=false;
try {
    $bkkKayuState=bkk_kayu_state($conn);
    $bkkKayuAvailable=$bkkKayuState['create']&&!$bkkKayuState['settle']&&bkk_kayu_matches($conn);
    if($bkkKayuAvailable&&!isset($paymentCustomers['C0000035'])) {
        $m=bkk_one($conn,"SELECT customer,address,city FROM m_customer WHERE customer_id='C0000035' AND COALESCE(is_active,'Checked')='Checked'");
        if($m) { $t=bkk_one($conn,"SELECT COALESCE(SUM(balance_amount),0) AS v FROM head_titip WHERE customer_id='C0000035' AND balance_amount>0"); $paymentCustomers['C0000035']=['customer_id'=>'C0000035','customer_name'=>$m['customer'],'customer_address'=>$m['address'],'customer_city'=>$m['city'],'saldo_titip'=>(float)$t['v']]; }
    }
} catch(Throwable $e) {error_log($e->getMessage());$bkkKayuAvailable=false;}

uasort($paymentCustomers, function ($a, $b) {
    return strcasecmp(
        (string)($a['customer_name'] ?? ''),
        (string)($b['customer_name'] ?? '')
    );
});
?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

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
.warning-box{display:none;margin-top:6px;padding:7px;border-radius:3px;font-size:11px;font-weight:bold}
.warning-danger{display:block;background:#f8d7da;color:#842029;border:1px solid #f5c2c7}
.warning-info{display:block;background:#fff3cd;color:#664d03;border:1px solid #ffecb5}
.warning-ok{display:block;background:#d1e7dd;color:#0f5132;border:1px solid #badbcc}
.select2-container{width:100%!important;font-size:11px}
.select2-container--default .select2-selection--single{height:30px;border:1px solid #ced4da;border-radius:3px;display:flex;align-items:center}
.select2-container--default .select2-selection--single .select2-selection__rendered{line-height:28px;padding-left:8px;font-size:11px}
.select2-container--default .select2-selection--single .select2-selection__arrow{height:28px}
.invoice-table-wrap{overflow:auto;max-height:420px;border:1px solid #c9d5e2}
.invoice-pay-table{width:100%;min-width:1250px;border-collapse:collapse;font-size:10px}
.invoice-pay-table th{position:sticky;top:0;z-index:2;background:#e9ecef;color:#2b4c7e;border:1px solid #c0cddb;padding:6px 5px;white-space:nowrap;text-align:center}
.invoice-pay-table td{border:1px solid #d3d3d3;padding:5px;white-space:nowrap;vertical-align:middle}
.invoice-pay-table tbody tr:hover td{background:#f3f8ff}
.invoice-pay-table tbody tr.selected-row td{background:#eaf7ef}
.money{text-align:right;font-variant-numeric:tabular-nums}
.pay-now-input{width:115px!important;text-align:right;font-weight:700;color:#0f5132;background:#fff;border:1px solid #86b7a5!important}
.pay-now-input:disabled{background:#f1f3f5!important;color:#999;border-color:#ced4da!important}
.text-center{text-align:center}
.row-checkbox{width:16px;height:16px}
.return-select{min-width:210px}
.return-use-table{width:100%;border-collapse:collapse;font-size:10px}.return-use-table th,.return-use-table td{border:1px solid #d3d3d3;padding:5px}.return-use-table th{background:#e9ecef;color:#2b4c7e}.return-use-input{width:120px!important;text-align:right}.return-use-row.selected-row td{background:#fff3cd}
.summary-count{font-weight:800;color:#0d6efd}
.return-allocation-table{width:100%;border-collapse:collapse;font-size:10px}.return-allocation-table th,.return-allocation-table td{border:1px solid #d3d3d3;padding:6px}.return-allocation-table th{background:#e9ecef;color:#2b4c7e}.allocation-input{width:120px!important;text-align:right;font-weight:700}.allocation-note{font-size:11px;color:#665200;margin-top:7px}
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
        Add Pembayaran Multi Invoice
    </h5>
    <a class="btn-vs btn-secondary" href="index.php?page=pembayaran">
        <span class="app-icon"><?= appIcon('back') ?></span>
        Kembali
    </a>
</div>

<?php if($bkkSigit): ?>
<?php bkk_panel('SIGIT',$bkkSigitExisting,$bkkSigitError); ?>
<script>
document.addEventListener('DOMContentLoaded',function(){
    const sel=document.getElementById('customer_selector'), panel=document.getElementById('bkk-panel');
    if(!sel||!panel)return;
    const sync=()=>{panel.hidden=sel.value!=='C0000029';};
    sel.addEventListener('change',sync);
    if(window.jQuery)window.jQuery(sel).on('change',sync);
    sync();
});
</script>
<?php endif; ?>
<?php if($bkkKayuAvailable): bkk_kayu_form('settle',$bkkKayuState); ?>
<script>document.addEventListener('DOMContentLoaded',function(){const s=document.getElementById('customer_selector'),p=document.getElementById('bkk-kayu-add-panel');if(!s||!p)return;const sync=()=>p.hidden=s.value!=='C0000035';s.addEventListener('change',sync);if(window.jQuery)window.jQuery(s).on('change',sync);sync();});</script>
<?php endif; ?>
<form method="POST" action="modul/transaksi/save_bayar.php" id="formBayar">
<div class="form-card">

    <div class="form-section">
        <div class="form-section-title">1. Customer & Payment Header</div>
        <div class="form-section-body">
            <div class="form-grid-3">
                <div class="ff">
                    <label>Customer</label>
                    <select id="customer_selector" class="select2-customer" required>
                        <option value="">-- Pilih Customer --</option>
                        <?php foreach ($paymentCustomers as $cust): ?>
                            <option
                                value="<?= h($cust['customer_id']) ?>"
                                data-customer-name="<?= h($cust['customer_name']) ?>"
                                data-customer-address="<?= h($cust['customer_address']) ?>"
                                data-customer-city="<?= h($cust['customer_city']) ?>"
                                data-saldo-titip="<?= h($cust['saldo_titip']) ?>">
                                <?= h($cust['customer_id'] . ' | ' . $cust['customer_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <input type="hidden" name="customer_id" id="customer_id">
                    <input type="hidden" name="customer_name" id="customer_name">
                    <input type="hidden" name="customer_address" id="customer_address">
                    <input type="hidden" name="customer_city" id="customer_city">
                </div>

                <div class="ff">
                    <label>No. Bayar</label>
                    <input type="text" name="bayar_no" value="<?= h($bayar_no) ?>" class="readonly-highlight" readonly>
                </div>

                <div class="ff">
                    <label><span class="app-icon"><?= appIcon('calendar') ?></span> Tanggal Bayar</label>
                    <input type="text" name="bayar_date" class="js-date-picker"
                           value="<?= h(date('d-M-Y')) ?>" autocomplete="off" required>
                </div>
            </div>

            <div class="form-grid-2" style="margin-top:10px;">
                <div class="ff">
                    <label>Nama Customer</label>
                    <input type="text" id="customer_name_display" class="readonly-highlight" readonly>
                </div>
                <div class="ff">
                    <label>Customer City</label>
                    <input type="text" id="customer_city_display" class="readonly-highlight" readonly>
                </div>
                <div class="ff field-full">
                    <label>Customer Address</label>
                    <textarea id="customer_address_display" rows="2" readonly></textarea>
                </div>
            </div>
        </div>
    </div>

    <div class="form-section">
        <div class="form-section-title">
            2. Pilih Piutang yang Dibayar
            <span class="summary-count" id="selected_count_label" style="float:right;">0 dipilih</span>
        </div>
        <div class="form-section-body">
            <div class="invoice-table-wrap">
                <table class="invoice-pay-table">
                    <thead>
                        <tr>
                            <th style="width:42px;">Pilih</th>
                            <th>Sumber</th>
                            <th>Invoice No.</th>
                            <th>Invoice Date</th>
                            <th>Shipping No.</th>
                            <th>Shipping Date</th>
                            <th>Nilai Shipping</th>
                            <th>Sudah Dibayar</th>
                            <th>Sisa</th>
                            <th>Bayar Sekarang</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($shippings as $i => $ship): ?>
                        <tr class="invoice-row"
                            data-customer-id="<?= h($ship['customer_id']) ?>"
                            data-sisa="<?= h($ship['sisa_shipping']) ?>"
                            data-invoice-no="<?= h($ship['invoice_no']) ?>"
                            data-shipping-no="<?= h($ship['shipping_no']) ?>"
                            style="display:none;">
                            <td class="text-center">
                                <input type="checkbox"
                                       class="row-checkbox js-select-invoice"
                                       name="items[<?= $i ?>][selected]"
                                       value="1">

                                <input type="hidden" name="items[<?= $i ?>][source]" value="INVOICE">
                                <input type="hidden" name="items[<?= $i ?>][opening_id]" value="">
                                <input type="hidden" name="items[<?= $i ?>][invoice_no]" value="<?= h($ship['invoice_no']) ?>">
                                <input type="hidden" name="items[<?= $i ?>][invoice_date]" value="<?= h($ship['invoice_date']) ?>">
                                <input type="hidden" name="items[<?= $i ?>][shipping_no]" value="<?= h($ship['shipping_no']) ?>">
                                <input type="hidden" name="items[<?= $i ?>][shipping_date]" value="<?= h($ship['shipping_date']) ?>">
                                <input type="hidden" name="items[<?= $i ?>][invoice_amount]" value="<?= h($ship['shipping_amount']) ?>">
                                <input type="hidden" name="items[<?= $i ?>][sisa_before]" value="<?= h($ship['sisa_shipping']) ?>">
                            </td>
                            <td><strong><?= $ship['shipping_no'] === '' ? 'OTHER CUSTOMER - BUY RETUR' : 'INVOICE' ?></strong></td>
                            <td><?= h($ship['invoice_no']) ?></td>
                            <td><?= h(formatDateDisplay($ship['invoice_date'])) ?></td>
                            <td><?= h($ship['shipping_no'] === '' ? '-' : $ship['shipping_no']) ?></td>
                            <td><?= h(formatDateDisplay($ship['shipping_date'])) ?></td>
                            <td class="money">Rp <?= h(formatMoney($ship['shipping_amount'])) ?></td>
                            <td class="money">Rp <?= h(formatMoney($ship['paid_amount'])) ?></td>
                            <td class="money"><strong>Rp <?= h(formatMoney($ship['sisa_shipping'])) ?></strong></td>
                            <td class="money">
                                <input type="text"
                                       class="pay-now-input js-pay-now"
                                       name="items[<?= $i ?>][pay_now]"
                                       value="0,00"
                                       autocomplete="off"
                                       disabled>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php $openingIndexBase = count($shippings); ?>
                    <?php foreach ($openingBalances as $j => $opening): ?>
                        <?php $itemIndex = $openingIndexBase + $j; ?>
                        <tr class="invoice-row opening-row"
                            data-customer-id="<?= h($opening['customer_id']) ?>"
                            data-sisa="<?= h($opening['sisa_opening']) ?>"
                            data-opening-id="<?= h($opening['opening_id']) ?>"
                            data-opening-sign="<?= ((float)$opening['opening_balance'] < 0) ? '-1' : '1' ?>"
                            style="display:none;">
                            <td class="text-center">
                                <input type="checkbox"
                                       class="row-checkbox js-select-invoice"
                                       name="items[<?= $itemIndex ?>][selected]"
                                       value="1">

                                <input type="hidden" name="items[<?= $itemIndex ?>][source]" value="OPENING">
                                <input type="hidden" name="items[<?= $itemIndex ?>][opening_id]" value="<?= h($opening['opening_id']) ?>">
                                <input type="hidden" name="items[<?= $itemIndex ?>][opening_sign]" value="<?= ((float)$opening['opening_balance'] < 0) ? '-1' : '1' ?>">
                                <input type="hidden" name="items[<?= $itemIndex ?>][invoice_no]" value="">
                                <input type="hidden" name="items[<?= $itemIndex ?>][invoice_date]" value="<?= h($opening['opening_date']) ?>">
                                <input type="hidden" name="items[<?= $itemIndex ?>][shipping_no]" value="">
                                <input type="hidden" name="items[<?= $itemIndex ?>][shipping_date]" value="">
                                <input type="hidden" name="items[<?= $itemIndex ?>][invoice_amount]" value="<?= h($opening['opening_balance']) ?>">
                                <input type="hidden" name="items[<?= $itemIndex ?>][sisa_before]" value="<?= h($opening['sisa_opening']) ?>">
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
                            <td class="money">Rp <?= h(formatMoney($opening['paid_amount'])) ?></td>
                            <td class="money">
                                <strong>
                                    <?= ((float)$opening['opening_balance'] < 0) ? '- ' : '' ?>Rp <?= h(formatMoney($opening['sisa_opening'])) ?>
                                </strong>
                            </td>
                            <td class="money">
                                <input type="text"
                                       class="pay-now-input js-pay-now"
                                       name="items[<?= $itemIndex ?>][pay_now]"
                                       value="0,00"
                                       autocomplete="off"
                                       disabled>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php $correctionIndexBase = count($shippings) + count($openingBalances); ?>
                    <?php foreach ($corrections as $k => $correction): ?>
                        <?php $itemIndex = $correctionIndexBase + $k; ?>
                        <tr class="invoice-row correction-row"
                            data-customer-id="<?= h($correction['customer_id']) ?>"
                            data-sisa="<?= h($correction['available_amount']) ?>"
                            style="display:none;">
                            <td class="text-center">
                                <input type="checkbox" class="row-checkbox js-select-invoice"
                                    name="items[<?= $itemIndex ?>][selected]" value="1">
                                <input type="hidden" name="items[<?= $itemIndex ?>][source]" value="CORRECTION">
                                <input type="hidden" name="items[<?= $itemIndex ?>][correction_id]" value="<?= (int)$correction['correction_id'] ?>">
                            </td>
                            <td><strong>KOREKSI (-)</strong></td>
                            <td><?= h($correction['correction_no']) ?></td>
                            <td><?= h(formatDateDisplay($correction['correction_date'])) ?></td>
                            <td><?= h($correction['shipping_no'] ?: '-') ?></td>
                            <td>-</td>
                            <td class="money">- Rp <?= h(formatMoney(abs((float)$correction['correction_amount']))) ?></td>
                            <td class="money">Rp <?= h(formatMoney($correction['used_amount'])) ?></td>
                            <td class="money">- Rp <?= h(formatMoney($correction['available_amount'])) ?></td>
                            <td class="money">
                                <input type="text" class="pay-now-input js-pay-now"
                                    name="items[<?= $itemIndex ?>][pay_now]"
                                    value="0,00" autocomplete="off" disabled>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div id="noInvoiceMessage" style="padding:12px;text-align:center;color:#777;">
                Pilih customer untuk melihat invoice/shipping yang masih dapat dibayar.
            </div>
        </div>
    </div>

    <div class="form-section">
        <div class="form-section-title">3. Retur Customer (Opsional - Bisa Multi & Parsial)</div>
        <div class="form-section-body">
            <!-- Hidden compatibility state untuk kalkulasi existing. -->
            <input type="hidden" name="return_id" id="return_id" value="">
            <input type="hidden" name="retur_invoice" id="retur_invoice" value="0">

            <div class="invoice-table-wrap" style="max-height:280px;">
                <table class="return-use-table">
                    <thead>
                        <tr>
                            <th style="width:42px;">Pilih</th>
                            <th>No. Retur</th>
                            <th>Tanggal</th>
                            <th>Nilai Retur</th>
                            <th>Sudah Dipakai</th>
                            <th>Sisa Retur</th>
                            <th>Dipakai Sekarang</th>
                            <th>Alasan</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $returnFormIndex = 0; ?>
                    <?php foreach ($returnsByCustomer as $retCustomerId => $retRows): ?>
                        <?php foreach ($retRows as $ret): ?>
                            <tr class="return-use-row"
                                data-customer-id="<?= h($retCustomerId) ?>"
                                data-return-id="<?= h($ret['return_id']) ?>"
                                data-available="<?= h($ret['available_amount']) ?>"
                                style="display:none;">
                                <td class="text-center">
                                    <input type="checkbox"
                                           class="row-checkbox js-select-return"
                                           name="returns[<?= $returnFormIndex ?>][selected]"
                                           value="1">
                                    <input type="hidden" name="returns[<?= $returnFormIndex ?>][return_id]" value="<?= h($ret['return_id']) ?>">
                                </td>
                                <td><strong><?= h($ret['return_id']) ?></strong></td>
                                <td class="text-center"><?= h(formatDateDisplay($ret['return_date'])) ?></td>
                                <td class="money text-retur">- Rp <?= h(formatMoney($ret['return_amount'])) ?></td>
                                <td class="money">Rp <?= h(formatMoney($ret['used_amount'])) ?></td>
                                <td class="money"><strong>Rp <?= h(formatMoney($ret['available_amount'])) ?></strong></td>
                                <td class="money">
                                    <input type="text"
                                           class="return-use-input js-return-use"
                                           name="returns[<?= $returnFormIndex ?>][use_amount]"
                                           value="0,00"
                                           autocomplete="off"
                                           disabled>
                                </td>
                                <td><?= h($ret['reason_return']) ?></td>
                            </tr>
                            <?php $returnFormIndex++; ?>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="form-grid-2" style="margin-top:10px;">
                <div class="ff">
                    <label>Total Nilai Retur Terpilih</label>
                    <input type="text" id="retur_amount_display" class="readonly-highlight" value="Rp 0,00" readonly>
                </div>
                <div class="ff">
                    <label>Jumlah Retur Dipilih</label>
                    <input type="text" id="return_count_display" class="readonly-highlight" value="0 retur" readonly>
                </div>
                <div class="ff field-full">
                    <div id="returnInfo" class="warning-box warning-info" style="display:none;"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="form-section" id="returnAllocationSection" style="display:none;">
        <div class="form-section-title">Alokasi Retur ke Invoice / Saldo Awal (+) (Sesuai Sales / Customer)</div>
        <div class="form-section-body">
            <p class="allocation-note">Wajib tentukan nominal retur untuk masing-masing invoice. Total alokasi tiap retur harus sama dengan <strong>Dipakai Sekarang</strong>; alokasi pada invoice tidak boleh melebihi <strong>Bayar Sekarang</strong>. Kolom ini hanya muncul apabila ada retur dan piutang positif yang dipilih.</p>
            <div class="invoice-table-wrap" style="max-height:300px;">
                <table class="return-allocation-table"><thead><tr><th>No. Retur</th><th>Invoice / Shipping Tujuan</th><th>Bayar Sekarang</th><th>Alokasi Retur</th></tr></thead><tbody id="returnAllocationRows"></tbody></table>
            </div>
            <div id="returnAllocationWarning" class="warning-box warning-info"></div>
        </div>
    </div>

    <div class="form-section">
        <div class="form-section-title">4. Perhitungan Pembayaran</div>
        <div class="form-section-body">
            <div class="form-grid-4">
                <div class="ff">
                    <label>Total Tagihan Terpilih</label>
                    <input type="text" id="selected_total_display" class="readonly-highlight" readonly>
                    <input type="hidden" name="selected_total" id="selected_total" value="0">
                </div>

                <div class="ff">
                    <label>Total Setelah Retur</label>
                    <input type="text" id="net_payable_display" class="payment-summary-input" readonly>
                    <input type="hidden" name="net_payable" id="net_payable" value="0">
                </div>

                <div class="ff">
                    <label>Jumlah Titip Uang</label>
                    <input type="text" id="saldo_titip_display" class="readonly-highlight" readonly>
                    <input type="hidden" name="saldo_titip" id="saldo_titip" value="0">
                </div>

                <div class="ff">
                    <label>Pakai Titip Uang</label>
                    <div class="checkbox-line">
                        <input type="checkbox" name="pakai_titip" id="pakai_titip" value="1">
                        <span>Gunakan titip uang customer</span>
                    </div>
                </div>

                <div class="ff">
                    <label>Nominal Titip yang Dipakai</label>
                    <input type="text" name="nominal_titip" id="nominal_titip"
                           value="0,00" autocomplete="off" disabled>
                </div>

                <div class="ff">
                    <label>Nominal Bayar Cash / Transfer</label>
                    <input type="text" name="nominal_bayar" id="nominal_bayar"
                           value="0,00" autocomplete="off" required>
                </div>

                <div class="ff">
                    <label>Total Bayar</label>
                    <input type="text" id="total_bayar_display"
                           class="payment-summary-input" readonly>
                </div>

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
                        <option value="Cash">Cash</option>
                        <option value="Transfer">Transfer</option>
                        <option value="Retur">Retur / Cross-check</option>
                    </select>
                </div>

                <div class="ff">
                    <label>Nama Bank</label>
                    <input type="text" name="bank_name" id="bank_name"
                           placeholder="Contoh: BCA / Mandiri / BRI">
                </div>

                <div class="ff field-full">
                    <label>Remarks</label>
                    <textarea name="remarks" rows="3"></textarea>
                </div>
            </div>
        </div>
    </div>

    <div style="margin-top:12px;display:flex;gap:6px;justify-content:flex-end;">
        <a href="index.php?page=pembayaran" class="btn-vs btn-secondary">
            <span class="app-icon"><?= appIcon('back') ?></span>
            Batal
        </a>
        <button type="submit" class="btn-vs btn-success">
            <span class="app-icon"><?= appIcon('save') ?></span>
            Save Pembayaran
        </button>
    </div>

</div>
</form>
</div>

<script>
const returnsByCustomer = <?= json_encode(
    $returnsByCustomer,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) ?>;

function parseNumber(value) {
    value = String(value || '').replace(/[^0-9,-]/g, '');
    value = value.replace(/\./g, '').replace(',', '.');
    return parseFloat(value) || 0;
}

function formatRupiah(value) {
    value = Math.round(parseFloat(value) || 0);

    return value.toLocaleString('id-ID', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

function formatSignedRupiah(value) {
    value = Math.round(parseFloat(value) || 0);

    if (value < 0) {
        return '- Rp ' + formatRupiah(Math.abs(value));
    }

    return 'Rp ' + formatRupiah(value);
}

function getSelectedOpeningDirection() {
    let hasNegativeOpening = false;
    let hasPositiveDebt = false;

    $('.invoice-row:visible').each(function () {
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
     * Saldo Awal (-) adalah kredit customer.
     * Kredit BOLEH digabung dengan Invoice / Saldo Awal (+)
     * karena fungsinya memang mengurangi piutang.
     */
    return {
        hasNegativeOpening,
        hasPositiveDebt,
        invalidMix: false
    };
}

function getSelectedTotal() {
    let total = 0;
    let payNowTotal = 0;
    let absolutePayNowTotal = 0;
    let count = 0;
    let invalidPayNow = false;
    let positiveTotal = 0;
    let creditTotal = 0;

    $('.invoice-row:visible').each(function () {
        const row = $(this);
        const checkbox = row.find('.js-select-invoice');

        if (!checkbox.is(':checked')) return;

        const sisa = parseFloat(row.data('sisa')) || 0;
        const payNow = parseNumber(row.find('.js-pay-now').val());

        const source = String(
            row.find('input[name$="[source]"]').val() || 'INVOICE'
        ).toUpperCase();

        const openingSign = source === 'OPENING'
            ? parseInt(
                row.find('input[name$="[opening_sign]"]').val() || '1',
                10
            )
            : 1;

        const isNegativeOpening =
            (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';

        /*
         * PENTING:
         * sisa_opening dari SQL tetap berupa ABS/magnitudo agar kompatibel
         * dengan settlement existing. Tanda minus dikembalikan di sini.
         */
        const signedSisa = isNegativeOpening ? -sisa : sisa;

        total += signedSisa;
        payNowTotal += payNow;
        absolutePayNowTotal += Math.abs(payNow);
        count++;

        if (isNegativeOpening) {
            creditTotal += sisa;

            /*
             * Kredit wajib bernilai <= 0 dan tidak boleh lebih besar
             * daripada sisa kreditnya.
             */
            if (payNow > 0.01 || Math.abs(payNow) > sisa + 0.01) {
                invalidPayNow = true;
            }
        } else {
            positiveTotal += sisa;

            if (payNow < -0.01 || payNow > sisa + 0.01) {
                invalidPayNow = true;
            }
        }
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
 * Retur TIDAK mengubah nilai Bayar Sekarang.
 * Bayar Sekarang = nilai piutang yang ingin diselesaikan.
 * Retur = salah satu komponen penyelesaian atas nilai tersebut.
 */
function capPayNowAfterReturn() {
    return;
}

function rebuildReturnAllocations() {
    const oldValues = {};
    $('.js-return-allocation').each(function () { oldValues[$(this).attr('name')] = $(this).val(); });
    const targets = [];
    $('.invoice-row:visible').each(function () {
        const row = $(this);
        if (!row.find('.js-select-invoice').is(':checked')) return;
        const source = String(row.find('input[name$="[source]"]').val() || 'INVOICE').toUpperCase();
        const sign = source === 'OPENING' ? parseInt(row.find('input[name$="[opening_sign]"]').val() || '1', 10) : 1;
        if (source !== 'INVOICE' && !(source === 'OPENING' && sign > 0)) return;
        const pay = parseNumber(row.find('.js-pay-now').val());
        const id = row.find('.js-select-invoice').attr('name').match(/^items\[(\d+)\]/);
        if (!id || pay <= 0) return;
        const title = source === 'OPENING' ? 'Saldo Awal (+) #' + row.data('opening-id') : (String(row.data('invoice-no')) + ' / ' + String(row.data('shipping-no')));
        targets.push({index:id[1], title, pay});
    });
    const returns = [];
    $('.return-use-row:visible').each(function () {
        const row = $(this);
        if (!row.find('.js-select-return').is(':checked')) return;
        const match = row.find('.js-select-return').attr('name').match(/^returns\[(\d+)\]/);
        if (match) returns.push({index:match[1], title:row.data('return-id'), use:parseNumber(row.find('.js-return-use').val())});
    });
    const enabled = returns.length > 0 && targets.length > 0;
    $('#returnAllocationSection').toggle(enabled);
    const tbody = $('#returnAllocationRows').empty();
    if (!enabled) return;
    returns.forEach(ret => targets.forEach(target => {
        const name = 'return_allocations[' + ret.index + '][' + target.index + ']';
        const value = Object.prototype.hasOwnProperty.call(oldValues, name) ? oldValues[name] : '0,00';
        const tr = $('<tr>');
        $('<td>').text(String(ret.title)).appendTo(tr);
        $('<td>').text(target.title).appendTo(tr);
        $('<td class="money">').text('Rp ' + formatRupiah(target.pay)).appendTo(tr);
        $('<td>').append($('<input>', {type:'text', class:'allocation-input js-return-allocation', name, value, autocomplete:'off'})).appendTo(tr);
        tbody.append(tr);
    }));
}
function validateReturnAllocations() {
    const amountByReturn = {};
    const amountByItem = {};
    $('.js-return-allocation').each(function () {
        const match = this.name.match(/^return_allocations\[(\d+)\]\[(\d+)\]$/);
        if (!match) return;
        const val = parseNumber($(this).val());
        amountByReturn[match[1]] = (amountByReturn[match[1]] || 0) + val;
        amountByItem[match[2]] = (amountByItem[match[2]] || 0) + val;
    });
    let error = '';
    if ($('#returnAllocationSection').is(':visible')) {
        $('.return-use-row:visible').each(function () {
            if (!$(this).find('.js-select-return').is(':checked')) return;
            const idx = $(this).find('.js-select-return').attr('name').match(/^returns\[(\d+)\]/)[1];
            const wanted = parseNumber($(this).find('.js-return-use').val());
            if (Math.abs((amountByReturn[idx] || 0) - wanted) > 0.01) error = 'Jumlah alokasi per Retur harus sama dengan nominal Dipakai Sekarang.';
        });
        $('.invoice-row:visible').each(function () {
            if (!$(this).find('.js-select-invoice').is(':checked')) return;
            const idx = $(this).find('.js-select-invoice').attr('name').match(/^items\[(\d+)\]/)[1];
            if ((amountByItem[idx] || 0) > parseNumber($(this).find('.js-pay-now').val()) + 0.01) error = 'Alokasi retur pada satu invoice melebihi Bayar Sekarang.';
        });
    }
    const warn = $('#returnAllocationWarning');
    if (error) warn.text(error).removeClass('warning-ok').addClass('warning-info').show();
    else warn.hide();
    return error;
}
function refreshPaymentCalculation(resetCash = true) {
    rebuildReturnAllocations();
    const selected = getSelectedTotal();
    const direction = getSelectedOpeningDirection();

    if (direction.hasNegativeOpening) {
        /*
         * Saldo Awal (-) / Kredit BOLEH digabung dengan Retur Customer.
         * Titip tetap tidak boleh digabung dengan Saldo Awal (-).
         */
        $('#pakai_titip').prop('checked', false).prop('disabled', true);
        $('#nominal_titip').prop('disabled', true).val('0,00');

        $('#return_id').prop('disabled', false);
        $('.return-use-row:visible .js-select-return').prop('disabled', false);
    } else {
        $('#pakai_titip').prop('disabled', false);
        $('#return_id').prop('disabled', false);
        $('.return-use-row:visible .js-select-return').prop('disabled', false);
    }

    const saldoTitip = parseFloat($('#saldo_titip').val()) || 0;
    const returAmount = parseFloat($('#retur_invoice').val()) || 0;
    /*
     * TOTAL SETELAH RETUR boleh negatif.
     * Contoh retur-only Rp940.000 tanpa tagihan:
     * 0 - 940.000 = -940.000
     * Nilai negatif adalah kredit customer, bukan Cash/Transfer negatif.
     */
    const netPayable = selected.total - returAmount;

    $('#selected_total').val(selected.total);
    $('#selected_total_display').val('Rp ' + formatRupiah(selected.total));

    $('#net_payable').val(netPayable);
    $('#net_payable_display').val(formatSignedRupiah(netPayable));

    $('#selected_count_label').text(selected.count + ' dipilih');

    if (resetCash) {
        const paymentRequested = selected.payNowTotal;
        const returDipakai = Math.min(returAmount, Math.max(paymentRequested, 0));
        const kebutuhanCashTitip = Math.max(paymentRequested - returDipakai, 0);

        if ($('#pakai_titip').is(':checked')) {
            const useTitip = Math.min(saldoTitip, kebutuhanCashTitip);

            $('#nominal_titip')
                .prop('disabled', false)
                .val(formatRupiah(useTitip));

            $('#nominal_bayar').val(
                formatRupiah(Math.max(kebutuhanCashTitip - useTitip, 0))
            );
        } else {
            $('#nominal_titip')
                .prop('disabled', true)
                .val('0,00');

            $('#nominal_bayar').val(formatRupiah(kebutuhanCashTitip));
        }
    }

    checkNominal();
    validateReturnAllocations();
}

function checkNominal() {
    const selected = getSelectedTotal();
    const selectedTotal = selected.total;
    const payNowTotal = selected.payNowTotal;
    const returAmount = parseFloat($('#retur_invoice').val()) || 0;
    const target = selectedTotal - returAmount;
    const returDipakai = Math.min(returAmount, Math.max(payNowTotal, 0));
    const kebutuhanCashTitip = Math.max(payNowTotal - returDipakai, 0);

    const saldoTitip = parseFloat($('#saldo_titip').val()) || 0;
    const nominalCash = parseNumber($('#nominal_bayar').val());
    const nominalTitip = $('#pakai_titip').is(':checked')
        ? parseNumber($('#nominal_titip').val())
        : 0;

    const totalBayar = nominalCash + nominalTitip;
    const warning = $('#warningNominal');

    $('#net_payable').val(target);
    $('#net_payable_display').val(formatSignedRupiah(target));
    const selectedReturnId = String($('#return_id').val() || '').trim();
    const transactionTotal =
        selected.count < 1 && selectedReturnId !== ''
            ? returAmount
            : totalBayar;

    $('#total_bayar_display').val('Rp ' + formatRupiah(transactionTotal));

    warning
        .removeClass('warning-danger warning-info warning-ok')
        .hide();

    const direction = getSelectedOpeningDirection();

    if (selected.invalidPayNow) {
        warning
            .addClass('warning-danger')
            .html('Nilai Bayar Sekarang tidak boleh negatif atau melebihi Sisa pada baris tersebut.')
            .show();
        return;
    }

    if (nominalTitip > saldoTitip + 0.01) {
        warning
            .addClass('warning-danger')
            .html('Nominal titip melebihi saldo titip customer. Saldo: Rp ' + formatRupiah(saldoTitip))
            .show();
        return;
    }

    if (selectedTotal > 0 && payNowTotal > selectedTotal + 0.01) {
        warning
            .addClass('warning-danger')
            .html(
                'Total Bayar Sekarang melebihi sisa tagihan terpilih. ' +
                'Maksimal: Rp ' + formatRupiah(selectedTotal)
            )
            .show();
        return;
    }

    if (Math.abs(totalBayar - kebutuhanCashTitip) > 0.01) {
        warning
            .addClass('warning-danger')
            .html(
                'Total Cash/Transfer + Titip harus sama dengan sisa pembayaran setelah Retur. ' +
                'Bayar Sekarang: Rp ' + formatRupiah(payNowTotal) +
                ' | Retur: Rp ' + formatRupiah(returDipakai) +
                ' | Harus Cash/Titip: Rp ' + formatRupiah(kebutuhanCashTitip) +
                ' | Cash/Titip: Rp ' + formatRupiah(totalBayar)
            )
            .show();
        return;
    }

    if (selectedTotal <= 0) return;

    const remaining = Math.max(selectedTotal - payNowTotal, 0);

    if (remaining <= 0.01) {
        warning
            .addClass('warning-ok')
            .html('Pembayaran + Retur menyelesaikan seluruh tagihan terpilih.')
            .show();
    } else {
        warning
            .addClass('warning-info')
            .html(
                'Pembayaran parsial. Setelah transaksi ini masih tersisa Rp ' +
                formatRupiah(remaining) +
                ' dari tagihan terpilih setelah Retur.'
            )
            .show();
    }
}

function syncSelectedReturns() {
    let total = 0;
    let count = 0;
    let invalid = false;
    const ids = [];

    $('.return-use-row:visible').each(function () {
        const row = $(this);
        const checked = row.find('.js-select-return').is(':checked');
        const input = row.find('.js-return-use');
        const available = parseFloat(row.data('available')) || 0;

        if (!checked) return;

        let used = parseNumber(input.val());
        if (used <= 0.01 || used > available + 0.01) invalid = true;

        total += Math.max(used, 0);
        count++;
        ids.push(String(row.data('return-id') || ''));
    });

    $('#return_id').val(ids.filter(Boolean).join(','));
    $('#retur_invoice').val(total);
    $('#retur_amount_display').val((total > 0.01 ? '- Rp ' : 'Rp ') + formatRupiah(total));
    $('#return_count_display').val(count + ' retur');

    return { total, count, invalid, ids };
}

function refreshReturnOptions(customerId) {
    $('.return-use-row').hide().removeClass('selected-row').each(function () {
        $(this).find('.js-select-return').prop('checked', false).prop('disabled', false);
        $(this).find('.js-return-use').prop('disabled', true).val('0,00');
    });

    let count = 0;
    if (customerId) {
        $('.return-use-row').each(function () {
            if (String($(this).data('customer-id')) === String(customerId)) {
                $(this).show();
                count++;
            }
        });
    }

    syncSelectedReturns();
    const info = $('#returnInfo');
    if (customerId && count === 0) {
        info.removeClass('warning-danger warning-ok').addClass('warning-info')
            .html('Customer ini tidak memiliki sisa Retur aktif yang dapat digunakan.').show();
    } else {
        info.hide().html('');
    }
}

$(document).ready(function () {
    $('.select2-customer').select2({
        placeholder: '-- Pilih Customer --',
        allowClear: true,
        width: '100%'
    });

    if (typeof flatpickr !== 'undefined') {
        flatpickr('.js-date-picker', {
            dateFormat: 'd-M-Y',
            allowInput: true,
            disableMobile: true
        });
    }

    $('#customer_selector').on('change', function () {
        const opt = $(this).find(':selected');
        const customerId = $(this).val() || '';

        const name = opt.data('customer-name') || '';
        const address = opt.data('customer-address') || '';
        const city = opt.data('customer-city') || '';
        const saldoTitip = parseFloat(
            opt.data('saldo-titip')
        ) || 0;

        $('#customer_id').val(customerId);
        $('#customer_name').val(name);
        $('#customer_address').val(address);
        $('#customer_city').val(city);

        $('#customer_name_display').val(name);
        $('#customer_address_display').val(address);
        $('#customer_city_display').val(city);

        $('#saldo_titip').val(saldoTitip);
        $('#saldo_titip_display').val(
            'Rp ' + formatRupiah(saldoTitip)
        );

        $('.invoice-row')
            .hide()
            .removeClass('selected-row')
            .each(function () {
                $(this).find('.js-select-invoice').prop('checked', false);
                $(this).find('.js-pay-now').prop('disabled', true).val('0,00');
            });

        let visibleCount = 0;

        if (customerId) {
            $('.invoice-row').each(function () {
                if (
                    String($(this).data('customer-id')) ===
                    String(customerId)
                ) {
                    $(this).show();
                    visibleCount++;
                }
            });
        }

        if (customerId && visibleCount > 0) {
            $('#noInvoiceMessage').hide();
        } else if (customerId) {
            $('#noInvoiceMessage')
                .text(
                    'Tidak ada piutang, saldo awal, atau koreksi yang tersedia. Jika ada Retur aktif, pilih pada bagian Retur Customer.'
                )
                .show();
        } else {
            $('#noInvoiceMessage')
                .text(
                    'Pilih customer untuk melihat invoice/shipping yang masih dapat dibayar.'
                )
                .show();
        }

        $('#pakai_titip').prop('checked', false);
        $('#nominal_titip')
            .prop('disabled', true)
            .val('0,00');

        refreshReturnOptions(customerId);
        refreshPaymentCalculation(true);
    });

    $(document).on('change', '.js-select-invoice', function () {
        const row = $(this).closest('.invoice-row');
        const payInput = row.find('.js-pay-now');

        if ($(this).is(':checked')) {
            row.addClass('selected-row');

            const source = String(
                row.find('input[name$="[source]"]').val() || 'INVOICE'
            ).toUpperCase();

            const openingSign = source === 'OPENING'
                ? parseInt(
                    row.find('input[name$="[opening_sign]"]').val() || '1',
                    10
                )
                : 1;

            const sisa = parseFloat(row.data('sisa')) || 0;
            const initialPayNow =
                ((source === 'OPENING' && openingSign < 0) || source === 'CORRECTION')
                    ? -sisa
                    : sisa;

            payInput
                .prop('disabled', false)
                .val(formatRupiah(initialPayNow));
        } else {
            row.removeClass('selected-row');
            payInput
                .prop('disabled', true)
                .val('0,00');
        }

        capPayNowAfterReturn();
        refreshPaymentCalculation(true);
    });

    $(document).on('input keyup', '.js-pay-now', function () {
        refreshPaymentCalculation(true);
    });

    $(document).on('blur', '.js-pay-now', function () {
        const row = $(this).closest('.invoice-row');
        const sisa = parseFloat(row.data('sisa')) || 0;
        let value = parseNumber($(this).val());

        const source = String(
            row.find('input[name$="[source]"]').val() || 'INVOICE'
        ).toUpperCase();

        const openingSign = source === 'OPENING'
            ? parseInt(
                row.find('input[name$="[opening_sign]"]').val() || '1',
                10
            )
            : 1;

        const isNegativeOpening =
            (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';

        if (isNegativeOpening) {
            /*
             * Saldo awal kredit harus tetap MINUS.
             */
            if (value > 0) value = -value;
            if (Math.abs(value) > sisa) value = -sisa;
        } else {
            if (value < 0) value = 0;
            if (value > sisa) value = sisa;
        }

        $(this).val(formatRupiah(value));
        refreshPaymentCalculation(true);
    });

    $(document).on('change', '.js-select-return', function () {
        const row = $(this).closest('.return-use-row');
        const input = row.find('.js-return-use');
        const available = parseFloat(row.data('available')) || 0;

        if ($(this).is(':checked')) {
            row.addClass('selected-row');
            input.prop('disabled', false).val(formatRupiah(available));
        } else {
            row.removeClass('selected-row');
            input.prop('disabled', true).val('0,00');
        }

        syncSelectedReturns();
        refreshPaymentCalculation(true);
    });

    $(document).on('input keyup', '.js-return-use', function () {
        syncSelectedReturns();
        refreshPaymentCalculation(true);
    });

    $(document).on('blur', '.js-return-use', function () {
        const row = $(this).closest('.return-use-row');
        const available = parseFloat(row.data('available')) || 0;
        let value = parseNumber($(this).val());
        if (value < 0) value = Math.abs(value);
        if (value > available) value = available;
        $(this).val(formatRupiah(value));
        syncSelectedReturns();
        refreshPaymentCalculation(true);
    });

    $('#pakai_titip').on('change', function () {
        refreshPaymentCalculation(true);
    });

    $('#nominal_bayar, #nominal_titip').on(
        'input keyup blur',
        function () {
            checkNominal();
        }
    );

    $('#nominal_bayar, #nominal_titip').on(
        'blur',
        function () {
            $(this).val(
                formatRupiah(
                    parseNumber($(this).val())
                )
            );
        }
    );

    $('#keterangan').on('change', function () {
        if ($(this).val() === 'Cash') {
            $('#bank_name').val('');
        }
    });

    $(document).on('input keyup blur', '.js-return-allocation', function () { validateReturnAllocations(); });

    $('#formBayar').on('submit', function (e) {
        const selected = getSelectedTotal();
        const saldoTitip = parseFloat($('#saldo_titip').val()) || 0;
        const returAmount = parseFloat($('#retur_invoice').val()) || 0;
        const targetBayar = selected.total - returAmount;
        const returDipakai = Math.min(returAmount, Math.max(selected.payNowTotal, 0));
        const kebutuhanCashTitip = Math.max(selected.payNowTotal - returDipakai, 0);

        const nominalCash = parseNumber($('#nominal_bayar').val());
        const nominalTitip = $('#pakai_titip').is(':checked')
            ? parseNumber($('#nominal_titip').val())
            : 0;
        const totalBayar = nominalCash + nominalTitip;

        if (!$('#customer_selector').val()) {
            alert('Customer wajib dipilih.');
            e.preventDefault();
            return false;
        }

        const selectedReturn = syncSelectedReturns();
        const selectedReturnId = String($('#return_id').val() || '').trim();
        const direction = getSelectedOpeningDirection();

        const allocationError = validateReturnAllocations();
        if (allocationError) { alert(allocationError); e.preventDefault(); return false; }
        if (selectedReturn.invalid) {
            alert('Nominal Retur yang dipakai harus lebih dari Rp 0,00 dan tidak boleh melebihi Sisa Retur.');
            e.preventDefault(); return false;
        }

        if (
            direction.hasNegativeOpening &&
            $('#pakai_titip').is(':checked')
        ) {
            alert('Saldo Awal (-) / Kredit tidak boleh digabung dengan Titip Customer.');
            e.preventDefault();
            return false;
        }

        if (selected.count < 1 && selectedReturnId === '') {
            alert('Minimal pilih Invoice/Shipping, Saldo Awal, Koreksi Invoice, atau Retur Customer.');
            e.preventDefault();
            return false;
        }

        if (selected.invalidPayNow) {
            alert('Ada nilai Bayar Sekarang yang tidak valid atau melebihi Sisa.');
            e.preventDefault();
            return false;
        }

        if (selected.total > 0 && selected.payNowTotal > selected.total + 0.01) {
            alert(
                'Total Bayar Sekarang tidak boleh melebihi sisa tagihan terpilih. Maksimal: Rp ' +
                formatRupiah(selected.total)
            );
            e.preventDefault();
            return false;
        }

        if (Math.abs(totalBayar - kebutuhanCashTitip) > 0.01) {
            alert(
                'Total Cash/Transfer + Titip harus sama dengan sisa pembayaran setelah Retur. ' +
                'Bayar Sekarang: Rp ' + formatRupiah(selected.payNowTotal) +
                ' | Retur: Rp ' + formatRupiah(returDipakai) +
                ' | Harus Cash/Titip: Rp ' + formatRupiah(kebutuhanCashTitip)
            );
            e.preventDefault();
            return false;
        }

        if (nominalTitip > saldoTitip + 0.01) {
            alert('Nominal titip yang dipakai melebihi saldo titip customer.');
            e.preventDefault();
            return false;
        }

        /*
         * Jangan memakai payNowTotal signed/net untuk menentukan apakah user
         * mengisi Bayar Sekarang.
         *
         * Contoh valid:
         * Invoice          +2.595.000
         * Saldo Awal (-)   -2.595.000
         * Net                       0
         */
        if (
            selected.absolutePayNowTotal <= 0.01 &&
            targetBayar > 0.01 &&
            selectedReturnId === ''
        ) {
            alert('Isi Bayar Sekarang minimal pada satu item.');
            e.preventDefault();
            return false;
        }

        $('#nominal_bayar').val(nominalCash);
        $('#nominal_titip').prop('disabled', false).val(nominalTitip);
        $('#return_id').prop('disabled', false);

        /*
         * FIX max_input_vars:
         * browser hanya mengirim items[] yang dicentang.
         * Semua input milik row yang tidak dicentang dibuat disabled.
         */
        $('.invoice-row').each(function () {
            const row = $(this);
            const checked = row.find('.js-select-invoice').is(':checked');

            if (!checked) {
                row.find('input[name^="items["]').prop('disabled', true);
            } else {
                row.find('input[name^="items["]').prop('disabled', false);
                row.find('.js-pay-now').val(parseNumber(row.find('.js-pay-now').val()));
            }
        });
        $('.js-pay-now').each(function () {
            $(this).val(String($(this).val() || '').replace(/\./g, ''));
        });
        $('.return-use-row').each(function () {
            const row = $(this);
            const checked = row.find('.js-select-return').is(':checked');
            if (!checked) {
                row.find('input[name^="returns["]').prop('disabled', true);
            } else {
                row.find('input[name^="returns["]').prop('disabled', false);
                row.find('.js-return-use').val(parseNumber(row.find('.js-return-use').val()));
            }
        });
        return true;
    });

    $('#selected_total_display').val(
        'Rp ' + formatRupiah(0)
    );

    $('#net_payable_display').val(
        'Rp ' + formatRupiah(0)
    );

    $('#saldo_titip_display').val(
        'Rp ' + formatRupiah(0)
    );

    $('#total_bayar_display').val(
        'Rp ' + formatRupiah(0)
    );

    refreshReturnOptions('');
});
$(document).on('input', '.js-pay-now', function () {
    const row = $(this).closest('.invoice-row');

    const source = String(
        row.find('input[name$="[source]"]').val() || 'INVOICE'
    ).toUpperCase();

    const openingSign = source === 'OPENING'
        ? parseInt(
            row.find('input[name$="[opening_sign]"]').val() || '1',
            10
        )
        : 1;

    const isNegativeOpening =
        (source === 'OPENING' && openingSign < 0) || source === 'CORRECTION';

    let raw = String($(this).val() || '');
    let digits = raw.replace(/\D/g, '');

    if (digits === '') {
        $(this).val(isNegativeOpening ? '-' : '');
        return;
    }

    let formatted = parseInt(digits, 10).toLocaleString('id-ID');

    /*
     * Jangan hilangkan tanda minus untuk Saldo Awal (-).
     */
    if (isNegativeOpening) {
        formatted = '-' + formatted;
    }

    $(this).val(formatted);
});
</script>
