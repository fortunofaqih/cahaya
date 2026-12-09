<?php
// OTHER_CUSTOMER: tagihan tanpa Shipping menggunakan invoice_no dan shipping_no kosong pada pembayaran.
// Validasi tipe invoice di database; invoice normal tetap wajib memiliki Shipping.
/*
 * RULE NILAI RETUR CP-MCP:
 * - Retur CP-MCP memakai grand_total sebagai nominal kredit customer.
 * - Retur normal tetap memakai return_amount.
 */

// modul/transaksi/save_bayar.php
//
// CUT-OFF PIUTANG:
// - Cutoff resmi = 31-Jul-2026.
// - Invoice dengan invoice_date <= 31-Jul-2026 tidak boleh disimpan sebagai
//   item INVOICE baru karena nilainya sudah menjadi Opening Balance.
// - Validasi dilakukan lagi di server agar tidak bisa dilewati lewat POST manual.
// RULE CP-MCP:
// - Invoice / Shipping yang mengandung string CP-MCP ditolak sebagai transaksi pembayaran.
// - Retur customer tetap boleh dipakai standalone berdasarkan return_id/customer,
//   tanpa harus terhubung ke invoice/shipping asal retur.
// Pembayaran multi invoice / multi shipping.
//
// Struktur:
// - 1 head_bayar untuk satu transaksi pembayaran customer.
// - N detail_bayar untuk setiap invoice/shipping yang dicentang.
// - Retur-only disimpan sebagai 1 detail_bayar dengan invoice_no/shipping_no kosong.
// - Semua pasangan invoice/shipping divalidasi ulang dari database.
// - Nilai setiap detail = nominal pembayaran yang dialokasikan ke shipping tersebut; pembayaran parsial diperbolehkan.
// - Titip uang dialokasikan terlebih dahulu, sisanya Cash/Transfer.
// - Retur dipilih standalone berdasarkan Customer, hanya boleh dipakai satu kali, dan MENGURANGI total tagihan yang harus dibayar.
// - Setelah semua detail tersimpan, status/payment_balance setiap invoice dihitung ulang.
// - Semua nominal pembayaran dinormalisasi ke Rupiah penuh (PHP_ROUND_HALF_UP).
// - sisa_after disimpan sebagai histori, bukan source of truth outstanding.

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

/* Jalur khusus non-kas; request normal tidak berubah. */
if (isset($_POST['bkk_action'])) {
    require_once __DIR__ . '/bayar_kredit_khusus.php';
    if (($_POST['bkk_action']??null)==='KAYU_SETTLE') bkk_kayu_handle($conn,'settle');
    bkk_handle($conn,'SIGIT');
}


function redirectWithAlert($type, $message, $page = 'pembayaran') {
    $_SESSION['alert'] = "
        <div style='padding:10px;margin-bottom:10px;border-radius:4px;background:" .
        ($type === 'success' ? '#d1e7dd' : '#f8d7da') .
        ";color:" .
        ($type === 'success' ? '#0f5132' : '#842029') .
        ";border:1px solid " .
        ($type === 'success' ? '#badbcc' : '#f5c2c7') .
        ";'>" .
        htmlspecialchars($message, ENT_QUOTES, 'UTF-8') .
        "</div>
    ";

    header(
        "Location: ../../index.php?page=" .
        urlencode($page)
    );
    exit;
}

function parseDateInput($value) {
    $value = trim((string)$value);

    foreach (
        ['d-M-Y', 'Y-m-d', 'd-m-Y', 'd/m/Y']
        as $format
    ) {
        $date = DateTime::createFromFormat(
            $format,
            $value
        );

        $errors = DateTime::getLastErrors();

        if (
            $date instanceof DateTime &&
            (
                $errors === false ||
                (
                    $errors['warning_count'] === 0 &&
                    $errors['error_count'] === 0
                )
            )
        ) {
            return $date->format('Y-m-d');
        }
    }

    return null;
}

function parseNumber($value) {
    $value = trim((string)$value);

    if ($value === '') {
        return 0.0;
    }

    $value = str_ireplace('Rp', '', $value);
    $value = str_replace([' ', '.'], '', $value);
    $value = str_replace(',', '.', $value);

    return is_numeric($value)
        ? (float)$value
        : 0.0;
}

function roundPaymentMoney($value): float {
    return (float) round((float)$value, 0, PHP_ROUND_HALF_UP);
}

function generateBayarNo($conn) {
    $prefix = 'B-';

    $sql = "
        SELECT bayar_no
        FROM head_bayar
        WHERE bayar_no LIKE 'B-%'
        ORDER BY
            CAST(
                SUBSTRING(bayar_no, 3)
                AS UNSIGNED
            ) DESC
        LIMIT 1
        FOR UPDATE
    ";

    $result = mysqli_query($conn, $sql);
    $lastNumber = 0;

    if (
        $result &&
        $row = mysqli_fetch_assoc($result)
    ) {
        $lastNumber =
            (int)substr(
                (string)$row['bayar_no'],
                2
            );
    }

    return $prefix .
        str_pad(
            $lastNumber + 1,
            9,
            '0',
            STR_PAD_LEFT
        );
}

function applyTitipUsage(
    $conn,
    $customerId,
    $customerName,
    $bayarNo,
    $bayarDate,
    $amount,
    $username
) {
    if ($amount <= 0.0001) {
        return;
    }

    $remaining = $amount;

    $sqlTitip = "
        SELECT
            titip_no,
            balance_amount
        FROM head_titip
        WHERE customer_id = ?
          AND balance_amount > 0
        ORDER BY
            titip_date ASC,
            titip_no ASC
        FOR UPDATE
    ";

    $stmtTitip =
        mysqli_prepare(
            $conn,
            $sqlTitip
        );

    mysqli_stmt_bind_param(
        $stmtTitip,
        's',
        $customerId
    );

    mysqli_stmt_execute($stmtTitip);

    $resultTitip =
        mysqli_stmt_get_result(
            $stmtTitip
        );

    while (
        $rowTitip =
        mysqli_fetch_assoc($resultTitip)
    ) {
        if ($remaining <= 0.0001) {
            break;
        }

        $titipNo =
            (string)$rowTitip['titip_no'];

        $balanceBefore =
            (float)$rowTitip[
                'balance_amount'
            ];

        $usedNow = min(
            $balanceBefore,
            $remaining
        );

        $balanceAfter =
            $balanceBefore -
            $usedNow;

        $status =
            $balanceAfter <= 0.0001
                ? 'Closed'
                : 'Open';

        $stmtUpdate =
            mysqli_prepare(
                $conn,
                "
                UPDATE head_titip
                SET
                    used_amount =
                        COALESCE(
                            used_amount,
                            0
                        ) + ?,
                    balance_amount =
                        balance_amount - ?,
                    status = ?,
                    user_modified = ?,
                    date_modified = NOW()
                WHERE titip_no = ?
                "
            );

        mysqli_stmt_bind_param(
            $stmtUpdate,
            'ddsss',
            $usedNow,
            $usedNow,
            $status,
            $username,
            $titipNo
        );

        mysqli_stmt_execute(
            $stmtUpdate
        );

        mysqli_stmt_close(
            $stmtUpdate
        );

        $remarksTitip =
            'Dipakai untuk pembayaran ' .
            $bayarNo;

        $stmtDetailTitip =
            mysqli_prepare(
                $conn,
                "
                INSERT INTO detail_titip
                (
                    titip_no,
                    titip_date,
                    customer_id,
                    customer_name,
                    transaction_type,
                    ref_no,
                    amount_in,
                    amount_out,
                    balance_after,
                    keterangan,
                    bank_name,
                    remarks,
                    create_user,
                    date_created
                )
                VALUES (
                    ?, ?, ?, ?,
                    'PAKAI',
                    ?,
                    0,
                    ?,
                    ?,
                    'PEMBAYARAN',
                    '',
                    ?,
                    ?,
                    NOW()
                )
                "
            );

        mysqli_stmt_bind_param(
            $stmtDetailTitip,
            'sssssddss',
            $titipNo,
            $bayarDate,
            $customerId,
            $customerName,
            $bayarNo,
            $usedNow,
            $balanceAfter,
            $remarksTitip,
            $username
        );

        mysqli_stmt_execute(
            $stmtDetailTitip
        );

        mysqli_stmt_close(
            $stmtDetailTitip
        );

        $remaining -= $usedNow;
    }

    mysqli_stmt_close($stmtTitip);

    if ($remaining > 0.0001) {
        throw new Exception(
            'Saldo titip uang tidak mencukupi.'
        );
    }
}

function isCpMcpDocument(string $value): bool {
    return stripos(trim($value), 'CP-MCP') !== false;
}

