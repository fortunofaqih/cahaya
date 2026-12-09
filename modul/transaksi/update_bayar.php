<?php
// OTHER_CUSTOMER: tagihan tanpa Shipping menggunakan invoice_no dan shipping_no kosong pada pembayaran.
// Validasi tipe invoice di database; invoice normal tetap wajib memiliki Shipping.
/*
 * RULE NILAI RETUR CP-MCP:
 * - CP-MCP memakai grand_total.
 * - Retur normal memakai return_amount.
 */

// modul/transaksi/update_bayar.php
//
// CUT-OFF PIUTANG:
// - Cutoff resmi = 31-Jul-2026.
// - Invoice <= 31-Jul-2026 tidak boleh ditambahkan sebagai item baru.
// - PENGECUALIAN EDIT: invoice <= cutoff yang memang sudah tersimpan pada
//   bayar_no ini tetap boleh dipertahankan/diedit agar histori existing aman.
// - Validasi dilakukan server-side.
// Update Pembayaran Multi Invoice / Multi Shipping.
//
// Strategi aman:
// 1. Ambil seluruh detail lama.
// 2. Rollback titip lama.
// 3. Validasi seluruh Invoice/Shipping baru dengan mengabaikan bayar_no ini, termasuk kompatibilitas legacy single-shipping.
// 4. Hapus seluruh detail_bayar lama.
// 5. Update head_bayar.
// 6. Insert ulang detail_bayar baru dengan bayar_no yang SAMA.
// 7. Apply titip baru.
// 8. Hitung ulang semua invoice lama + baru yang terdampak.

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
    bkk_kayu_handle($conn,'create');
}


if (($_POST['bayar_no']??null)==='B-000000804') {
    require_once __DIR__.'/bayar_kredit_khusus.php';
    try { $ks=bkk_kayu_state($conn); if($ks['create']) throw new RuntimeException('Pembayaran referensi kredit Kayu Mas dikunci setelah penyesuaian.'); }
    catch(Throwable $e) { $_SESSION['alert']='<div class="alert alert-danger">'.bkk_escape($e->getMessage()).'</div>';header('Location: ../../index.php?page=edit_bayar&bayar_no=B-000000804');exit; }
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

    header("Location: ../../index.php?page=" . $page);
    exit;
}

function parseDateInput($value) {
    $value = trim((string)$value);

    foreach (['d-M-Y','Y-m-d','d-m-Y','d/m/Y'] as $fmt) {
        $dt = DateTime::createFromFormat($fmt, $value);
        if ($dt instanceof DateTime) {
            return $dt->format('Y-m-d');
        }
    }

    return null;
}

function parseNumber($value) {
    $value = trim((string)$value);
    if ($value === '') return 0.0;

    $value = str_ireplace('Rp', '', $value);
    $value = str_replace([' ', '.'], '', $value);
    $value = str_replace(',', '.', $value);

    return is_numeric($value) ? (float)$value : 0.0;
}

function isCpMcpDocument(string $value): bool {
    return stripos(trim($value), 'CP-MCP') !== false;
}

function rollbackTitipUsage($conn, $bayarNo, $username) {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT titip_no, amount_out
         FROM detail_titip
         WHERE transaction_type = 'PAKAI'
           AND ref_no = ?
         FOR UPDATE"
    );
    mysqli_stmt_bind_param($stmt, 's', $bayarNo);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($res)) {
        $titipNo = (string)$row['titip_no'];
        $amountOut = (float)$row['amount_out'];

        $stmtBack = mysqli_prepare(
            $conn,
            "UPDATE head_titip
             SET
                used_amount = GREATEST(COALESCE(used_amount,0) - ?, 0),
                balance_amount = COALESCE(balance_amount,0) + ?,
                status = 'Open',
                user_modified = ?,
                date_modified = NOW()
             WHERE titip_no = ?"
        );
        mysqli_stmt_bind_param(
            $stmtBack,
            'ddss',
            $amountOut,
            $amountOut,
            $username,
            $titipNo
        );
        mysqli_stmt_execute($stmtBack);
        mysqli_stmt_close($stmtBack);
    }
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare(
        $conn,
        "DELETE FROM detail_titip
         WHERE transaction_type = 'PAKAI'
           AND ref_no = ?"
    );
    mysqli_stmt_bind_param($stmt, 's', $bayarNo);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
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
    if ($amount <= 0.0001) return;

    $remaining = $amount;

    $stmt = mysqli_prepare(
        $conn,
        "SELECT titip_no, balance_amount
         FROM head_titip
         WHERE customer_id = ?
           AND balance_amount > 0
         ORDER BY titip_date ASC, titip_no ASC
         FOR UPDATE"
    );
    mysqli_stmt_bind_param($stmt, 's', $customerId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($res)) {
        if ($remaining <= 0.0001) break;

        $titipNo = (string)$row['titip_no'];
        $before = (float)$row['balance_amount'];
        $used = min($before, $remaining);
        $after = $before - $used;
        $status = $after <= 0.0001 ? 'Closed' : 'Open';

        $stmtUp = mysqli_prepare(
            $conn,
            "UPDATE head_titip
             SET
                used_amount = COALESCE(used_amount,0) + ?,
                balance_amount = balance_amount - ?,
                status = ?,
                user_modified = ?,
                date_modified = NOW()
             WHERE titip_no = ?"
        );
        mysqli_stmt_bind_param(
            $stmtUp,
            'ddsss',
            $used,
            $used,
            $status,
            $username,
            $titipNo
        );
        mysqli_stmt_execute($stmtUp);
        mysqli_stmt_close($stmtUp);

        $remarksTitip = 'Dipakai untuk pembayaran ' . $bayarNo;

        $stmtDet = mysqli_prepare(
            $conn,
            "INSERT INTO detail_titip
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
            VALUES (?, ?, ?, ?, 'PAKAI', ?, 0, ?, ?, 'PEMBAYARAN', '', ?, ?, NOW())"
        );
        mysqli_stmt_bind_param(
            $stmtDet,
            'sssssddss',
            $titipNo,
            $bayarDate,
            $customerId,
            $customerName,
            $bayarNo,
            $used,
            $after,
            $remarksTitip,
            $username
        );
        mysqli_stmt_execute($stmtDet);
        mysqli_stmt_close($stmtDet);

        $remaining -= $used;
    }

    mysqli_stmt_close($stmt);

    if ($remaining > 0.0001) {
        throw new Exception('Saldo titip uang tidak mencukupi.');
    }
}

