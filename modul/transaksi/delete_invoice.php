<?php
// modul/transaksi/delete_invoice.php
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

$invoiceNo = trim((string)($_GET['invoice_no'] ?? $_POST['invoice_no'] ?? $_GET['id'] ?? ''));
if ($invoiceNo === '') {
    $_SESSION['alert'] = '<div class="alert alert-danger">Invoice No kosong.</div>';
    header('Location: ../../index.php?page=invoice');
    exit;
}

$stmt = mysqli_prepare($conn, "SELECT invoice_no, invoice_type, invoice_date, customer_name, grand_total FROM head_invoice WHERE invoice_no = ? LIMIT 1");
if (!$stmt) die('Gagal prepare invoice: ' . mysqli_error($conn));
mysqli_stmt_bind_param($stmt, 's', $invoiceNo);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$invoice = $res ? mysqli_fetch_assoc($res) : null;
mysqli_stmt_close($stmt);
if (!$invoice) {
    $_SESSION['alert'] = '<div class="alert alert-danger">Invoice tidak ditemukan.</div>';
    header('Location: ../../index.php?page=invoice');
    exit;
}
$isOther = strtoupper(trim((string)($invoice['invoice_type'] ?? ''))) === 'OTHER_CUSTOMER';

/* Pengaman khusus OTHER_CUSTOMER; alur delete invoice normal existing tidak diubah. */
function tableAvailable(mysqli $conn, string $name): bool {
    $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    mysqli_stmt_bind_param($stmt, 's', $name);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return (int)($row['total'] ?? 0) > 0;
}
function countInvoiceReference(mysqli $conn, string $table, string $column, string $invoiceNo): int {
    // Nama tabel/kolom harus konstanta internal, bukan input dari request.
    $sql = "SELECT COUNT(*) AS n FROM `$table` WHERE `$column` = ?";
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 's', $invoiceNo);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return (int)($row['n'] ?? 0);
}
function checkOtherInvoiceReferences(mysqli $conn, string $invoiceNo): void {
    $linked = [
        ['detail_bayar', 'invoice_no', 'pembayaran'],
        ['head_retur_invoice', 'invoice_no', 'retur'],
        ['invoice_correction', 'invoice_no', 'koreksi invoice'],
        ['bayar_return_allocation', 'invoice_no', 'alokasi retur'],
    ];
    foreach ($linked as [$table, $column, $label]) {
        if (!tableAvailable($conn, $table)) continue;
        // Beberapa instalasi memakai nama kolom berbeda; jangan lakukan delete bila skema belum terverifikasi.
        $stmtCol = mysqli_prepare($conn, 'SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        mysqli_stmt_bind_param($stmtCol, 'ss', $table, $column);
        mysqli_stmt_execute($stmtCol);
        $colRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCol));
        mysqli_stmt_close($stmtCol);
        if ((int)($colRow['n'] ?? 0) === 0) continue;
        if (countInvoiceReference($conn, $table, $column, $invoiceNo) > 0) {
            throw new RuntimeException('Tidak dapat menghapus: invoice sudah terkait ' . $label . '. Periksa transaksi terkait terlebih dahulu.');
        }
    }
}