function getShippingPaymentData(
    mysqli $conn,
    string $invoiceNo,
    string $shippingNo
): array {
    /*
     * CP-MCP adalah dokumen internal Sales Return.
     * Dokumen ini bukan piutang normal dan tidak boleh dijadikan
     * item transaksi pembayaran.
     */
    if (
        isCpMcpDocument($invoiceNo) ||
        isCpMcpDocument($shippingNo)
    ) {
        throw new Exception(
            'Invoice / Shipping CP-MCP tidak boleh dijadikan transaksi pembayaran. ' .
            'Gunakan retur customer melalui panel Retur Customer sebagai kredit standalone.'
        );
    }

    $sql = "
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

        WHERE hi.invoice_no = ?
          AND COALESCE(TRIM(di.shipping_no), '') = ?
          AND ((COALESCE(hi.invoice_type, 'NORMAL') <> 'OTHER_CUSTOMER' AND COALESCE(TRIM(di.shipping_no), '') <> '')
               OR (hi.invoice_type = 'OTHER_CUSTOMER' AND di.shipping_no IS NULL))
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

        LIMIT 1
        FOR UPDATE
    ";

    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 'ss', $invoiceNo, $shippingNo);
    mysqli_stmt_execute($stmt);

    $row = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    if (!$row) {
        throw new Exception(
            'Pasangan Invoice ' . $invoiceNo .
            ' / Shipping ' . $shippingNo .
            ' tidak ditemukan.'
        );
    }

    /*
     * CUT-OFF 31-Jul-2026 - validasi server-side.
     * Invoice Juli dan sebelumnya sudah masuk Opening Balance dan tidak boleh
     * dibuat sebagai transaksi INVOICE baru.
     */
    $invoiceDateCutoff = (string)($row['invoice_date'] ?? '');
    if (
        $invoiceDateCutoff === '' ||
        $invoiceDateCutoff === '0000-00-00' ||
        $invoiceDateCutoff <= '2026-07-31'
    ) {
        throw new Exception(
            'Invoice ' . $invoiceNo .
            ' bertanggal sebelum / pada cutoff 31-Jul-2026 dan sudah termasuk Saldo Awal. ' .
            'Gunakan Saldo Awal (Opening Balance), bukan Invoice Juli.'
        );
    }

    /*
     * Pembayaran dan retur yang SUDAH dipakai.
     * Untuk single-shipping, hitung di level invoice agar
     * transaksi legacy tanpa shipping_no tetap terbaca.
     */
    if ((int)$row['shipping_count'] === 1) {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT
                COALESCE(SUM(db.bayar_amount), 0) AS paid_amount
            FROM detail_bayar db
            WHERE db.invoice_no = ?
            FOR UPDATE
            "
        );

        mysqli_stmt_bind_param($stmt, 's', $invoiceNo);
    } else {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT
                COALESCE(SUM(db.bayar_amount), 0) AS paid_amount
            FROM detail_bayar db
            WHERE db.invoice_no = ?
              AND TRIM(db.shipping_no) = ?
            FOR UPDATE
            "
        );

        mysqli_stmt_bind_param($stmt, 'ss', $invoiceNo, $shippingNo);
    }

    mysqli_stmt_execute($stmt);

    $paidRow = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    $paidAmount = (float)($paidRow['paid_amount'] ?? 0);

    if ((int)$row['shipping_count'] === 1) {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT
                COALESCE(
                SUM(
                    CASE
                            WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'
                              OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'
                                THEN COALESCE(hri.grand_total, 0)
                            ELSE COALESCE(hri.return_amount, 0)
                        END
                ),
                0
            ) AS return_used
            FROM head_retur_invoice hri
            INNER JOIN
            (
                SELECT DISTINCT TRIM(db.return_id) AS return_id
                FROM detail_bayar db
                WHERE db.invoice_no = ?
                  AND COALESCE(TRIM(db.return_id), '') <> ''
            ) used
                ON TRIM(hri.return_id) = used.return_id
            WHERE LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
            "
        );

        mysqli_stmt_bind_param($stmt, 's', $invoiceNo);
    } else {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT
                COALESCE(
                SUM(
                    CASE
                            WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'
                              OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'
                                THEN COALESCE(hri.grand_total, 0)
                            ELSE COALESCE(hri.return_amount, 0)
                        END
                ),
                0
            ) AS return_used
            FROM head_retur_invoice hri
            INNER JOIN
            (
                SELECT DISTINCT TRIM(db.return_id) AS return_id
                FROM detail_bayar db
                WHERE db.invoice_no = ?
                  AND TRIM(db.shipping_no) = ?
                  AND COALESCE(TRIM(db.return_id), '') <> ''
            ) used
                ON TRIM(hri.return_id) = used.return_id
            WHERE LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
            "
        );

        mysqli_stmt_bind_param($stmt, 'ss', $invoiceNo, $shippingNo);
    }

    mysqli_stmt_execute($stmt);

    $returnRow = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    $returnUsed = (float)($returnRow['return_used'] ?? 0);

    $row['paid_amount'] = $paidAmount;
    $row['return_used'] = $returnUsed;

    /*
     * SISA EFEKTIF existing:
     * shipping_amount - pembayaran - retur terpakai.
     */
    $baseSisaShipping = roundPaymentMoney(
        max(
            (float)$row['shipping_amount']
            - $paidAmount
            - $returnUsed,
            0
        )
    );

    /*
     * SOURCE OF TRUTH OUTSTANDING:
     * nilai resmi invoice/shipping dari det_invoice
     * - pembayaran aktual
     * - retur terpakai.
     *
     * sisa_after tetap disimpan sebagai snapshot histori transaksi,
     * tetapi tidak lagi menjadi pembatas outstanding berikutnya.
     */
    $row['sisa_shipping'] = $baseSisaShipping;

    return $row;
}


function getCorrectionPaymentData(mysqli $conn, int $correctionId, string $customerId): array {
    $stmt = mysqli_prepare($conn, "
        SELECT correction_id, correction_no, correction_date, customer_id,
               correction_amount, category
        FROM invoice_correction
        WHERE correction_id=? AND customer_id=?
          AND LOWER(COALESCE(status,'Active'))='active'
          AND correction_date >= '2026-08-01'
          AND correction_amount < 0
        LIMIT 1 FOR UPDATE
    ");
    mysqli_stmt_bind_param($stmt, 'is', $correctionId, $customerId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$row) throw new Exception('Koreksi Invoice tidak ditemukan, bukan milik customer, cancelled, atau melewati cutoff.');
    $stmt = mysqli_prepare($conn, "
        SELECT COALESCE(SUM(ABS(bayar_amount)),0) AS used_amount
        FROM detail_bayar
        WHERE payment_source='CORRECTION' AND correction_id=?
    ");
    mysqli_stmt_bind_param($stmt, 'i', $correctionId);
    mysqli_stmt_execute($stmt);
    $used = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $row['available_amount'] = roundPaymentMoney(max(
        roundPaymentMoney(abs((float)$row['correction_amount'])) -
        (float)($used['used_amount'] ?? 0), 0
    ));
    return $row;
}

function getOpeningPaymentData(
    mysqli $conn,
    int $openingId,
    string $customerId
): array {
    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            opening_id,
            opening_date,
            customer_id,
            customer_name,
            customer_city,
            opening_balance
        FROM customer_opening_balance
        WHERE opening_id = ?
          AND customer_id = ?
          AND LOWER(COALESCE(status, 'Active')) = 'active'
          AND ABS(opening_balance) > 0.01
        LIMIT 1
        FOR UPDATE
        "
    );

    if (!$stmt) {
        throw new Exception(
            'Gagal prepare saldo awal: ' . mysqli_error($conn)
        );
    }

    mysqli_stmt_bind_param(
        $stmt,
        'is',
        $openingId,
        $customerId
    );

    mysqli_stmt_execute($stmt);

    $row = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    if (!$row) {
        throw new Exception(
            'Saldo awal customer tidak ditemukan, tidak aktif, atau sudah bernilai nol.'
        );
    }

    $stmtPaid = mysqli_prepare(
        $conn,
        "
        SELECT
            COALESCE(SUM(ABS(bayar_amount)), 0) AS paid_amount
        FROM detail_bayar
        WHERE payment_source = 'OPENING'
          AND opening_id = ?
        FOR UPDATE
        "
    );

    if (!$stmtPaid) {
        throw new Exception(
            'Gagal prepare pembayaran saldo awal: ' . mysqli_error($conn)
        );
    }

    mysqli_stmt_bind_param(
        $stmtPaid,
        'i',
        $openingId
    );

    mysqli_stmt_execute($stmtPaid);

    $paidRow = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmtPaid)
    );

    mysqli_stmt_close($stmtPaid);

    $openingBalance = roundPaymentMoney(
        (float)($row['opening_balance'] ?? 0)
    );
    $paidAmount = roundPaymentMoney(
        (float)($paidRow['paid_amount'] ?? 0)
    );

    $row['paid_amount'] = $paidAmount;
    $row['opening_sign'] = $openingBalance < 0 ? -1 : 1;

    $baseSisaOpening = max(
        abs($openingBalance) - $paidAmount,
        0
    );

    $row['sisa_opening'] = $baseSisaOpening;

    return $row;
}