function getShippingForUpdate(
    mysqli $conn,
    string $invoiceNo,
    string $shippingNo,
    string $excludeBayarNo
): array {
    if (
        isCpMcpDocument($invoiceNo) ||
        isCpMcpDocument($shippingNo)
    ) {
        throw new Exception(
            'Invoice / Shipping CP-MCP tidak boleh dijadikan transaksi pembayaran. ' .
            'Gunakan Retur Customer sebagai kredit standalone.'
        );
    }

    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            hi.invoice_no,
            hi.invoice_date,
            hi.customer_id,
            hi.customer_name,
            hi.customer_address,
            hi.customer_city,
            COALESCE(TRIM(di.shipping_no), '') AS shipping_no,
            MAX(di.shipping_date) AS shipping_date,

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
        "
    );

    mysqli_stmt_bind_param($stmt, 'ss', $invoiceNo, $shippingNo);
    mysqli_stmt_execute($stmt);

    $row = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    if (!$row) {
        throw new Exception(
            'Invoice / Shipping tidak ditemukan: ' .
            $invoiceNo . ' / ' . $shippingNo
        );
    }

    /*
     * CUT-OFF 31-Jul-2026.
     *
     * Invoice <= cutoff hanya boleh dipertahankan saat EDIT bila pasangan
     * invoice/shipping tersebut memang sudah menjadi detail pada bayar_no ini.
     * Ini menjaga pembayaran Agustus lama terhadap invoice Juli tetap dapat
     * diedit tanpa membuka invoice Juli sebagai pilihan baru.
     */
    $invoiceDateCutoff = (string)($row['invoice_date'] ?? '');

    if (
        $invoiceDateCutoff === '' ||
        $invoiceDateCutoff === '0000-00-00' ||
        $invoiceDateCutoff <= '2026-07-31'
    ) {
        $stmtCutoffExisting = mysqli_prepare(
            $conn,
            "
            SELECT 1
            FROM detail_bayar
            WHERE bayar_no = ?
              AND invoice_no = ?
              AND TRIM(COALESCE(shipping_no,'')) = TRIM(?)
              AND UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE')) = 'INVOICE'
            LIMIT 1
            FOR UPDATE
            "
        );

        mysqli_stmt_bind_param(
            $stmtCutoffExisting,
            'sss',
            $excludeBayarNo,
            $invoiceNo,
            $shippingNo
        );

        mysqli_stmt_execute($stmtCutoffExisting);
        $existingCutoffRow = mysqli_fetch_assoc(
            mysqli_stmt_get_result($stmtCutoffExisting)
        );
        mysqli_stmt_close($stmtCutoffExisting);

        if (!$existingCutoffRow) {
            throw new Exception(
                'Invoice ' . $invoiceNo .
                ' bertanggal sebelum / pada cutoff 31-Jul-2026 dan sudah termasuk Saldo Awal. ' .
                'Invoice tersebut tidak boleh ditambahkan sebagai item baru.'
            );
        }
    }

    /*
     * Hitung pembayaran selain bayar_no yang sedang diedit.
     */
    if ((int)$row['shipping_count'] === 1) {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT COALESCE(SUM(db.bayar_amount), 0) AS paid
            FROM detail_bayar db
            WHERE db.invoice_no = ?
              AND db.bayar_no <> ?
            FOR UPDATE
            "
        );

        mysqli_stmt_bind_param(
            $stmt,
            'ss',
            $invoiceNo,
            $excludeBayarNo
        );
    } else {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT COALESCE(SUM(db.bayar_amount), 0) AS paid
            FROM detail_bayar db
            WHERE db.invoice_no = ?
              AND TRIM(db.shipping_no) = ?
              AND db.bayar_no <> ?
            FOR UPDATE
            "
        );

        mysqli_stmt_bind_param(
            $stmt,
            'sss',
            $invoiceNo,
            $shippingNo,
            $excludeBayarNo
        );
    }

    mysqli_stmt_execute($stmt);

    $paidRow = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    $paidExceptCurrent = (float)($paidRow['paid'] ?? 0);

    /*
     * Hitung retur yang sudah dipakai oleh pembayaran LAIN.
     * Retur milik bayar_no yang sedang diedit dikeluarkan,
     * lalu akan divalidasi/dialokasikan kembali dari form edit.
     */
    if ((int)$row['shipping_count'] === 1) {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT COALESCE(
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
                  AND db.bayar_no <> ?
                  AND COALESCE(TRIM(db.return_id), '') <> ''
            ) used
                ON TRIM(hri.return_id) = used.return_id
            WHERE LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
            "
        );

        mysqli_stmt_bind_param(
            $stmt,
            'ss',
            $invoiceNo,
            $excludeBayarNo
        );
    } else {
        $stmt = mysqli_prepare(
            $conn,
            "
            SELECT COALESCE(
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
                  AND db.bayar_no <> ?
                  AND COALESCE(TRIM(db.return_id), '') <> ''
            ) used
                ON TRIM(hri.return_id) = used.return_id
            WHERE LOWER(COALESCE(hri.status, 'Open')) <> 'cancelled'
            "
        );

        mysqli_stmt_bind_param(
            $stmt,
            'sss',
            $invoiceNo,
            $shippingNo,
            $excludeBayarNo
        );
    }

    mysqli_stmt_execute($stmt);

    $returnRow = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);

    $returnExceptCurrent =
        (float)($returnRow['return_used'] ?? 0);

    $row['paid_except_current'] = $paidExceptCurrent;
    $row['return_except_current'] = $returnExceptCurrent;

    /*
     * SISA EFEKTIF sebelum transaksi ini:
     * Nilai Shipping - pembayaran lain - retur terpakai pembayaran lain.
     */
    $row['sisa_before_current'] = max(
        (float)$row['shipping_amount']
        - $paidExceptCurrent
        - $returnExceptCurrent,
        0
    );

    return $row;
}

function getCorrectionForUpdate(
    mysqli $conn, int $correctionId, string $customerId, string $bayarNo
): array {
    $stmt=mysqli_prepare($conn,"SELECT correction_id, correction_no, correction_date,
        customer_id, correction_amount FROM invoice_correction
        WHERE correction_id=? AND customer_id=?
          AND LOWER(COALESCE(status,'Active'))='active'
          AND correction_amount<0 LIMIT 1 FOR UPDATE");
    mysqli_stmt_bind_param($stmt,'is',$correctionId,$customerId);
    mysqli_stmt_execute($stmt);
    $row=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$row) throw new Exception('Koreksi Invoice tidak ditemukan, cancelled, atau bukan customer pembayaran.');
    if ((string)$row['correction_date'] < '2026-08-01') {
        $stmt=mysqli_prepare($conn,"SELECT 1 FROM detail_bayar WHERE bayar_no=?
            AND payment_source='CORRECTION' AND correction_id=? LIMIT 1 FOR UPDATE");
        mysqli_stmt_bind_param($stmt,'si',$bayarNo,$correctionId);
        mysqli_stmt_execute($stmt);
        $existing=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$existing) throw new Exception('Koreksi sebelum cutoff tidak boleh ditambahkan sebagai pilihan baru.');
    }
    $stmt=mysqli_prepare($conn,"SELECT COALESCE(SUM(ABS(bayar_amount)),0) AS used_other
        FROM detail_bayar WHERE payment_source='CORRECTION' AND correction_id=? AND bayar_no<>?");
    mysqli_stmt_bind_param($stmt,'is',$correctionId,$bayarNo);
    mysqli_stmt_execute($stmt);
    $used=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $row['sisa_before_current']=round(max(round(abs((float)$row['correction_amount']),0)-(float)$used['used_other'],0),0);
    return $row;
}

function getOpeningForUpdate(
    mysqli $conn,
    int $openingId,
    string $customerId,
    string $excludeBayarNo
): array {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT
            opening_id,
            opening_date,
            customer_id,
            customer_name,
            customer_city,
            opening_balance
         FROM customer_opening_balance
         WHERE opening_id = ?
           AND customer_id = ?
           AND LOWER(COALESCE(status,'Active')) = 'active'
           AND ABS(opening_balance) > 0.01
         LIMIT 1
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new Exception('Gagal prepare saldo awal: ' . mysqli_error($conn));
    }

    mysqli_stmt_bind_param($stmt,'is',$openingId,$customerId);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$row) {
        throw new Exception(
            'Saldo awal customer tidak ditemukan, tidak aktif, atau sudah bernilai nol.'
        );
    }

    $stmt = mysqli_prepare(
        $conn,
        "SELECT COALESCE(SUM(ABS(bayar_amount)),0) AS paid
         FROM detail_bayar
         WHERE payment_source = 'OPENING'
           AND opening_id = ?
           AND bayar_no <> ?
         FOR UPDATE"
    );
    mysqli_stmt_bind_param($stmt,'is',$openingId,$excludeBayarNo);
    mysqli_stmt_execute($stmt);
    $paidRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    $openingBalance = (float)($row['opening_balance'] ?? 0);
    $paidExceptCurrent = (float)($paidRow['paid'] ?? 0);

    $row['paid_except_current'] = $paidExceptCurrent;
    $row['opening_sign'] = $openingBalance < 0 ? -1 : 1;
    $row['sisa_before_current'] = max(
        abs($openingBalance) - $paidExceptCurrent,
        0
    );

    return $row;
}