if ($isOther && empty($_SESSION['csrf_delete_invoice_other'])) {
    $_SESSION['csrf_delete_invoice_other'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isOther) {
        $postInvoice = trim((string)($_POST['invoice_no'] ?? ''));
        if ($postInvoice !== $invoiceNo || !hash_equals((string)($_SESSION['csrf_delete_invoice_other'] ?? ''), (string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(400);
            exit('Permintaan penghapusan tidak valid. Muat ulang halaman konfirmasi.');
        }
    }
    mysqli_begin_transaction($conn);
    try {
        if ($isOther) {
            // Lock header untuk menghindari delete bersamaan dengan proses lain.
            $lockStmt = mysqli_prepare($conn, 'SELECT invoice_type FROM head_invoice WHERE invoice_no = ? FOR UPDATE');
            mysqli_stmt_bind_param($lockStmt, 's', $invoiceNo);
            mysqli_stmt_execute($lockStmt);
            $lockRow = mysqli_fetch_assoc(mysqli_stmt_get_result($lockStmt));
            mysqli_stmt_close($lockStmt);
            if (!$lockRow || strtoupper(trim((string)$lockRow['invoice_type'])) !== 'OTHER_CUSTOMER') {
                throw new RuntimeException('Invoice tidak ditemukan atau jenis invoice berubah.');
            }
            checkOtherInvoiceReferences($conn, $invoiceNo);
            $stmtManual = mysqli_prepare($conn, 'DELETE FROM det_invoice_manual WHERE invoice_no = ?');
            mysqli_stmt_bind_param($stmtManual, 's', $invoiceNo);
            mysqli_stmt_execute($stmtManual);
            mysqli_stmt_close($stmtManual);
        } else {
            /* DELETE INVOICE NORMAL: logika existing dipertahankan. */
            $stmtDet = mysqli_prepare($conn, "DELETE FROM det_invoice WHERE invoice_no = ?");
            if (!$stmtDet) throw new Exception('Gagal prepare delete detail: ' . mysqli_error($conn));
            mysqli_stmt_bind_param($stmtDet, 's', $invoiceNo);
            if (!mysqli_stmt_execute($stmtDet)) throw new Exception('Gagal delete detail: ' . mysqli_stmt_error($stmtDet));
            mysqli_stmt_close($stmtDet);
        }
        $stmtHead = mysqli_prepare($conn, "DELETE FROM head_invoice WHERE invoice_no = ?");
        if (!$stmtHead) throw new Exception('Gagal prepare delete header: ' . mysqli_error($conn));
        mysqli_stmt_bind_param($stmtHead, 's', $invoiceNo);
        if (!mysqli_stmt_execute($stmtHead)) throw new Exception('Gagal delete header: ' . mysqli_stmt_error($stmtHead));
        mysqli_stmt_close($stmtHead);
        mysqli_commit($conn);
        if ($isOther) unset($_SESSION['csrf_delete_invoice_other']);
        $_SESSION['alert'] = '<div class="alert alert-success">Invoice ' . h($invoiceNo) . ' berhasil dihapus.</div>';
        header('Location: ../../index.php?page=invoice');
        exit;
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $_SESSION['alert'] = '<div class="alert alert-danger">Error: ' . h($e->getMessage()) . '</div>';
        header('Location: ../../index.php?page=invoice');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Delete Invoice <?= h($invoiceNo) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width:720px;">
    <div class="card border-danger shadow-sm">
        <div class="card-header bg-danger text-white fw-bold">Konfirmasi Delete Invoice</div>
        <div class="card-body">
            <p>Anda yakin ingin menghapus invoice berikut?</p>
            <table class="table table-sm table-bordered">
                <tr><th style="width:180px;">Invoice No</th><td><?= h($invoice['invoice_no']) ?></td></tr>
                <tr><th>Invoice Date</th><td><?= h($invoice['invoice_date']) ?></td></tr>
                <tr><th>Customer</th><td><?= h($invoice['customer_name']) ?></td></tr>
                <tr><th>Grand Total</th><td>Rp <?= number_format((float)$invoice['grand_total'], 2, ',', '.') ?></td></tr>
                <?php if ($isOther): ?><tr><th>Jenis Invoice</th><td>OTHER CUSTOMER</td></tr><?php endif; ?>
            </table>
            <div class="alert alert-warning mb-0">
                <?php if ($isOther): ?>
                    Data detail manual dan header invoice akan dihapus. Invoice yang sudah terhubung pembayaran, retur, koreksi, atau alokasi retur tidak dapat dihapus. Register yang membaca head_invoice akan otomatis tidak lagi menampilkan invoice tersebut.
                <?php else: ?>
                    Data header invoice dan detail invoice akan dihapus. Surat jalan/shipping akan bisa dipilih kembali untuk invoice baru.
                <?php endif; ?>
            </div>
        </div>
        <div class="card-footer d-flex justify-content-end gap-2">
            <a href="../../index.php?page=invoice" class="btn btn-secondary">Batal</a>
            <form method="POST" class="m-0">
                <input type="hidden" name="invoice_no" value="<?= h($invoiceNo) ?>">
                <?php if ($isOther): ?>
                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_delete_invoice_other']) ?>">
                <?php endif; ?>
                <button type="submit" class="btn btn-danger">Ya, Hapus</button>
            </form>
        </div>
    </div>
</div>
</body>
</html>