function getCustomerMasterForPayment(
    mysqli $conn,
    string $customerId
): array {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT * FROM m_customer WHERE customer_id = ? LIMIT 1"
    );

    if (!$stmt) {
        throw new Exception(
            'Gagal prepare master customer: ' .
            mysqli_error($conn)
        );
    }

    mysqli_stmt_bind_param(
        $stmt,
        's',
        $customerId
    );

    mysqli_stmt_execute($stmt);

    $row = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    if (!$row) {
        throw new Exception(
            'Customer ' . $customerId .
            ' tidak ditemukan pada master customer.'
        );
    }

    return [
        'customer_id' => $customerId,
        'customer_name' => (string)(
            $row['customer']
            ?? $row['customer_name']
            ?? ''
        ),
        'customer_address' => (string)(
            $row['address']
            ?? $row['customer_address']
            ?? ''
        ),
        'customer_city' => (string)(
            $row['city']
            ?? $row['customer_city']
            ?? ''
        ),
    ];
}

function validateSelectedReturnByCustomer(
    mysqli $conn,
    string $returnId,
    string $customerId,
    float $requestedUse
): array {
    $requestedUse = roundPaymentMoney($requestedUse);

    /*
     * Validasi hanya parameter Retur yang sedang diperiksa.
     * Jangan memakai $validatedReturns di dalam function ini karena variabel
     * tersebut milik scope proses utama dan belum tersedia di scope function.
     *
     * Bug sebelumnya:
     * empty($validatedReturns) selalu TRUE di sini, sehingga setiap Retur
     * yang valid tetap ditolak dengan pesan:
     * "No. Retur / nominal Retur yang dipakai tidak valid."
     */
    if ($returnId === '' || $requestedUse <= 0.0001) {
        throw new Exception('No. Retur / nominal Retur yang dipakai tidak valid.');
    }

    $stmt = mysqli_prepare($conn, "SELECT return_id, return_date, return_amount, grand_total, invoice_no, shipping_no, customer_id,
        CASE WHEN UPPER(COALESCE(invoice_no,'')) LIKE '%CP-MCP%' OR UPPER(COALESCE(shipping_no,'')) LIKE '%CP-MCP%'
             THEN COALESCE(grand_total,0) ELSE COALESCE(return_amount,0) END AS effective_return_amount
        FROM head_retur_invoice
        WHERE return_id=? AND customer_id=? AND LOWER(COALESCE(status,'Open'))<>'cancelled'
        LIMIT 1 FOR UPDATE");
    mysqli_stmt_bind_param($stmt,'ss',$returnId,$customerId);
    mysqli_stmt_execute($stmt);
    $row=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if(!$row) throw new Exception('No. Retur '.$returnId.' tidak ditemukan, cancelled, atau bukan milik customer pembayaran.');

    /*
     * CUT-OFF RETUR 31-Jul-2026:
     * Retur sampai 31-Jul-2026 sudah masuk snapshot Opening Balance,
     * sehingga tidak boleh dipakai lagi sebagai Retur baru.
     */
    $returnDate = (string)($row['return_date'] ?? '');
    if (
        $returnDate === '' ||
        $returnDate === '0000-00-00' ||
        $returnDate <= '2026-07-31'
    ) {
        throw new Exception(
            'Retur '.$returnId.' bertanggal sebelum / pada cutoff 31-Jul-2026 dan sudah termasuk Saldo Awal.'
        );
    }

    $face=roundPaymentMoney((float)($row['effective_return_amount']??0));
    if($face<=0.0001) throw new Exception('Nilai No. Retur '.$returnId.' tidak valid atau Rp 0,00.');

    /* Legacy link non-RETURN dianggap sudah memakai retur penuh. */
    $stmt=mysqli_prepare($conn,"SELECT
        COALESCE(SUM(CASE WHEN UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE'))='RETURN' THEN ABS(COALESCE(bayar_amount,0)) ELSE 0 END),0) AS used_new,
        MAX(CASE WHEN UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE'))<>'RETURN' OR ABS(COALESCE(bayar_amount,0))<=0.0001 THEN 1 ELSE 0 END) AS legacy_used
        FROM detail_bayar WHERE TRIM(COALESCE(return_id,''))=TRIM(?) FOR UPDATE");
    mysqli_stmt_bind_param($stmt,'s',$returnId);
    mysqli_stmt_execute($stmt);
    $u=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    $available=((int)($u['legacy_used']??0)>0) ? 0.0 : max($face-(float)($u['used_new']??0),0);
    $available=roundPaymentMoney($available);
    if($requestedUse>$available+0.01) throw new Exception('Pemakaian Retur '.$returnId.' melebihi sisa Retur. Sisa: Rp '.number_format($available,2,',','.'));

    return ['return_id'=>$returnId,'face_amount'=>$face,'use_amount'=>$requestedUse,'available_before'=>$available,'available_after'=>roundPaymentMoney(max($available-$requestedUse,0))];
}

function updateInvoicePaymentStatus(
    mysqli $conn,
    string $invoiceNo,
    string $username
): void {
    $sql = "
        SELECT
            COALESCE(
                (
                    SELECT SUM(
                        CASE
                            WHEN COALESCE(di.total, 0) > 0
                                THEN COALESCE(di.total, 0)
                            ELSE COALESCE(di.subtotal, 0)
                        END
                    )
                    FROM det_invoice di
                    WHERE di.invoice_no = ?
                ),
                0
            ) AS invoice_amount,

            COALESCE(
                (
                    SELECT SUM(db.bayar_amount)
                    FROM detail_bayar db
                    WHERE db.invoice_no = ?
                ),
                0
            ) AS paid_amount,

            COALESCE(
                (
                    SELECT SUM(
                        CASE
                            WHEN UPPER(COALESCE(hri.invoice_no, '')) LIKE '%CP-MCP%'
                              OR UPPER(COALESCE(hri.shipping_no, '')) LIKE '%CP-MCP%'
                                THEN COALESCE(hri.grand_total, 0)
                            ELSE COALESCE(hri.return_amount, 0)
                        END
                    )
                    FROM head_retur_invoice hri
                    INNER JOIN
                    (
                        SELECT DISTINCT TRIM(db.return_id) AS return_id
                        FROM detail_bayar db
                        WHERE db.invoice_no = ?
                          AND COALESCE(TRIM(db.return_id), '') <> ''
                    ) used
                        ON TRIM(hri.return_id) = used.return_id
                    WHERE LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
                ),
                0
            ) AS return_amount
    ";

    $stmt = mysqli_prepare($conn, $sql);

    mysqli_stmt_bind_param(
        $stmt,
        'sss',
        $invoiceNo,
        $invoiceNo,
        $invoiceNo
    );

    mysqli_stmt_execute($stmt);

    $row = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    $invoiceAmount = roundPaymentMoney(
        (float)($row['invoice_amount'] ?? 0)
    );
    $invoicePaid = roundPaymentMoney(
        (float)($row['paid_amount'] ?? 0)
    );
    $invoiceRetur = roundPaymentMoney(
        (float)($row['return_amount'] ?? 0)
    );

    $invoiceBalance = roundPaymentMoney(
        max(
            $invoiceAmount - $invoicePaid - $invoiceRetur,
            0
        )
    );

    if ($invoiceBalance <= 0.0001) {
        $newStatus = 'Paid';
    } elseif ($invoicePaid > 0.0001 || $invoiceRetur > 0.0001) {
        $newStatus = 'Partial';
    } else {
        $newStatus = 'Open';
    }

    $stmt = mysqli_prepare(
        $conn,
        "
        UPDATE head_invoice
        SET
            payment_balance = ?,
            status = ?,
            user_modified = ?,
            date_modified = NOW()
        WHERE invoice_no = ?
        "
    );

    mysqli_stmt_bind_param(
        $stmt,
        'dsss',
        $invoiceBalance,
        $newStatus,
        $username,
        $invoiceNo
    );

    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

/*
|--------------------------------------------------------------------------
| REQUEST
|--------------------------------------------------------------------------
*/
if (
    $_SERVER['REQUEST_METHOD']
    !== 'POST'
) {
    redirectWithAlert(
        'error',
        'Invalid request.'
    );
}

$bayarDate =
    parseDateInput(
        $_POST['bayar_date']
        ?? ''
    );

$customerIdPosted =
    trim(
        (string)(
            $_POST['customer_id']
            ?? ''
        )
    );

$postedReturnAllocations = $_POST['return_allocations'] ?? [];
if (!is_array($postedReturnAllocations)) { $postedReturnAllocations = []; }
$postedReturns = $_POST['returns'] ?? [];
if (!is_array($postedReturns)) { $postedReturns = []; }


$nominalBayar =
    roundPaymentMoney(
        parseNumber(
            $_POST['nominal_bayar']
            ?? 0
        )
    );

$pakaiTitip =
    isset(
        $_POST['pakai_titip']
    ) &&
    (string)$_POST[
        'pakai_titip'
    ] === '1';

$nominalTitip =
    $pakaiTitip
        ? roundPaymentMoney(
            parseNumber(
                $_POST['nominal_titip']
                ?? 0
            )
        )
        : 0.0;

$totalBayar =
    roundPaymentMoney(
        $nominalBayar +
        $nominalTitip
    );

$keterangan =
    trim(
        (string)(
            $_POST['keterangan']
            ?? ''
        )
    );

$bankName =
    trim(
        (string)(
            $_POST['bank_name']
            ?? ''
        )
    );

$remarks =
    trim(
        (string)(
            $_POST['remarks']
            ?? ''
        )
    );

$postedItems =
    $_POST['items']
    ?? [];
$selectedReturnPosted = [];
foreach ($postedReturns as $retItem) {
    if (!is_array($retItem) || !isset($retItem['selected']) || (string)$retItem['selected'] !== '1') continue;
    $rid = trim((string)($retItem['return_id'] ?? ''));
    $use = roundPaymentMoney(parseNumber($retItem['use_amount'] ?? 0));
    if ($rid === '' || $use <= 0.0001) continue;
    if (isset($selectedReturnPosted[$rid])) {
        redirectWithAlert('error','No. Retur terpilih ganda: '.$rid,'add_bayar');
    }
    $selectedReturnPosted[$rid] = $use;
}

$username =
    (string)(
        $_SESSION[
            'username'
        ]
        ?? 'system'
    );

if (
    !$bayarDate ||
    $customerIdPosted === '' ||
    $keterangan === '' ||
    !is_array($postedItems)
) {
    redirectWithAlert(
        'error',
        'Data pembayaran belum lengkap.',
        'add_bayar'
    );
}

if (
    $nominalBayar < 0 ||
    $nominalTitip < 0
) {
    redirectWithAlert(
        'error',
        'Nominal pembayaran tidak boleh negatif.',
        'add_bayar'
    );
}

/*
 * Ambil hanya item yang dicentang.
 */
$selectedPosted = [];

foreach (
    $postedItems
    as $index => $item
) {
    if (!is_array($item)) {
        continue;
    }

    $selected =
        isset($item['selected']) &&
        (string)$item['selected']
            === '1';

    if (!$selected) {
        continue;
    }

    $source = strtoupper(
        trim(
            (string)(
                $item['source']
                ?? 'INVOICE'
            )
        )
    );

    if (!in_array($source, ['INVOICE', 'OPENING', 'CORRECTION'], true)) {
        redirectWithAlert(
            'error',
            'Sumber pembayaran tidak valid.',
            'add_bayar'
        );
    }

    if ($source === 'CORRECTION') {
        $correctionId = (int)($item['correction_id'] ?? 0);
        if ($correctionId <= 0) redirectWithAlert('error','ID Koreksi Invoice tidak valid.','add_bayar');
        $key = 'CORRECTION|' . $correctionId;
        if (isset($selectedPosted[$key])) redirectWithAlert('error','Koreksi Invoice dipilih ganda.','add_bayar');
        $selectedPosted[$key] = [
            'source'=>'CORRECTION',
            'correction_id'=>$correctionId,
            'form_index'=>(string)$index,
            'pay_now'=>roundPaymentMoney(parseNumber($item['pay_now'] ?? 0))
        ];
        continue;
    }

    if ($source === 'OPENING') {
        $openingId = (int)($item['opening_id'] ?? 0);

        if ($openingId <= 0) {
            redirectWithAlert(
                'error',
                'Saldo awal terpilih tidak memiliki opening_id yang valid.',
                'add_bayar'
            );
        }

        $key = 'OPENING|' . $openingId;

        if (isset($selectedPosted[$key])) {
            redirectWithAlert(
                'error',
                'Saldo awal terpilih ganda.',
                'add_bayar'
            );
        }

        /*
         * Untuk OPENING, tanda pay_now divalidasi lagi terhadap opening_balance
         * dari database di dalam transaksi. Saldo Awal (-) memang boleh
         * membawa nilai negatif karena merupakan kredit customer.
         */
        $payNow = roundPaymentMoney(
            parseNumber($item['pay_now'] ?? 0)
        );

        $openingEffectPiutang = 1;

        $selectedPosted[$key] = [
            'source' => 'OPENING',
            'form_index' => (string)$index,
            'opening_id' => $openingId,
            'opening_effect_piutang' => $openingEffectPiutang,
            'invoice_no' => '',
            'shipping_no' => '',
            'pay_now' => $payNow
        ];

        continue;
    }

    $invoiceNo =
        trim(
            (string)(
                $item['invoice_no']
                ?? ''
            )
        );

    $shippingNo =
        trim(
            (string)(
                $item['shipping_no']
                ?? ''
            )
        );

    if (
        $invoiceNo === ''
    ) {
        redirectWithAlert(
            'error',
            'Ada invoice/shipping terpilih yang tidak lengkap.',
            'add_bayar'
        );
    }

    /*
     * Jangan hanya mengandalkan filter pada add_bayar.php.
     * Tolak juga POST manual/manipulasi yang mencoba memasukkan CP-MCP.
     */
    if (
        isCpMcpDocument($invoiceNo) ||
        isCpMcpDocument($shippingNo)
    ) {
        redirectWithAlert(
            'error',
            'Invoice / Shipping CP-MCP tidak boleh dijadikan transaksi pembayaran. ' .
            'Pilih retur customer pada panel Retur Customer bila ingin menggunakan retur sebagai pengurang pembayaran.',
            'add_bayar'
        );
    }

    $key =
        $invoiceNo .
        '|' .
        $shippingNo;

    if (
        isset(
            $selectedPosted[$key]
        )
    ) {
        redirectWithAlert(
            'error',
            'Invoice / Shipping terpilih ganda: ' .
            $invoiceNo .
            ' / ' .
            $shippingNo,
            'add_bayar'
        );
    }

    $payNow = roundPaymentMoney(
        parseNumber($item['pay_now'] ?? 0)
    );

    if ($payNow < 0) {
        redirectWithAlert('error', 'Nilai Bayar Sekarang invoice tidak boleh negatif.', 'add_bayar');
    }

    $selectedPosted[$key] = [
        'source' => 'INVOICE',
        'form_index' => (string)$index,
        'opening_id' => 0,
        'invoice_no' => $invoiceNo,
        'shipping_no' => $shippingNo,
        'pay_now' => $payNow
    ];
}

if (
    !$selectedPosted &&
    !$selectedReturnPosted
) {
    redirectWithAlert(
        'error',
        'Minimal pilih 1 piutang (Invoice/Shipping atau Saldo Awal) atau 1 Retur Customer.',
        'add_bayar'
    );
}

mysqli_begin_transaction($conn);

try {
    /*
    |--------------------------------------------------------------------------
    | GENERATE BAYAR NO
    |--------------------------------------------------------------------------
    */
    $bayarNo =
        generateBayarNo($conn);

    /*
    |--------------------------------------------------------------------------
    | VALIDASI SEMUA ITEM DARI DATABASE
    |--------------------------------------------------------------------------
    */
    $validItems = [];
    $selectedTotal = 0.0;
    $requestedPaymentTotal = 0.0;
    $absoluteRequestedPaymentTotal = 0.0;

    /*
     * Customer selalu diambil ulang dari master.
     * Ini diperlukan untuk transaksi retur-only tanpa invoice/shipping.
     */
    $customerMaster =
        getCustomerMasterForPayment(
            $conn,
            $customerIdPosted
        );

    $customerId =
        (string)$customerMaster['customer_id'];

    $customerName =
        (string)$customerMaster['customer_name'];

    $customerAddress =
        (string)$customerMaster['customer_address'];

    $customerCity =
        (string)$customerMaster['customer_city'];

    /*
     * Retur sekarang berdiri sendiri pada level pembayaran/customer.
     * Bukan lagi per Invoice / Shipping.
     */
    $selectedReturnAmount = 0.0;
    $validatedReturns = [];

    foreach (
        $selectedPosted
        as $posted
    ) {
        if (($posted['source'] ?? 'INVOICE') === 'CORRECTION') {
            $correction = getCorrectionPaymentData($conn, (int)$posted['correction_id'], $customerId);
            $available = (float)$correction['available_amount'];
            $payNow = roundPaymentMoney((float)$posted['pay_now']);
            if ($available <= 0.01 || $payNow >= -0.01 || abs($payNow) > $available + 0.01) {
                throw new Exception('Pemakaian koreksi '.$correction['correction_no'].' harus minus, tidak nol, dan tidak melebihi sisa Rp '.number_format($available,2,',','.'));
            }
            $selectedTotal -= $available;
            $requestedPaymentTotal += $payNow;
            $absoluteRequestedPaymentTotal += abs($payNow);
            $validItems[] = [
                'form_index'=>(string)$posted['form_index'], 'source'=>'CORRECTION', 'correction_id'=>(int)$correction['correction_id'],
                'correction_no'=>(string)$correction['correction_no'],
                'opening_id'=>null, 'opening_sign'=>-1, 'invoice_no'=>'',
                'invoice_date'=>(string)$correction['correction_date'],
                'shipping_no'=>'', 'shipping_date'=>'',
                'shipping_amount'=>roundPaymentMoney(abs((float)$correction['correction_amount'])),
                'sisa_before'=>$available, 'pay_now'=>$payNow
            ];
            continue;
        }
        if (($posted['source'] ?? 'INVOICE') === 'OPENING') {
            $opening = getOpeningPaymentData(
                $conn,
                (int)$posted['opening_id'],
                $customerId
            );

            $sisaOpening = (float)($opening['sisa_opening'] ?? 0);

            if ($sisaOpening <= 0.01) {
                throw new Exception(
                    'Saldo awal customer sudah nol / tidak memiliki sisa yang dapat diproses.'
                );
            }

            $payNow = roundPaymentMoney(
                (float)($posted['pay_now'] ?? 0)
            );

            $openingSign = (int)($opening['opening_sign'] ?? 1);

            if ($openingSign < 0) {
                /*
                 * Saldo Awal (-) adalah kredit customer:
                 * - nilai transaksi harus tetap negatif;
                 * - batas pemakaian memakai magnitudo sisa kredit.
                 */
                if ($payNow > 0.01) {
                    throw new Exception(
                        'Bayar Sekarang untuk Saldo Awal (-) / Kredit harus bernilai minus.'
                    );
                }

                if (abs($payNow) > $sisaOpening + 0.01) {
                    throw new Exception(
                        'Pemakaian Saldo Awal (-) melebihi sisa kredit. Sisa kredit: Rp ' .
                        number_format($sisaOpening, 2, ',', '.')
                    );
                }

                $selectedTotal -= $sisaOpening;
            } else {
                if ($payNow < -0.01) {
                    throw new Exception(
                        'Bayar Sekarang untuk Saldo Awal (+) tidak boleh negatif.'
                    );
                }

                if ($payNow > $sisaOpening + 0.01) {
                    throw new Exception(
                        'Bayar Sekarang untuk Saldo Awal melebihi sisa. Sisa: Rp ' .
                        number_format($sisaOpening, 2, ',', '.')
                    );
                }

                $selectedTotal += $sisaOpening;
            }

            $requestedPaymentTotal += $payNow;
            $absoluteRequestedPaymentTotal += abs($payNow);

            $validItems[] = [
                'source' => 'OPENING',
                'form_index' => (string)$posted['form_index'],
                'opening_id' => (int)$opening['opening_id'],
                'opening_effect_piutang' => (int)($posted['opening_effect_piutang'] ?? 0),
                'opening_sign' => (int)($opening['opening_sign'] ?? 1),
                'invoice_no' => '',
                'invoice_date' => (string)$opening['opening_date'],
                'shipping_no' => '',
                'shipping_date' => '',
                'shipping_amount' => abs((float)$opening['opening_balance']),
                'sisa_before' => $sisaOpening,
                'pay_now' => $payNow
            ];

            continue;
        }

        $shipping =
            getShippingPaymentData(
                $conn,
                $posted[
                    'invoice_no'
                ],
                $posted[
                    'shipping_no'
                ]
            );

        /*
         * Semua invoice/shipping yang dipilih harus sesuai customer form.
         */
        if (
            $customerId !==
            (string)$shipping['customer_id']
        ) {
            throw new Exception(
                'Invoice / Shipping yang dipilih bukan milik Customer form.'
            );
        }

        $sisaShipping =
            (float)$shipping[
                'sisa_shipping'
            ];

        if ($sisaShipping <= 0.01) {
            throw new Exception(
                'Shipping ' .
                $posted[
                    'shipping_no'
                ] .
                ' sudah lunas / tidak memiliki sisa piutang dan tidak dapat diproses kembali.'
            );
        }

        $payNow = roundPaymentMoney(
                (float)($posted['pay_now'] ?? 0)
            );

        if ($payNow > $sisaShipping + 0.01) {
            throw new Exception(
                'Bayar Sekarang untuk Shipping ' . $posted['shipping_no'] .
                ' melebihi sisa. Sisa: Rp ' . number_format($sisaShipping, 2, ',', '.')
            );
        }

        $selectedTotal += $sisaShipping;
        $requestedPaymentTotal += $payNow;
        $absoluteRequestedPaymentTotal += abs($payNow);

        $invoiceDateValue =
            !empty($shipping['invoice_date']) &&
            $shipping['invoice_date'] !== '0000-00-00'
                ? (string)$shipping['invoice_date']
                : null;

        $validItems[] = [
            'source' => 'INVOICE',
            'form_index' => (string)$posted['form_index'],
            'opening_id' => null,
            'opening_sign' => 1,
            'invoice_no' =>
                (string)$shipping[
                    'invoice_no'
                ],
            'invoice_date' =>
                $invoiceDateValue,
            'shipping_no' =>
                (string)$shipping[
                    'shipping_no'
                ],
            'shipping_date' =>
                (string)$shipping[
                    'shipping_date'
                ],
            'shipping_amount' =>
                (float)$shipping[
                    'shipping_amount'
                ],
            'sisa_before' => $sisaShipping,
            'pay_now' => $payNow
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDASI ARAH TRANSAKSI OPENING
    |--------------------------------------------------------------------------
    | Opening negatif adalah kredit/lebih customer dan BOLEH mengurangi
    | Invoice / Opening positif dalam transaksi yang sama.
    | Rule existing tetap: tidak digabung dengan retur atau titip.
    |--------------------------------------------------------------------------
    */
    $hasNegativeOpening = false;
    $hasNegativeCorrection = false;
    $hasPositiveDebtItem = false;

    foreach ($validItems as $validItem) {
        if (
            ($validItem['source'] ?? 'INVOICE') === 'OPENING' &&
            (int)($validItem['opening_sign'] ?? 1) < 0
        ) {
            $hasNegativeOpening = true;
        } elseif (($validItem['source'] ?? '') === 'CORRECTION') {
            $hasNegativeCorrection = true;
        } else {
            $hasPositiveDebtItem = true;
        }
    }

    if ($hasNegativeOpening && $nominalTitip > 0.0001) {
        throw new Exception(
            'Saldo Awal (-) / Kredit tidak boleh diselesaikan menggunakan Titip Uang.'
        );
    }

    /*
     * Saldo Awal (-) standalone:
     * - hanya ada item OPENING negatif;
     * - tidak ada Invoice / Saldo Awal (+);
     * - bukan proses netting ke piutang positif.
     *
     * Rule netting lama tetap berlaku bila kredit digabung dengan item positif.
     */
    $hasAnyNegativeCredit = $hasNegativeOpening || $hasNegativeCorrection;
    $isNegativeOpeningStandalone =
        $hasAnyNegativeCredit &&
        !$hasPositiveDebtItem;

    /*
     * Netting item positif dengan Saldo Awal (-) adalah transaksi valid.
     * requestedPaymentTotal dapat menjadi Rp 0 karena nilai positif dan
     * negatif saling menutup, tetapi user tetap benar-benar mengisi settlement.
     */
    $isOpeningCreditNetting =
        $hasAnyNegativeCredit &&
        $hasPositiveDebtItem &&
        $absoluteRequestedPaymentTotal > 0.01;

    /*
    |--------------------------------------------------------------------------
    | VALIDASI RETUR BERDASARKAN CUSTOMER
    |--------------------------------------------------------------------------
    | Retur berdiri sendiri sebagai kredit customer.
    | invoice_no / shipping_no asal retur (termasuk dokumen CP-MCP)
    | TIDAK dipakai untuk menghubungkan retur ke item pembayaran.
    |
    | Syarat retur hanya:
    | - return_id aktif / tidak Cancelled
    | - milik customer pembayaran yang sama
    | - belum dipakai pada pembayaran lain
    |--------------------------------------------------------------------------
    */
    foreach ($selectedReturnPosted as $rid => $requestedUse) {
        $validated = validateSelectedReturnByCustomer($conn, $rid, $customerId, $requestedUse);
        $validatedReturns[$rid] = $validated;
        $selectedReturnAmount += (float)$validated['use_amount'];
    }

    /* ALOKASI RETUR MANUAL - tidak mengubah skema transaksi legacy pada detail_bayar.
       Untuk transaksi baru dengan retur + invoice, Finance wajib memilih alokasi per invoice.
       Hubungan per retur dan invoice tersimpan terpisah pada bayar_return_allocation. */
    $returnAllocationByItem = [];
    $returnAllocationRecords = [];
    $targetItemsByFormIndex = [];
    foreach ($validItems as $vItem) {
        $vSource = (string)($vItem['source'] ?? 'INVOICE');
        $isPositive = $vSource === 'INVOICE' || ($vSource === 'OPENING' && (int)($vItem['opening_sign'] ?? 1) > 0);
        if ($isPositive && (float)($vItem['pay_now'] ?? 0) > 0.01) {
            $targetItemsByFormIndex[(string)$vItem['form_index']] = $vItem;
        }
    }
    if ($validatedReturns && $targetItemsByFormIndex) {
        $allocatedByReturn = [];
        foreach ($postedReturnAllocations as $formReturnIndex => $allocRows) {
            if (!is_array($allocRows)) throw new Exception('Format alokasi retur tidak valid.');
            if (!array_key_exists($formReturnIndex, $postedReturns)) throw new Exception('Nomor retur alokasi tidak ditemukan.');
            $retPosted = $postedReturns[$formReturnIndex];
            $retId = trim((string)($retPosted['return_id'] ?? ''));
            if (!isset($validatedReturns[$retId])) throw new Exception('Retur alokasi belum dipilih.');
            foreach ($allocRows as $formTargetIndex => $rawAmount) {
                $amount = roundPaymentMoney(parseNumber($rawAmount));
                if ($amount < 0) throw new Exception('Alokasi retur tidak boleh negatif.');
                if ($amount <= 0.01) continue;
                $targetIndex = (string)$formTargetIndex;
                if (!isset($targetItemsByFormIndex[$targetIndex])) throw new Exception('Invoice tujuan retur tidak dipilih atau tidak valid.');
                $target = $targetItemsByFormIndex[$targetIndex];
                $allocatedByReturn[$retId] = ($allocatedByReturn[$retId] ?? 0) + $amount;
                $returnAllocationByItem[$targetIndex] = ($returnAllocationByItem[$targetIndex] ?? 0) + $amount;
                $returnAllocationRecords[] = [
                    'return_id' => $retId,
                    'target_source' => (string)$target['source'],
                    'invoice_no' => (string)($target['invoice_no'] ?? ''),
                    'shipping_no' => (string)($target['shipping_no'] ?? ''),
                    'opening_id' => ($target['source'] === 'OPENING' ? (int)$target['opening_id'] : null),
                    'amount' => $amount
                ];
            }
        }
        foreach ($validatedReturns as $retId => $ret) {
            if (abs(($allocatedByReturn[$retId] ?? 0) - (float)$ret['use_amount']) > 0.01) {
                throw new Exception('Total alokasi Retur '.$retId.' harus sama dengan Dipakai Sekarang.');
            }
        }
        foreach ($targetItemsByFormIndex as $idx => $item) {
            if (($returnAllocationByItem[$idx] ?? 0) > (float)$item['pay_now'] + 0.01) {
                throw new Exception('Alokasi retur melebihi Bayar Sekarang pada Invoice/Saldo Awal tujuan.');
            }
        }
    } elseif ($validatedReturns && $selectedPosted) {
        /* Retur bersama kredit negatif tanpa piutang positif adalah transaksi
           existing yang ambigu. Jangan ubah cara settlement-nya secara diam-diam. */
        if (!$targetItemsByFormIndex) {
            throw new Exception('Retur bersama transaksi lain memerlukan Invoice/Saldo Awal (+) tujuan dengan Bayar Sekarang > 0.');
        }
    }
    /* Kelebihan retur yang tidak memiliki invoice tujuan tidak boleh dikonsumsi.
       Retur-only tetap menggunakan jalur existing, tidak dipaksakan alokasi. */
    $selectedTotal = roundPaymentMoney($selectedTotal);
    $requestedPaymentTotal = roundPaymentMoney($requestedPaymentTotal);
    $absoluteRequestedPaymentTotal = roundPaymentMoney($absoluteRequestedPaymentTotal);

    /*
     * Kredit Saldo Awal (-) tidak boleh dipakai melebihi nilai piutang
     * yang sedang diselesaikan. Nilai net Bayar Sekarang minimal Rp 0.
     */
    if (
        !$isNegativeOpeningStandalone &&
        $requestedPaymentTotal < -0.01
    ) {
        throw new Exception(
            'Pemakaian Saldo Awal (-) / Kredit melebihi nilai Invoice / Saldo Awal (+) yang diselesaikan.'
        );
    }

    $selectedReturnAmount =
        roundPaymentMoney(
            $selectedReturnAmount
        );

    /*
     * Retur mengurangi total yang harus dibayar.
     * Jika retur lebih besar dari tagihan, target pembayaran minimum Rp 0.
     * Selisih retur tidak otomatis menjadi titip uang.
     */
    $netPayable =
        max(
            $selectedTotal -
            $selectedReturnAmount,
            0
        );

    $netPayable =
        roundPaymentMoney(
            $netPayable
        );

    $totalBayar = roundPaymentMoney($totalBayar);

    /*
     * Bayar Sekarang = nilai piutang yang ingin diselesaikan.
     * Retur terlebih dahulu menjadi komponen penyelesaian.
     * Sisanya wajib sama dengan Cash/Transfer + Titip.
     */
    if ($targetItemsByFormIndex && $selectedReturnAmount > max($requestedPaymentTotal, 0) + 0.01) {
        throw new Exception('Total retur yang dipakai melebihi pelunasan net setelah kredit Saldo Awal/Koreksi. Kurangi Dipakai Sekarang.');
    }
    $returnAppliedToPayment = min(
        $selectedReturnAmount,
        max($requestedPaymentTotal, 0)
    );

    $requiredCashTitip = max(
        $requestedPaymentTotal - $returnAppliedToPayment,
        0
    );

    $returnAppliedToPayment = roundPaymentMoney($returnAppliedToPayment);
    $requiredCashTitip = roundPaymentMoney($requiredCashTitip);

    if (abs($totalBayar - $requiredCashTitip) > 0.01) {
        throw new Exception(
            'Total Cash/Transfer + Titip harus sama dengan sisa pembayaran setelah Retur. ' .
            'Bayar Sekarang: Rp ' . number_format($requestedPaymentTotal, 2, ',', '.') .
            ' | Retur Dipakai: Rp ' . number_format($returnAppliedToPayment, 2, ',', '.') .
            ' | Harus Cash/Titip: Rp ' . number_format($requiredCashTitip, 2, ',', '.') .
            ' | Cash/Titip: Rp ' . number_format($totalBayar, 2, ',', '.')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDASI BAYAR SEKARANG - SUPPORT PEMBAYARAN PARSIAL
    |--------------------------------------------------------------------------
    | Bayar Sekarang tidak boleh melebihi total sisa piutang terpilih.
    | Retur tidak menurunkan batas Bayar Sekarang; retur hanya menurunkan
    | kebutuhan Cash/Transfer + Titip.
    */
    if ($selectedTotal > 0 && $requestedPaymentTotal > $selectedTotal + 0.01) {
        throw new Exception(
            'Total Bayar Sekarang tidak boleh melebihi total sisa tagihan terpilih. ' .
            'Total tagihan: Rp ' . number_format($selectedTotal, 2, ',', '.') .
            ' | Bayar Sekarang: Rp ' . number_format($requestedPaymentTotal, 2, ',', '.')
        );
    }

    if (
        !$isNegativeOpeningStandalone &&
        !$isOpeningCreditNetting &&
        $absoluteRequestedPaymentTotal <= 0.0001 &&
        $netPayable > 0.0001 &&
        empty($validatedReturns)
    ) {
        throw new Exception(
            'Nominal pembayaran harus lebih dari Rp 0,00.'
        );
    }

    /*
     * Jika net payable Rp 0 karena Retur, transaksi tetap boleh disimpan.
     * Saldo Awal (-) standalone juga sah tanpa Retur karena ini adalah
     * penyelesaian kredit opening, bukan pembayaran invoice bernilai Rp 0.
     */
    if (
        !$isNegativeOpeningStandalone &&
        !$isOpeningCreditNetting &&
        $netPayable <= 0.0001 &&
        empty($validatedReturns)
    ) {
        throw new Exception(
            'Pembayaran Rp 0,00 hanya dapat disimpan jika No. Retur dipilih.'
        );
    }

    /*
     * Untuk transaksi retur-only, head_bayar.total_bayar menyimpan nilai
     * retur (positif) agar transaksi tidak lagi tercatat Rp 0,00. Nilai cash,
     * titip, dan detail_bayar.bayar_amount tetap Rp 0,00 supaya retur tidak
     * pernah terhitung sebagai penerimaan uang.
     */
    $storedTotalBayar = $totalBayar;

    /*
    |--------------------------------------------------------------------------
    | VALIDASI SALDO TITIP
    |--------------------------------------------------------------------------
    */
    if ($nominalTitip > 0.0001) {
        $stmt =
            mysqli_prepare(
                $conn,
                "
                SELECT
                    COALESCE(
                        SUM(
                            balance_amount
                        ),
                        0
                    ) AS saldo_titip
                FROM head_titip
                WHERE
                    customer_id = ?
                    AND balance_amount > 0
                FOR UPDATE
                "
            );

        mysqli_stmt_bind_param(
            $stmt,
            's',
            $customerId
        );

        mysqli_stmt_execute($stmt);

        $saldoRow =
            mysqli_fetch_assoc(
                mysqli_stmt_get_result(
                    $stmt
                )
            );

        mysqli_stmt_close($stmt);

        $saldoTitip =
            (float)(
                $saldoRow[
                    'saldo_titip'
                ]
                ?? 0
            );

        if (
            $nominalTitip >
            $saldoTitip + 0.0001
        ) {
            throw new Exception(
                'Nominal titip yang dipakai melebihi saldo titip uang customer.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | INSERT HEAD BAYAR
    |--------------------------------------------------------------------------
    */
    $stmtHead =
        mysqli_prepare(
            $conn,
            "
            INSERT INTO head_bayar
            (
                bayar_no,
                bayar_date,
                customer_id,
                customer_name,
                customer_address,
                customer_city,
                total_bayar,
                keterangan,
                bank_name,
                remarks,
                create_user,
                date_created
            )
            VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                NOW()
            )
            "
        );

    mysqli_stmt_bind_param(
        $stmtHead,
        'ssssssdssss',
        $bayarNo,
        $bayarDate,
        $customerId,
        $customerName,
        $customerAddress,
        $customerCity,
        $storedTotalBayar,
        $keterangan,
        $bankName,
        $remarks,
        $username
    );

    mysqli_stmt_execute(
        $stmtHead
    );

    mysqli_stmt_close(
        $stmtHead
    );

    /*
    |--------------------------------------------------------------------------
    | INSERT DETAIL BAYAR
    |--------------------------------------------------------------------------
    | Alokasi:
    | - Titip dipakai dahulu secara berurutan.
    | - Sisanya cash/transfer.
    | - bayar_amount per detail mengikuti kolom Bayar Sekarang dari form.
    | - Jika Bayar Sekarang lebih kecil dari sisa, item tetap Partial.
    | - Server memvalidasi kembali agar Bayar Sekarang tidak melebihi sisa database.
    |--------------------------------------------------------------------------
    */
    $remainingTitip =
        $nominalTitip;

    $remainingCash =
        $nominalBayar;

    /*
     * Total Saldo Awal (-) yang dipakai berfungsi sebagai kredit internal
     * untuk membiayai settlement item positif. Kredit ini bukan Cash/Titip.
     */
    $remainingOpeningCreditForPayment = 0.0;

    /*
     * Kredit opening hanya perlu dialokasikan ke item positif bila memang
     * sedang dipakai untuk netting. Untuk Saldo Awal (-) standalone,
     * kredit tersebut diselesaikan pada baris OPENING-nya sendiri dan
     * tidak boleh dianggap sebagai alokasi yang masih harus dihabiskan.
     */
    if (!$isNegativeOpeningStandalone) {
        foreach ($validItems as $creditItem) {
            if (
                (($creditItem['source'] ?? 'INVOICE') === 'OPENING' &&
                 (int)($creditItem['opening_sign'] ?? 1) < 0) ||
                ($creditItem['source'] ?? '') === 'CORRECTION'
            ) {
                $remainingOpeningCreditForPayment +=
                    abs(roundPaymentMoney((float)($creditItem['pay_now'] ?? 0)));
            }
        }
    }

    $remainingOpeningCreditForPayment =
        roundPaymentMoney($remainingOpeningCreditForPayment);

    /* Retur mengurangi kebutuhan uang nyata, tetapi bayar_amount Invoice tetap GROSS. */
    $remainingReturnCreditForCash = roundPaymentMoney($returnAppliedToPayment);

    $stmtDetail =
        mysqli_prepare(
            $conn,
            "
            INSERT INTO detail_bayar
            (
                bayar_no,
                invoice_no,
                shipping_no,
                opening_id,
                payment_source,
                opening_effect_piutang,
                return_id,
                invoice_date,
                invoice_amount,
                cash_amount,
                titip_amount,
                bayar_amount,
                sisa_after,
                remarks,
                create_user,
                date_created
            )
            VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?,
                NOW()
            )
            "
        );

    if (!$stmtDetail) {
        throw new Exception(
            'Gagal prepare INSERT detail_bayar: ' .
            mysqli_error($conn)
        );
    }

    $affectedInvoices = [];

    foreach (
        $validItems
        as $item
    ) {
        if (($item['source'] ?? '') === 'CORRECTION') {
            $amount = roundPaymentMoney((float)$item['pay_now']);
            $remaining = roundPaymentMoney(max((float)$item['sisa_before'] - abs($amount),0));
            $zero = 0.0;
            $blank = '';
            $nullId = null;
            $correctionId = (int)$item['correction_id'];
            $correctionSource = 'CORRECTION';
            $correctionRemarks = trim('Koreksi Invoice '.$item['correction_no'].' | '.$remarks);
            $correctionDate = $item['invoice_date'];
            $faceAmount = (float)$item['shipping_amount'];
            $stmtCorrection = mysqli_prepare($conn, "
                INSERT INTO detail_bayar
                (bayar_no,invoice_no,shipping_no,opening_id,payment_source,
                 opening_effect_piutang,return_id,invoice_date,invoice_amount,
                 cash_amount,titip_amount,bayar_amount,sisa_after,remarks,
                 create_user,date_created,correction_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?)
            ");
            mysqli_stmt_bind_param($stmtCorrection,'sssisissdddddssi',
                $bayarNo,$blank,$blank,$nullId,$correctionSource,$nullId,
                $blank,$correctionDate,$faceAmount,$zero,$zero,$amount,$remaining,
                $correctionRemarks,$username,$correctionId);
            mysqli_stmt_execute($stmtCorrection);
            mysqli_stmt_close($stmtCorrection);
            continue;
        }
        $sisaBefore =
            roundPaymentMoney(
                (float)$item[
                    'sisa_before'
                ]
            );

        /*
         * pay_now = nilai settlement pada item.
         *
         * OPENING (-):
         * - tetap disimpan negatif pada bayar_amount;
         * - tidak menggunakan Cash/Titip;
         * - magnitudonya mengurangi sisa kredit opening.
         *
         * Item positif:
         * - Retur tetap mengikuti algoritma existing;
         * - Saldo Awal (-) menjadi kredit internal yang mengurangi kebutuhan
         *   Cash/Titip tetapi TIDAK mengurangi nilai settlement invoice.
         *   Dengan demikian status/balance invoice tetap benar.
         */
        $requestedDetailSettlement = roundPaymentMoney(
            (float)($item['pay_now'] ?? 0)
        );
        $isNegativeOpening =
            ($item['source'] ?? 'INVOICE') === 'OPENING' &&
            (int)($item['opening_sign'] ?? 1) < 0;

        if ($isNegativeOpening) {
            if (
                $requestedDetailSettlement > 0.01 ||
                abs($requestedDetailSettlement) > $sisaBefore + 0.01
            ) {
                throw new Exception('Nilai Saldo Awal (-) per item tidak valid.');
            }

            $detailReturnApplied = 0.0;
            $detailOpeningCreditApplied = 0.0;
            $detailTitip = 0.0;
            $detailCash = 0.0;

            /*
             * Simpan tetap MINUS agar arah saldo awal tidak berubah menjadi plus.
             */
            $detailAmount = $requestedDetailSettlement;

            $sisaAfter = max(
                $sisaBefore - abs($requestedDetailSettlement),
                0
            );
        } else {
            if (
                $requestedDetailSettlement < -0.01 ||
                $requestedDetailSettlement > $sisaBefore + 0.01
            ) {
                throw new Exception('Nilai Bayar Sekarang per item tidak valid.');
            }

            /*
             * bayar_amount Invoice tetap sebesar settlement GROSS agar status
             * invoice lunas/partial tetap benar. Retur hanya mengurangi kebutuhan
             * Cash/Titip dan dicatat pada detail RETURN terpisah dengan nilai minus.
             */
            $detailAmount = roundPaymentMoney($requestedDetailSettlement);
            if ($validatedReturns && $targetItemsByFormIndex) {
                $detailReturnApplied = roundPaymentMoney((float)($returnAllocationByItem[(string)$item['form_index']] ?? 0));
            } else {
                $detailReturnApplied = min($remainingReturnCreditForCash, $detailAmount);
            }
            $remainingReturnCreditForCash -= $detailReturnApplied;
            if (abs($remainingReturnCreditForCash) < 0.0001) $remainingReturnCreditForCash = 0;

            $afterReturnNeeded = max($detailAmount - $detailReturnApplied, 0);
            $detailOpeningCreditApplied = min(
                $remainingOpeningCreditForPayment,
                $afterReturnNeeded
            );

            $moneyNeeded = max(
                $afterReturnNeeded - $detailOpeningCreditApplied,
                0
            );

            $remainingOpeningCreditForPayment -=
                $detailOpeningCreditApplied;

            if (abs($remainingOpeningCreditForPayment) < 0.0001) {
                $remainingOpeningCreditForPayment = 0;
            }

            $detailTitip = min(
                $remainingTitip,
                $moneyNeeded
            );

            $detailCash = $moneyNeeded - $detailTitip;

            if ($detailCash > $remainingCash + 0.01) {
                throw new Exception(
                    'Alokasi pembayaran cash/transfer tidak mencukupi.'
                );
            }

            $remainingTitip -=
                $detailTitip;

            $remainingCash -=
                $detailCash;

            $sisaAfter = max(
                $sisaBefore - $requestedDetailSettlement,
                0
            );
        }

        if (
            abs(
                $remainingTitip
            ) < 0.0001
        ) {
            $remainingTitip = 0;
        }

        if (
            abs(
                $remainingCash
            ) < 0.0001
        ) {
            $remainingCash = 0;
        }

        $detailRemarks = $remarks;
        $detailReturnId = '';

        /*
         * Normalisasi nominal sebelum INSERT agar tidak ada pecahan .50
         * yang lolos dari data lama atau manipulasi request.
         */
        $detailCash = roundPaymentMoney($detailCash);
        $detailTitip = roundPaymentMoney($detailTitip);
        $detailAmount = roundPaymentMoney($detailAmount);
        $sisaAfter = roundPaymentMoney($sisaAfter);

        $detailOpeningId =
            ($item['source'] ?? 'INVOICE') === 'OPENING'
                ? (int)$item['opening_id']
                : null;

        $detailPaymentSource =
            ($item['source'] ?? 'INVOICE') === 'OPENING'
                ? 'OPENING'
                : 'INVOICE';

        $detailOpeningEffectPiutang =
            ($item['source'] ?? 'INVOICE') === 'OPENING'
                ? (int)($item['opening_effect_piutang'] ?? 0)
                : null;

        mysqli_stmt_bind_param(
            $stmtDetail,
            'sssisissdddddss',
            $bayarNo,
            $item['invoice_no'],
            $item['shipping_no'],
            $detailOpeningId,
            $detailPaymentSource,
            $detailOpeningEffectPiutang,
            $detailReturnId,
            $item['invoice_date'],
            $item['shipping_amount'],
            $detailCash,
            $detailTitip,
            $detailAmount,
            $sisaAfter,
            $detailRemarks,
            $username
        );

        mysqli_stmt_execute(
            $stmtDetail
        );

        if (
            ($item['source'] ?? 'INVOICE') === 'INVOICE' &&
            trim((string)$item['invoice_no']) !== ''
        ) {
            $affectedInvoices[
                $item[
                    'invoice_no'
                ]
            ] = true;
        }
    }

    /*
     * PEMAKAIAN RETUR - satu baris per Retur terpilih.
     * bayar_amount disimpan NEGATIF sesuai rule Kartu Piutang Finance.
     * Contoh: R09JUL/26 dipakai 38.280 => pembayaran -38.280.
     * invoice_amount menyimpan nilai master Retur dan sisa_after menyimpan
     * sisa Retur setelah pemakaian sehingga mudah diaudit.
     */
    foreach ($validatedReturns as $retUse) {
        $blankInvoiceNo = '';
        $blankShippingNo = '';
        $blankInvoiceDate = null;
        $blankOpeningId = null;
        $returnPaymentSource = 'RETURN';
        $blankOpeningEffectPiutang = null;
        $detailReturnId = (string)$retUse['return_id'];
        $returnFaceAmount = roundPaymentMoney((float)$retUse['face_amount']);
        $returnPayAmount = -1 * roundPaymentMoney((float)$retUse['use_amount']);
        $returnSisaAfter = roundPaymentMoney((float)$retUse['available_after']);
        $zeroAmount = 0.0;
        $returnOnlyRemarks = $remarks !== '' ? $remarks : 'Pemakaian Retur Customer';

        mysqli_stmt_bind_param(
            $stmtDetail,
            'sssisissdddddss',
            $bayarNo,
            $blankInvoiceNo,
            $blankShippingNo,
            $blankOpeningId,
            $returnPaymentSource,
            $blankOpeningEffectPiutang,
            $detailReturnId,
            $blankInvoiceDate,
            $returnFaceAmount,
            $zeroAmount,
            $zeroAmount,
            $returnPayAmount,
            $returnSisaAfter,
            $returnOnlyRemarks,
            $username
        );
        mysqli_stmt_execute($stmtDetail);
    }

    mysqli_stmt_close(
        $stmtDetail
    );

    /*
     * Setelah seluruh detail selesai,
     * total alokasi harus habis.
     */
    if (
        abs($remainingReturnCreditForCash) > 0.01 ||
        abs($remainingCash) > 0.01 ||
        abs($remainingTitip) > 0.01 ||
        abs($remainingOpeningCreditForPayment) > 0.01
    ) {
        throw new Exception(
            'Alokasi pembayaran tidak seimbang. ' .
            'Sisa Cash: Rp ' .
            number_format(
                $remainingCash,
                2,
                ',',
                '.'
            ) .
            ' | Sisa Titip: Rp ' .
            number_format(
                $remainingTitip,
                2,
                ',',
                '.'
            ) .
            ' | Sisa Kredit Saldo Awal: Rp ' .
            number_format(
                $remainingOpeningCreditForPayment,
                2,
                ',',
                '.'
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | MUTASI TITIP UANG
    |--------------------------------------------------------------------------
    | Satu kali per bayar_no / customer,
    | walaupun detail bayar terdiri dari banyak invoice.
    |--------------------------------------------------------------------------
    */
    /* Persistensi alokasi eksplisit untuk Aging versi berikutnya.
       Tabel harus dibuat lebih dahulu melalui SQL migrasi terlampir.
       Jangan menambah return_id pada detail INVOICE karena akan memicu
       pengurangan nominal retur legacy untuk kedua kalinya. */
    if ($returnAllocationRecords) {
        $stmtAlloc = mysqli_prepare($conn, "INSERT INTO bayar_return_allocation
            (bayar_no, return_id, target_source, invoice_no, shipping_no, opening_id, allocated_amount, created_at)
            VALUES (?,?,?,?,?,?,?,NOW())");
        foreach ($returnAllocationRecords as $alloc) {
            $aSource = $alloc['target_source'];
            $aInvoice = $alloc['invoice_no'];
            $aShipping = $alloc['shipping_no'];
            $aOpening = $alloc['opening_id'];
            $aAmount = $alloc['amount'];
            mysqli_stmt_bind_param($stmtAlloc, 'sssssid', $bayarNo, $alloc['return_id'], $aSource, $aInvoice, $aShipping, $aOpening, $aAmount);
            mysqli_stmt_execute($stmtAlloc);
        }
        mysqli_stmt_close($stmtAlloc);
    }

    applyTitipUsage(
        $conn,
        $customerId,
        $customerName,
        $bayarNo,
        $bayarDate,
        $nominalTitip,
        $username
    );

    /*
    |--------------------------------------------------------------------------
    | UPDATE SELURUH INVOICE TERDAMPAK
    |--------------------------------------------------------------------------
    */
    foreach (
        array_keys(
            $affectedInvoices
        )
        as $invoiceNo
    ) {
        updateInvoicePaymentStatus(
            $conn,
            $invoiceNo,
            $username
        );
    }

    mysqli_commit($conn);

    redirectWithAlert(
        'success',
        ($hasNegativeOpening
            ? 'Penyelesaian Saldo Awal (-) berhasil disimpan dengan No. Bayar '
            : 'Pembayaran berhasil disimpan dengan No. Bayar ') .
        $bayarNo .
        ' untuk ' .
        count($validItems) .
        ' item piutang. Total Tagihan Rp ' .
        number_format(
            $selectedTotal,
            2,
            ',',
            '.'
        ) .
        (!empty($validatedReturns)
            ? ' | Retur dipakai ' . count($validatedReturns) . ' item Rp ' . number_format($selectedReturnAmount, 2, ',', '.')
            : '') .
        ' | Total Bayar Rp ' .
        number_format(
            $totalBayar,
            2,
            ',',
            '.'
        ) .
        ' | Sisa Setelah Pembayaran Rp ' .
        number_format(
            max($selectedTotal - $requestedPaymentTotal, 0),
            2,
            ',',
            '.'
        ) .
        '.',
        'pembayaran'
    );

} catch (Throwable $e) {
    mysqli_rollback($conn);

    redirectWithAlert(
        'error',
        $e->getMessage(),
        'add_bayar'
    );
}