function validateReturnByCustomer(
    mysqli $conn,
    string $returnId,
    string $customerId,
    string $currentBayarNo,
    float $requestedUse
): array {
    $requestedUse=round($requestedUse,0,PHP_ROUND_HALF_UP);
    if($returnId===''||$requestedUse<=0.0001) throw new Exception('No. Retur / nominal pemakaian Retur tidak valid.');

    $stmt=mysqli_prepare($conn,"SELECT return_id,return_date,return_amount,grand_total,invoice_no,shipping_no,customer_id,
        CASE WHEN UPPER(COALESCE(invoice_no,'')) LIKE '%CP-MCP%' OR UPPER(COALESCE(shipping_no,'')) LIKE '%CP-MCP%'
             THEN COALESCE(grand_total,0) ELSE COALESCE(return_amount,0) END AS effective_return_amount
        FROM head_retur_invoice WHERE return_id=? AND customer_id=? AND LOWER(COALESCE(status,'Open'))<>'cancelled'
        LIMIT 1 FOR UPDATE");
    mysqli_stmt_bind_param($stmt,'ss',$returnId,$customerId); mysqli_stmt_execute($stmt);
    $row=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)); mysqli_stmt_close($stmt);
    if(!$row) throw new Exception('No. Retur '.$returnId.' tidak ditemukan, cancelled, atau bukan milik customer pembayaran.');

    /*
     * CUT-OFF RETUR 31-Jul-2026:
     * Retur lama tidak boleh ditambahkan sebagai pilihan baru.
     * Pengecualian EDIT: bila return_id tersebut memang sudah terikat pada
     * bayar_no yang sedang diedit, histori existing tetap boleh dipertahankan.
     */
    $returnDate = (string)($row['return_date'] ?? '');
    if (
        $returnDate === '' ||
        $returnDate === '0000-00-00' ||
        $returnDate <= '2026-07-31'
    ) {
        $stmtExistingReturn = mysqli_prepare(
            $conn,
            "SELECT 1
             FROM detail_bayar
             WHERE bayar_no = ?
               AND TRIM(COALESCE(return_id,'')) = TRIM(?)
             LIMIT 1
             FOR UPDATE"
        );
        mysqli_stmt_bind_param($stmtExistingReturn,'ss',$currentBayarNo,$returnId);
        mysqli_stmt_execute($stmtExistingReturn);
        $existingReturn = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtExistingReturn));
        mysqli_stmt_close($stmtExistingReturn);

        if (!$existingReturn) {
            throw new Exception(
                'Retur '.$returnId.' bertanggal sebelum / pada cutoff 31-Jul-2026 dan sudah termasuk Saldo Awal.'
            );
        }
    }

    $face=round((float)($row['effective_return_amount']??0),0,PHP_ROUND_HALF_UP);

    $stmt=mysqli_prepare($conn,"SELECT
        COALESCE(SUM(CASE WHEN UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE'))='RETURN' THEN ABS(COALESCE(bayar_amount,0)) ELSE 0 END),0) AS used_new,
        MAX(CASE WHEN UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE'))<>'RETURN' OR ABS(COALESCE(bayar_amount,0))<=0.0001 THEN 1 ELSE 0 END) AS legacy_used
        FROM detail_bayar WHERE TRIM(COALESCE(return_id,''))=TRIM(?) AND bayar_no<>? FOR UPDATE");
    mysqli_stmt_bind_param($stmt,'ss',$returnId,$currentBayarNo); mysqli_stmt_execute($stmt);
    $u=mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)); mysqli_stmt_close($stmt);
    $available=((int)($u['legacy_used']??0)>0)?0.0:max($face-(float)($u['used_new']??0),0);
    $available=round($available,2);
    if($requestedUse>$available+0.01) throw new Exception('Pemakaian Retur '.$returnId.' melebihi sisa Retur. Sisa: Rp '.number_format($available,2,',','.'));
    return ['return_id'=>$returnId,'face_amount'=>$face,'use_amount'=>$requestedUse,'available_before'=>$available,'available_after'=>round(max($available-$requestedUse,0),2)];
}

function updateInvoiceBalance(
    mysqli $conn,
    string $invoiceNo,
    string $username
): void {
    $stmt = mysqli_prepare(
        $conn,
        "
        SELECT
            COALESCE((
                SELECT SUM(
                    CASE
                        WHEN COALESCE(di.total, 0) > 0
                            THEN COALESCE(di.total, 0)
                        ELSE COALESCE(di.subtotal, 0)
                    END
                )
                FROM det_invoice di
                WHERE di.invoice_no = ?
            ), 0) AS invoice_amount,

            COALESCE((
                SELECT SUM(db.bayar_amount)
                FROM detail_bayar db
                WHERE db.invoice_no = ?
            ), 0) AS paid_amount,

            COALESCE((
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
            ), 0) AS return_amount
        "
    );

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

    $invoiceAmount = (float)($row['invoice_amount'] ?? 0);
    $paid = (float)($row['paid_amount'] ?? 0);
    $retur = (float)($row['return_amount'] ?? 0);

    $balance = max(
        $invoiceAmount - $paid - $retur,
        0
    );

    if ($balance <= 0.0001) {
        $status = 'Paid';
    } elseif ($paid > 0.0001 || $retur > 0.0001) {
        $status = 'Partial';
    } else {
        $status = 'Open';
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
        $balance,
        $status,
        $username,
        $invoiceNo
    );

    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectWithAlert('error', 'Invalid request.');
}

$bayarNo = trim((string)($_POST['bayar_no'] ?? ''));
$bayarDate = parseDateInput($_POST['bayar_date'] ?? '');
$customerIdPosted = trim((string)($_POST['customer_id'] ?? ''));
$postedReturns = $_POST['returns'] ?? [];
if (!is_array($postedReturns)) $postedReturns = [];
$nominalCash = parseNumber($_POST['nominal_bayar'] ?? 0);
$pakaiTitip = isset($_POST['pakai_titip']) && (string)$_POST['pakai_titip'] === '1';
$nominalTitip = $pakaiTitip ? parseNumber($_POST['nominal_titip'] ?? 0) : 0.0;
$totalBayar = round($nominalCash + $nominalTitip, 2);
$keterangan = trim((string)($_POST['keterangan'] ?? ''));
$bankName = trim((string)($_POST['bank_name'] ?? ''));
$remarks = trim((string)($_POST['remarks'] ?? ''));
$postedItems = $_POST['items'] ?? [];
$postedReturnAllocations = $_POST['return_allocations'] ?? [];
if (!is_array($postedReturnAllocations)) $postedReturnAllocations = [];
$selectedReturnPosted = [];
foreach ($postedReturns as $retItem) {
    if (!is_array($retItem) || !isset($retItem['selected']) || (string)$retItem['selected'] !== '1') continue;
    $rid=trim((string)($retItem['return_id']??''));
    $use=round(parseNumber($retItem['use_amount']??0),2);
    if($rid===''||$use<=0.0001) continue;
    if(isset($selectedReturnPosted[$rid])) redirectWithAlert('error','No. Retur terpilih ganda: '.$rid,'edit_bayar&bayar_no='.urlencode($bayarNo));
    $selectedReturnPosted[$rid]=$use;
}
$username = $_SESSION['username'] ?? 'system';

if (
    $bayarNo === '' ||
    !$bayarDate ||
    $customerIdPosted === '' ||
    $keterangan === '' ||
    !is_array($postedItems)
) {
    redirectWithAlert(
        'error',
        'Data pembayaran belum lengkap.',
        'edit_bayar&bayar_no=' . urlencode($bayarNo)
    );
}

if ($nominalCash < 0 || $nominalTitip < 0) {
    redirectWithAlert(
        'error',
        'Nominal pembayaran tidak boleh negatif.',
        'edit_bayar&bayar_no=' . urlencode($bayarNo)
    );
}

$selectedPosted = [];

foreach ($postedItems as $formIndex => $item) {
    if (!is_array($item)) continue;

    $selected =
        isset($item['selected']) &&
        (string)$item['selected'] === '1';

    if (!$selected) continue;

    $source = strtoupper(trim((string)($item['source'] ?? 'INVOICE')));

    if (!in_array($source,['INVOICE','OPENING','CORRECTION'],true)) {
        redirectWithAlert(
            'error',
            'Sumber pembayaran tidak valid.',
            'edit_bayar&bayar_no=' . urlencode($bayarNo)
        );
    }

    if ($source === 'CORRECTION') {
        $cid = (int)($item['correction_id'] ?? 0);
        if ($cid <= 0) redirectWithAlert('error','ID Koreksi Invoice tidak valid.','edit_bayar&bayar_no='.urlencode($bayarNo));
        $key='CORRECTION|'.$cid;
        if (isset($selectedPosted[$key])) redirectWithAlert('error','Koreksi Invoice terpilih ganda.','edit_bayar&bayar_no='.urlencode($bayarNo));
        $selectedPosted[$key]=['source'=>'CORRECTION','correction_id'=>$cid,
            'pay_now'=>round(parseNumber($item['pay_now']??0),0), 'form_index'=>(string)$formIndex];
        continue;
    }

    if ($source === 'OPENING') {
        $openingId = (int)($item['opening_id'] ?? 0);

        if ($openingId <= 0) {
            redirectWithAlert(
                'error',
                'Saldo awal terpilih tidak memiliki opening_id yang valid.',
                'edit_bayar&bayar_no=' . urlencode($bayarNo)
            );
        }

        $key = 'OPENING|' . $openingId;

        if (isset($selectedPosted[$key])) {
            redirectWithAlert(
                'error',
                'Saldo awal terpilih ganda.',
                'edit_bayar&bayar_no=' . urlencode($bayarNo)
            );
        }

        /*
         * Tanda pay_now OPENING divalidasi lagi berdasarkan opening_balance
         * dari database. Saldo Awal (-) memang boleh bernilai negatif.
         */
        $payNow = parseNumber($item['pay_now'] ?? 0);

        $selectedPosted[$key] = [
            'source' => 'OPENING',
            'form_index' => (string)$formIndex,
            'opening_id' => $openingId,
            'opening_effect_piutang' => null,
            'invoice_no' => '',
            'shipping_no' => '',
            'pay_now' => $payNow
        ];
        continue;
    }

    $invoiceNo = trim((string)($item['invoice_no'] ?? ''));
    $shippingNo = trim((string)($item['shipping_no'] ?? ''));

    if ($invoiceNo === '') {
        redirectWithAlert(
            'error',
            'Ada Invoice / Shipping terpilih yang tidak lengkap.',
            'edit_bayar&bayar_no=' . urlencode($bayarNo)
        );
    }

    if (
        isCpMcpDocument($invoiceNo) ||
        isCpMcpDocument($shippingNo)
    ) {
        redirectWithAlert(
            'error',
            'Invoice / Shipping CP-MCP tidak boleh dijadikan transaksi pembayaran.',
            'edit_bayar&bayar_no=' . urlencode($bayarNo)
        );
    }

    $key = $invoiceNo . '|' . $shippingNo;

    if (isset($selectedPosted[$key])) {
        redirectWithAlert(
            'error',
            'Invoice / Shipping terpilih ganda: ' . $key,
            'edit_bayar&bayar_no=' . urlencode($bayarNo)
        );
    }

    $payNow = parseNumber($item['pay_now'] ?? 0);

    if ($payNow < 0) {
        redirectWithAlert(
            'error',
            'Nilai Bayar Sekarang invoice tidak boleh negatif.',
            'edit_bayar&bayar_no=' . urlencode($bayarNo)
        );
    }

    $selectedPosted[$key] = [
        'source' => 'INVOICE',
        'form_index' => (string)$formIndex,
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
        'edit_bayar&bayar_no=' . urlencode($bayarNo)
    );
}

mysqli_begin_transaction($conn);

try {
    /*
    |--------------------------------------------------------------------------
    | LOCK HEAD
    |--------------------------------------------------------------------------
    */
    $stmt = mysqli_prepare(
        $conn,
        "SELECT *
         FROM head_bayar
         WHERE bayar_no = ?
         LIMIT 1
         FOR UPDATE"
    );
    mysqli_stmt_bind_param($stmt, 's', $bayarNo);
    mysqli_stmt_execute($stmt);
    $oldHead = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$oldHead) {
        throw new Exception('Data pembayaran tidak ditemukan.');
    }

    if ((string)$oldHead['customer_id'] !== $customerIdPosted) {
        throw new Exception(
            'Customer pembayaran tidak boleh diganti saat edit.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | SIMPAN FLAG OPENING EXISTING
    |--------------------------------------------------------------------------
    | Flag ini teknis dan tidak diedit user.
    | Existing OPENING mempertahankan 0/1/NULL.
    | OPENING baru yang ditambahkan saat edit default = 1.
    |--------------------------------------------------------------------------
    */
    $existingOpeningEffectMap = [];

    $stmtOpeningFlag = mysqli_prepare(
        $conn,
        "SELECT opening_id, opening_effect_piutang
         FROM detail_bayar
         WHERE bayar_no = ?
           AND UPPER(COALESCE(NULLIF(TRIM(payment_source),''),'INVOICE')) = 'OPENING'
           AND COALESCE(opening_id,0) > 0"
    );

    if ($stmtOpeningFlag) {
        mysqli_stmt_bind_param($stmtOpeningFlag, 's', $bayarNo);
        mysqli_stmt_execute($stmtOpeningFlag);
        $resOpeningFlag = mysqli_stmt_get_result($stmtOpeningFlag);

        while ($rowOpeningFlag = mysqli_fetch_assoc($resOpeningFlag)) {
            $oid = (int)($rowOpeningFlag['opening_id'] ?? 0);
            if ($oid <= 0) {
                continue;
            }

            $existingOpeningEffectMap[$oid] =
                $rowOpeningFlag['opening_effect_piutang'] === null
                    ? null
                    : (int)$rowOpeningFlag['opening_effect_piutang'];
        }

        mysqli_stmt_close($stmtOpeningFlag);
    }

    /*
    |--------------------------------------------------------------------------
    | AMBIL INVOICE LAMA UNTUK RECALC
    |--------------------------------------------------------------------------
    */
    $affectedInvoices = [];

    $stmt = mysqli_prepare(
        $conn,
        "SELECT DISTINCT invoice_no
         FROM detail_bayar
         WHERE bayar_no = ?
         FOR UPDATE"
    );
    mysqli_stmt_bind_param($stmt, 's', $bayarNo);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    while ($row = mysqli_fetch_assoc($res)) {
        $invNo = trim((string)$row['invoice_no']);
        if ($invNo !== '') {
            $affectedInvoices[$invNo] = true;
        }
    }
    mysqli_stmt_close($stmt);

    /*
    |--------------------------------------------------------------------------
    | ROLLBACK TITIP LAMA
    |--------------------------------------------------------------------------
    */
    rollbackTitipUsage(
        $conn,
        $bayarNo,
        $username
    );

    /*
    |--------------------------------------------------------------------------
    | VALIDASI ITEM BARU
    |--------------------------------------------------------------------------
    */
    $validItems = [];
    $selectedTotal = 0.0;
    $requestedPaymentTotal = 0.0;
    $absoluteRequestedPaymentTotal = 0.0;
    $selectedReturnAmount = 0.0;
    $validatedReturns = [];

    foreach ($selectedPosted as $posted) {
        if (($posted['source'] ?? 'INVOICE') === 'CORRECTION') {
            $cor=getCorrectionForUpdate($conn,(int)$posted['correction_id'],$customerIdPosted,$bayarNo);
            $sisa=(float)$cor['sisa_before_current'];
            $payNow=round((float)$posted['pay_now'],0);
            if ($sisa<=0.01 || $payNow>=-0.01 || abs($payNow)>$sisa+0.01) {
                throw new Exception('Pemakaian Koreksi '.$cor['correction_no'].' harus minus dan tidak boleh melebihi sisa Rp '.number_format($sisa,2,',','.'));
            }
            $selectedTotal-=$sisa;
            $requestedPaymentTotal+=$payNow;
            $absoluteRequestedPaymentTotal+=abs($payNow);
            $validItems[]=[
                'source'=>'CORRECTION','form_index'=>(string)$posted['form_index'],'correction_id'=>(int)$cor['correction_id'],
                'correction_no'=>(string)$cor['correction_no'],
                'opening_id'=>null,'opening_sign'=>-1,'invoice_no'=>'',
                'invoice_date'=>(string)$cor['correction_date'],'shipping_no'=>'',
                'shipping_amount'=>round(abs((float)$cor['correction_amount']),0),
                'sisa_before'=>$sisa,'pay_now'=>$payNow
            ];
            continue;
        }
        if (($posted['source'] ?? 'INVOICE') === 'OPENING') {
            $opening = getOpeningForUpdate(
                $conn,
                (int)$posted['opening_id'],
                $customerIdPosted,
                $bayarNo
            );

            $sisa = round((float)$opening['sisa_before_current'],2);

            if ($sisa <= 0.01) {
                throw new Exception(
                    'Saldo awal customer sudah nol / tidak memiliki sisa yang dapat diproses.'
                );
            }

            $payNow = round((float)($posted['pay_now'] ?? 0), 2);

            $openingSign = (int)($opening['opening_sign'] ?? 1);

            if ($openingSign < 0) {
                if ($payNow > 0.01) {
                    throw new Exception(
                        'Bayar Sekarang untuk Saldo Awal (-) / Kredit harus bernilai minus.'
                    );
                }

                if (abs($payNow) > $sisa + 0.01) {
                    throw new Exception(
                        'Pemakaian Saldo Awal (-) melebihi sisa kredit sebelum transaksi ini. Sisa kredit: Rp ' .
                        number_format($sisa, 2, ',', '.')
                    );
                }

                $selectedTotal -= $sisa;
            } else {
                if ($payNow < -0.01) {
                    throw new Exception(
                        'Bayar Sekarang untuk Saldo Awal (+) tidak boleh negatif.'
                    );
                }

                if ($payNow > $sisa + 0.01) {
                    throw new Exception(
                        'Bayar Sekarang untuk Saldo Awal melebihi sisa sebelum transaksi ini. Sisa: Rp ' .
                        number_format($sisa, 2, ',', '.')
                    );
                }

                $selectedTotal += $sisa;
            }

            $requestedPaymentTotal += $payNow;
            $absoluteRequestedPaymentTotal += abs($payNow);

            $validItems[] = [
                'source' => 'OPENING',
                'form_index' => (string)$posted['form_index'],
                'opening_id' => (int)$opening['opening_id'],
                'opening_effect_piutang' =>
                    array_key_exists((int)$opening['opening_id'], $existingOpeningEffectMap)
                        ? $existingOpeningEffectMap[(int)$opening['opening_id']]
                        : 1,
                'opening_sign' => (int)($opening['opening_sign'] ?? 1),
                'invoice_no' => '',
                'invoice_date' => (string)$opening['opening_date'],
                'shipping_no' => '',
                'shipping_amount' => abs((float)$opening['opening_balance']),
                'sisa_before' => $sisa,
                'pay_now' => $payNow
            ];

            continue;
        }

        $shipping = getShippingForUpdate(
            $conn,
            $posted['invoice_no'],
            $posted['shipping_no'],
            $bayarNo
        );

        if ((string)$shipping['customer_id'] !== $customerIdPosted) {
            throw new Exception(
                'Semua Invoice / Shipping harus milik customer yang sama.'
            );
        }

        $sisa = round((float)$shipping['sisa_before_current'],2);

        if ($sisa <= 0.01) {
            throw new Exception(
                'Shipping ' . $posted['shipping_no'] .
                ' sudah lunas / tidak memiliki sisa piutang dan tidak dapat diproses kembali.'
            );
        }

        $payNow = round((float)($posted['pay_now'] ?? 0), 2);

        if ($payNow > $sisa + 0.01) {
            throw new Exception(
                'Bayar Sekarang untuk Shipping ' . $posted['shipping_no'] .
                ' melebihi sisa sebelum transaksi ini. Sisa: Rp ' .
                number_format($sisa, 2, ',', '.')
            );
        }

        $selectedTotal += $sisa;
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
            'invoice_no' => (string)$shipping['invoice_no'],
            'invoice_date' => $invoiceDateValue,
            'shipping_no' => (string)$shipping['shipping_no'],
            'shipping_amount' => (float)$shipping['shipping_amount'],
            'sisa_before' => $sisa,
            'pay_now' => $payNow
        ];

        $affectedInvoices[(string)$shipping['invoice_no']] = true;
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDASI ARAH TRANSAKSI OPENING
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
     * Saldo Awal (-) standalone tetap sah, termasuk bila disertai Retur.
     * Yang dimaksud standalone di sini: tidak ada Invoice / Saldo Awal (+).
     */
    $hasAnyNegativeCredit = $hasNegativeOpening || $hasNegativeCorrection;
    $isNegativeOpeningStandalone =
        $hasAnyNegativeCredit &&
        !$hasPositiveDebtItem;

    /*
     * Netting Invoice / Saldo Awal (+) dengan Saldo Awal (-) adalah valid.
     * Contoh NUR KHASAN:
     *   Invoice          +2.595.000
     *   Saldo Awal (-)   -2.595.000
     *   Cash/Titip                0
     *
     * requestedPaymentTotal bersifat SIGNED sehingga hasilnya dapat 0,
     * tetapi absoluteRequestedPaymentTotal tetap > 0 dan membuktikan bahwa
     * user memang mengisi settlement pada item-item tersebut.
     */
    $isOpeningCreditNetting =
        $hasAnyNegativeCredit &&
        $hasPositiveDebtItem &&
        $absoluteRequestedPaymentTotal > 0.01;

    /*
    |--------------------------------------------------------------------------
    | VALIDASI RETUR STANDALONE BERDASARKAN CUSTOMER
    |--------------------------------------------------------------------------
    */
    foreach ($selectedReturnPosted as $rid => $requestedUse) {
        $validated = validateReturnByCustomer($conn,$rid,$customerIdPosted,$bayarNo,$requestedUse);
        $validatedReturns[$rid]=$validated;
        $selectedReturnAmount += (float)$validated['use_amount'];
    }

    /* Same explicit return allocation as save_bayar.php. For edit, keep
     * RETURN standalone legacy intact; only combined return + debt needs mapping. */
    $returnAllocationRecords = [];
    $returnAllocationByItem = [];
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
                $amount = round(parseNumber($rawAmount), 0, PHP_ROUND_HALF_UP);
                if ($amount < 0) throw new Exception('Alokasi retur tidak boleh negatif.');
                if ($amount <= 0.01) continue;
                $idx = (string)$formTargetIndex;
                if (!isset($targetItemsByFormIndex[$idx])) throw new Exception('Invoice tujuan retur tidak dipilih atau tidak valid.');
                $target = $targetItemsByFormIndex[$idx];
                $allocatedByReturn[$retId] = ($allocatedByReturn[$retId] ?? 0) + $amount;
                $returnAllocationByItem[$idx] = ($returnAllocationByItem[$idx] ?? 0) + $amount;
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
            if (abs(($allocatedByReturn[$retId] ?? 0) - (float)$ret['use_amount']) > 0.01)
                throw new Exception('Total alokasi retur '.$retId.' harus sama dengan Dipakai Sekarang.');
        }
        foreach ($targetItemsByFormIndex as $idx => $item) {
            if (($returnAllocationByItem[$idx] ?? 0) > (float)$item['pay_now'] + 0.01)
                throw new Exception('Alokasi retur melebihi Bayar Sekarang pada Invoice/Saldo Awal tujuan.');
        }
        $resTable = mysqli_query($conn, "SHOW TABLES LIKE 'bayar_return_allocation'");
        if (!$resTable || mysqli_num_rows($resTable) === 0) throw new Exception('Tabel bayar_return_allocation belum dibuat.');
    } elseif ($validatedReturns && $selectedPosted) {
        throw new Exception('Retur bersama transaksi lain memerlukan Invoice/Saldo Awal (+) tujuan dengan Bayar Sekarang > 0.');
    }

    $selectedTotal = round($selectedTotal, 2);
    $selectedReturnAmount = round($selectedReturnAmount, 2);
    $requestedPaymentTotal = round($requestedPaymentTotal, 2);
    $absoluteRequestedPaymentTotal = round($absoluteRequestedPaymentTotal, 2);

    /*
     * Kredit Saldo Awal (-) tidak boleh dipakai melebihi nilai piutang
     * positif yang sedang diselesaikan.
     */
    if (
        !$isNegativeOpeningStandalone &&
        $requestedPaymentTotal < -0.01
    ) {
        throw new Exception(
            'Pemakaian Saldo Awal (-) / Kredit melebihi nilai Invoice / Saldo Awal (+) yang diselesaikan.'
        );
    }

    /*
     * Retur mengurangi total yang harus dibayar.
     * Minimum target pembayaran adalah Rp 0.
     */
    $netPayable = max(
        $selectedTotal - $selectedReturnAmount,
        0
    );

    $netPayable = round($netPayable, 2);
    $totalBayar = round($totalBayar, 2);

    /*
     * DEFINISI BARU:
     * - Bayar Sekarang = nilai piutang yang ingin diselesaikan.
     * - Retur = salah satu komponen penyelesaian.
     * - Cash/Transfer + Titip hanya membayar sisa setelah porsi retur.
     *
     * Contoh:
     * Sisa 940.000, Bayar Sekarang 940.000, Retur 940.000
     * => Cash/Titip wajib 0.
     */
    $returnAppliedToPayment = min(
        $selectedReturnAmount,
        max($requestedPaymentTotal, 0)
    );

    $cashTitipRequired = max(
        $requestedPaymentTotal - $returnAppliedToPayment,
        0
    );

    $returnAppliedToPayment = round($returnAppliedToPayment, 2);
    $cashTitipRequired = round($cashTitipRequired, 2);

    if (abs($totalBayar - $cashTitipRequired) > 0.01) {
        throw new Exception(
            'Total Cash/Transfer + Titip harus sama dengan sisa pembayaran setelah Retur. ' .
            'Bayar Sekarang: Rp ' . number_format($requestedPaymentTotal, 2, ',', '.') .
            ' | Retur: Rp ' . number_format($returnAppliedToPayment, 2, ',', '.') .
            ' | Harus Cash/Titip: Rp ' . number_format($cashTitipRequired, 2, ',', '.') .
            ' | Cash/Titip: Rp ' . number_format($totalBayar, 2, ',', '.')
        );
    }

    if (!($hasNegativeCorrection && !$hasPositiveDebtItem) &&
        $requestedPaymentTotal > $selectedTotal + 0.01) {
        throw new Exception(
            'Total Bayar Sekarang tidak boleh melebihi total sisa tagihan terpilih. ' .
            'Maksimal Bayar Sekarang: Rp ' . number_format($selectedTotal, 2, ',', '.')
        );
    }

    if (
        !$isNegativeOpeningStandalone &&
        !$isOpeningCreditNetting &&
        $absoluteRequestedPaymentTotal <= 0.0001 &&
        $netPayable > 0.0001 &&
        empty($validatedReturns)
    ) {
        throw new Exception('Isi Bayar Sekarang minimal pada satu item.');
    }

    if (
        !$isNegativeOpeningStandalone &&
        !$isOpeningCreditNetting &&
        $netPayable <= 0.0001 &&
        empty($validatedReturns)
    ) {
        throw new Exception(
            'Pembayaran Rp 0,00 hanya diperbolehkan jika No. Retur dipilih.'
        );
    }

    /*
     * Retur-only disimpan sebesar nilai retur pada head. Komponen cash/titip
     * dan bayar_amount detail tetap nol karena tidak ada uang yang diterima.
     */
    $storedTotalBayar = $totalBayar;

    /*
    |--------------------------------------------------------------------------
    | CEK SALDO TITIP SETELAH ROLLBACK LAMA
    |--------------------------------------------------------------------------
    */
    if ($nominalTitip > 0.0001) {
        $stmt = mysqli_prepare(
            $conn,
            "SELECT COALESCE(SUM(balance_amount),0) AS saldo
             FROM head_titip
             WHERE customer_id = ?
               AND balance_amount > 0
             FOR UPDATE"
        );
        mysqli_stmt_bind_param($stmt, 's', $customerIdPosted);
        mysqli_stmt_execute($stmt);
        $saldoRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        $saldo = (float)($saldoRow['saldo'] ?? 0);

        if ($nominalTitip > $saldo + 0.0001) {
            throw new Exception(
                'Nominal titip melebihi saldo titip uang customer.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE DETAIL LAMA
    |--------------------------------------------------------------------------
    */
    $stmt = mysqli_prepare(
        $conn,
        "DELETE FROM detail_bayar
         WHERE bayar_no = ?"
    );
    mysqli_stmt_bind_param($stmt, 's', $bayarNo);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    /*
    |--------------------------------------------------------------------------
    | UPDATE HEAD BAYAR
    |--------------------------------------------------------------------------
    */
    $customerName = (string)$oldHead['customer_name'];
    $customerAddress = (string)$oldHead['customer_address'];
    $customerCity = (string)$oldHead['customer_city'];

    if (
        $validItems &&
        ($validItems[0]['source'] ?? 'INVOICE') === 'INVOICE' &&
        trim((string)$validItems[0]['invoice_no']) !== ''
    ) {
        $firstInvoice = $validItems[0]['invoice_no'];

        $stmt = mysqli_prepare(
            $conn,
            "SELECT
                customer_name,
                customer_address,
                customer_city
             FROM head_invoice
             WHERE invoice_no = ?
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 's', $firstInvoice);
        mysqli_stmt_execute($stmt);
        $custRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if ($custRow) {
            $customerName = (string)$custRow['customer_name'];
            $customerAddress = (string)$custRow['customer_address'];
            $customerCity = (string)$custRow['customer_city'];
        }
    }

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE head_bayar
         SET
            bayar_date = ?,
            customer_id = ?,
            customer_name = ?,
            customer_address = ?,
            customer_city = ?,
            total_bayar = ?,
            keterangan = ?,
            bank_name = ?,
            remarks = ?,
            user_modified = ?,
            date_modified = NOW()
         WHERE bayar_no = ?"
    );
    mysqli_stmt_bind_param(
        $stmt,
        'sssssdsssss',
        $bayarDate,
        $customerIdPosted,
        $customerName,
        $customerAddress,
        $customerCity,
        $storedTotalBayar,
        $keterangan,
        $bankName,
        $remarks,
        $username,
        $bayarNo
    );
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    /*
    |--------------------------------------------------------------------------
    | INSERT DETAIL BARU DENGAN BAYAR_NO YANG SAMA
    |--------------------------------------------------------------------------
    */
    $remainingTitip = $nominalTitip;
    $remainingCash = $nominalCash;

    /*
     * Saldo Awal (-) adalah kredit internal customer.
     * Kredit ini mengurangi kebutuhan uang nyata pada item positif.
     */
    $remainingOpeningCreditForPayment = 0.0;

    if (!$isNegativeOpeningStandalone) {
        foreach ($validItems as $creditItem) {
            if (
                (($creditItem['source'] ?? 'INVOICE') === 'OPENING' &&
                 (int)($creditItem['opening_sign'] ?? 1) < 0) ||
                ($creditItem['source'] ?? '') === 'CORRECTION'
            ) {
                $remainingOpeningCreditForPayment +=
                    abs(round((float)($creditItem['pay_now'] ?? 0), 2));
            }
        }
    }

    $remainingOpeningCreditForPayment =
        round($remainingOpeningCreditForPayment, 2);

    /* Retur mengurangi kebutuhan uang nyata, tetapi bayar_amount Invoice tetap GROSS. */
    $remainingReturnCreditForCash = round($returnAppliedToPayment, 2);

    /*
     * Retur merupakan bagian dari nilai Bayar Sekarang.
     * Porsi retur dialokasikan terlebih dahulu, sehingga bayar_amount
     * yang disimpan hanya porsi uang nyata (Cash/Transfer + Titip).
     */
    /*
     * return_id standalone disimpan hanya sekali pada detail pertama.
     */
    $stmtDetail = mysqli_prepare(
        $conn,
        "INSERT INTO detail_bayar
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
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
    );

    foreach ($validItems as $item) {
        if (($item['source'] ?? '') === 'CORRECTION') {
            $amt=round((float)$item['pay_now'],0);
            $remaining=round(max((float)$item['sisa_before']-abs($amt),0),0);
            $zero=0.0; $blank=''; $nullId=null;
            $correctionId=(int)$item['correction_id'];
            $correctionSource='CORRECTION';
            $correctionRemarks=trim('Koreksi Invoice '.$item['correction_no'].' | '.$remarks);
            $correctionDate=(string)$item['invoice_date'];
            $faceAmount=(float)$item['shipping_amount'];
            $stmtCor=mysqli_prepare($conn,"INSERT INTO detail_bayar
                (bayar_no,invoice_no,shipping_no,opening_id,payment_source,
                 opening_effect_piutang,return_id,invoice_date,invoice_amount,
                 cash_amount,titip_amount,bayar_amount,sisa_after,remarks,
                 create_user,date_created,correction_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?)");
            mysqli_stmt_bind_param($stmtCor,'sssisissdddddssi',
                $bayarNo,$blank,$blank,$nullId,$correctionSource,$nullId,
                $blank,$correctionDate,$faceAmount,$zero,$zero,$amt,$remaining,
                $correctionRemarks,$username,$correctionId);
            mysqli_stmt_execute($stmtCor);
            mysqli_stmt_close($stmtCor);
            continue;
        }
        $sisaBefore = round(
            (float)$item['sisa_before'],
            2
        );

        /*
         * Bayar Sekarang = nilai settlement pada item.
         *
         * Saldo Awal (-) disimpan tetap negatif dan tidak memakai Cash/Titip.
         * Pada item positif, kredit Saldo Awal (-) mengurangi kebutuhan uang
         * nyata tanpa mengurangi nilai settlement invoice.
         */
        $requestedDetailAmount = round((float)($item['pay_now'] ?? 0), 2);

        $isNegativeOpening =
            ($item['source'] ?? 'INVOICE') === 'OPENING' &&
            (int)($item['opening_sign'] ?? 1) < 0;

        if ($isNegativeOpening) {
            if (
                $requestedDetailAmount > 0.01 ||
                abs($requestedDetailAmount) > $sisaBefore + 0.01
            ) {
                throw new Exception('Nilai Saldo Awal (-) per item tidak valid.');
            }

            $detailReturnApplied = 0.0;
            $detailOpeningCreditApplied = 0.0;
            $detailAmount = $requestedDetailAmount;
            $detailTitip = 0.0;
            $detailCash = 0.0;

            $sisaAfter = max(
                $sisaBefore - abs($requestedDetailAmount),
                0
            );
        } else {
            if (
                $requestedDetailAmount < -0.01 ||
                $requestedDetailAmount > $sisaBefore + 0.01
            ) {
                throw new Exception('Nilai Bayar Sekarang per item tidak valid.');
            }

            /*
             * Retur tetap mengikuti algoritma existing dan dikurangkan dari
             * bayar_amount karena retur sudah dihitung terpisah pada invoice.
             */
            /* bayar_amount Invoice tetap GROSS; Retur dicatat terpisah NEGATIF. */
            $detailAmount = round($requestedDetailAmount, 2);
            $detailReturnApplied = $returnAllocationRecords
                ? (float)($returnAllocationByItem[(string)$item['form_index']] ?? 0.0)
                : min($remainingReturnCreditForCash, $detailAmount);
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

            $detailCash =
                $moneyNeeded -
                $detailTitip;

            if ($detailCash > $remainingCash + 0.01) {
                throw new Exception(
                    'Alokasi Cash / Transfer tidak mencukupi.'
                );
            }

            $remainingTitip -= $detailTitip;
            $remainingCash -= $detailCash;

            if (abs($remainingTitip) < 0.0001) $remainingTitip = 0;
            if (abs($remainingCash) < 0.0001) $remainingCash = 0;

            $sisaAfter = max(
                $sisaBefore - $requestedDetailAmount,
                0
            );
        }
        $detailReturnId = '';

        $detailOpeningId =
            ($item['source'] ?? 'INVOICE') === 'OPENING'
                ? (int)$item['opening_id']
                : null;

        $detailPaymentSource =
            ($item['source'] ?? 'INVOICE') === 'OPENING'
                ? 'OPENING'
                : 'INVOICE';

        $detailOpeningEffectPiutang = null;

        if (($item['source'] ?? 'INVOICE') === 'OPENING') {
            $rawOpeningEffect = $item['opening_effect_piutang'] ?? null;
            $detailOpeningEffectPiutang =
                $rawOpeningEffect === null
                    ? null
                    : (int)$rawOpeningEffect;
        }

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
            $remarks,
            $username
        );

        mysqli_stmt_execute($stmtDetail);
    }

    /* Pemakaian Retur: satu baris per return_id, nilai pembayaran NEGATIF. */
    foreach ($validatedReturns as $retUse) {
        $blankInvoiceNo=''; $blankShippingNo=''; $blankInvoiceDate=null; $blankOpeningId=null;
        $returnPaymentSource='RETURN'; $blankOpeningEffectPiutang=null; $detailReturnId=(string)$retUse['return_id'];
        $returnFaceAmount=round((float)$retUse['face_amount'],2);
        $returnPayAmount=-1*round((float)$retUse['use_amount'],2);
        $returnSisaAfter=round((float)$retUse['available_after'],2);
        $zeroAmount=0.0;
        $returnOnlyRemarks=$remarks!==''?$remarks:'Pemakaian Retur Customer';
        mysqli_stmt_bind_param($stmtDetail,'sssisissdddddss',$bayarNo,$blankInvoiceNo,$blankShippingNo,$blankOpeningId,$returnPaymentSource,$blankOpeningEffectPiutang,$detailReturnId,$blankInvoiceDate,$returnFaceAmount,$zeroAmount,$zeroAmount,$returnPayAmount,$returnSisaAfter,$returnOnlyRemarks,$username);
        mysqli_stmt_execute($stmtDetail);
    }

    mysqli_stmt_close($stmtDetail);

    if (
        abs($remainingTitip) > 0.01 ||
        abs($remainingCash) > 0.01 ||
        abs($remainingOpeningCreditForPayment) > 0.01
    ) {
        throw new Exception(
            'Alokasi pembayaran tidak seimbang. ' .
            'Sisa Kredit Saldo Awal: Rp ' .
            number_format($remainingOpeningCreditForPayment, 2, ',', '.')
        );
    }

    /* Refresh only allocation entries belonging to this bayar_no.
     * Never change legacy head/detail payment amounts solely for allocation. */
    $resTable = mysqli_query($conn, "SHOW TABLES LIKE 'bayar_return_allocation'");
    if ($resTable && mysqli_num_rows($resTable) > 0) {
        $stmtDeleteAlloc = mysqli_prepare($conn, "DELETE FROM bayar_return_allocation WHERE bayar_no = ?");
        mysqli_stmt_bind_param($stmtDeleteAlloc, 's', $bayarNo);
        mysqli_stmt_execute($stmtDeleteAlloc);
        mysqli_stmt_close($stmtDeleteAlloc);
        if ($returnAllocationRecords) {
            $stmtAlloc = mysqli_prepare($conn, "INSERT INTO bayar_return_allocation
                (bayar_no, return_id, target_source, invoice_no, shipping_no, opening_id, allocated_amount, created_at)
                VALUES (?,?,?,?,?,?,?,NOW())");
            foreach ($returnAllocationRecords as $alloc) {
                $aRet = $alloc['return_id']; $aSource = $alloc['target_source'];
                $aInv = $alloc['invoice_no']; $aShip = $alloc['shipping_no'];
                $aOpen = $alloc['opening_id']; $aAmt = $alloc['amount'];
                mysqli_stmt_bind_param($stmtAlloc, 'sssssid', $bayarNo, $aRet, $aSource, $aInv, $aShip, $aOpen, $aAmt);
                mysqli_stmt_execute($stmtAlloc);
            }
            mysqli_stmt_close($stmtAlloc);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | APPLY TITIP BARU
    |--------------------------------------------------------------------------
    */
    applyTitipUsage(
        $conn,
        $customerIdPosted,
        $customerName,
        $bayarNo,
        $bayarDate,
        $nominalTitip,
        $username
    );

    /*
    |--------------------------------------------------------------------------
    | RECALC SEMUA INVOICE LAMA + BARU
    |--------------------------------------------------------------------------
    */
    foreach (array_keys($affectedInvoices) as $invoiceNo) {
        updateInvoiceBalance(
            $conn,
            $invoiceNo,
            $username
        );
    }

    mysqli_commit($conn);

    redirectWithAlert(
        'success',
        'Pembayaran ' . $bayarNo .
        ' berhasil diupdate untuk ' .
        count($validItems) .
        ' item piutang. ' .
        'Total Tagihan Rp ' .
        number_format($selectedTotal, 2, ',', '.') .
        (!empty($validatedReturns)
            ? ' | Retur dipakai ' . count($validatedReturns) . ' item Rp ' . number_format($selectedReturnAmount, 2, ',', '.')
            : '') .
        ' | Total Bayar Rp ' .
        number_format($totalBayar, 2, ',', '.') .
        ' | Sisa Setelah Pembayaran Rp ' .
        number_format(max($selectedTotal - $requestedPaymentTotal, 0), 2, ',', '.') .
        '.',
        'pembayaran'
    );

} catch (Throwable $e) {
    mysqli_rollback($conn);

    redirectWithAlert(
        'error',
        $e->getMessage(),
        'edit_bayar&bayar_no=' . urlencode($bayarNo)
    );
}
