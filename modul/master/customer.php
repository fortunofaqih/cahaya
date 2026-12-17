<?php
// modul/master/customer.php

// Request AJAX langsung ke file ini (tanpa render index.php).
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_customer_name') {
    if (session_status() === PHP_SESSION_NONE) { session_start(); }
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if (!isset($_SESSION['username'])) {
        http_response_code(401);
        echo json_encode(['ok' => false]);
        exit;
    }
    try {
        require __DIR__ . '/../../koneksi.php';
        $name = trim((string)($_POST['customer'] ?? ''));
        $exclude = trim((string)($_POST['exclude_id'] ?? ''));
        $matches = [];
        if ($name !== '') {
            // Exact match setelah normalisasi: abaikan spasi, titik, koma dan kapitalisasi.
            // Tidak menggunakan LIKE atau fuzzy matching.
            $stmt = mysqli_prepare($conn, "SELECT customer_id, customer FROM m_customer WHERE BINARY LOWER(REGEXP_REPLACE(customer, '[[:space:].,]+', '')) = BINARY LOWER(REGEXP_REPLACE(?, '[[:space:].,]+', '')) AND REGEXP_REPLACE(?, '[[:space:].,]+', '') <> '' AND customer_id <> ? ORDER BY customer_id LIMIT 10");
            if (!$stmt) { throw new RuntimeException('Prepare failed'); }
            mysqli_stmt_bind_param($stmt, 'sss', $name, $name, $exclude);
            if (!mysqli_stmt_execute($stmt)) { throw new RuntimeException('Execute failed'); }
            mysqli_stmt_bind_result($stmt, $matchId, $matchName);
            while (mysqli_stmt_fetch($stmt)) { $matches[] = ['id' => $matchId, 'name' => $matchName]; }
            mysqli_stmt_close($stmt);
        }
        echo json_encode(['ok' => true, 'matches' => $matches], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        error_log('Customer duplicate check: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false]);
    }
    exit;
}

if (!isset($_SESSION['username'])) {
    echo "<script>window.location.href='../../login.php';</script>";
    exit;
}

include __DIR__ . '/../../koneksi.php';

// ----------------------------------------------------
// TAMPILKAN ALERT DARI SESSION (PRG Pattern)
// ----------------------------------------------------
$alert_message = "";
if (isset($_SESSION['alert'])) {
    $alert_message = $_SESSION['alert'];
    unset($_SESSION['alert']);
}

// ----------------------------------------------------
// HELPER FORMAT / INPUT
// ----------------------------------------------------
function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function postText($conn, $key, $default = '') {
    $value = trim((string)($_POST[$key] ?? ''));
    if ($value === '') {
        $value = $default;
    }
    return mysqli_real_escape_string($conn, $value);
}

function postTextDash($conn, $key) {
    return postText($conn, $key, '-');
}

function postTextNullable($conn, $key) {
    $value = trim((string)($_POST[$key] ?? ''));
    if ($value === '') {
        return null;
    }
    return mysqli_real_escape_string($conn, $value);
}

function customerCodeOptions() {
    return explode('|', 'BADUNG|BALI|BANDUNG|BANDUNG BARAT|BANGKALAN|BANGLI|BANJARNEGARA|BANTUL|BANYUMAS|BANYUWANGI|BATANG|BEKASI|BLITAR|BLORA|BOGOR|BOJONEGORO|BONDOWOSO|BOYOLALI|BREBES|BUKALAPAK|BULELENG|CIAMIS|CIANJUR|CILACAP|CIREBON|DEMAK|DENPASAR|DINAS|GARUT|GRESIK|GROBOGAN|GUNUNG KIDUL|INDOFOOD|INDRAMAYU|INDUSTRI|JAKARTA SELATAN|JAKARTA TIMUR|JEMBER|JOMBANG|KARANGANYAR|KARANGASEM|KEBUMEN|KEDIRI|KENDAL|KLATEN|KLUNGKUNG|KUDUS|KULON PROGO|KUNINGAN|LAMONGAN|LUAR PULAU|LUMAJANG|MADIUN|MAGELANG|MAGETAN|MAJALENGKA|MALANG|MOJOKERTO|NGANJUK|NGAWI|PAMEKASAN|PANDEGLANG|PASURUAN|PATI|PEKALONGAN|PEMALANG|PERORANGAN|PETER FELIX|PONOROGO|PROBOLINGGO|PURBALINGGA|PURWAKARTA|PURWOREJO|REMBANG|SALATIGA|SAMPANG|SEMARANG|SERANG|SIDOARJO|SITUBONDO|SLEMAN|SRAGEN|SUBANG|SUKABUMI|SUKOHARJO|SUMEDANG|SUMENEP|SURABAYA|SURAKARTA|TABANAN|TASIKMALAYA|TEGAL|TEMANGGUNG|TUBAN|TULUNGAGUNG|WONOGIRI|WONOSOBO|YOGYAKARTA');
}

function currentMonthYearLabel() {
    return date('M-Y'); // contoh tampilan: Jun-2026
}

function currentMonthYearSqlDate() {
    return date('Y-m-01'); // contoh simpan ke kolom DATE: 2026-06-01
}

function monthYearToSqlDateValue($value) {
    $value = trim((string)($value ?? ''));
    if ($value === '') {
        return null;
    }

    // Jika dari database / input sudah format DATE: 2026-06-01 atau 2026-06-26
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
        return $m[1] . '-' . $m[2] . '-01';
    }

    // Jika format dari datepicker: Jun-2026 / JUL-2026
    if (preg_match('/^([A-Za-z]{3})-(\d{4})$/', $value, $m)) {
        $monthMap = [
            'JAN' => '01', 'FEB' => '02', 'MAR' => '03', 'APR' => '04',
            'MAY' => '05', 'JUN' => '06', 'JUL' => '07', 'AUG' => '08',
            'SEP' => '09', 'OCT' => '10', 'NOV' => '11', 'DEC' => '12'
        ];
        $mon = strtoupper($m[1]);
        if (isset($monthMap[$mon])) {
            return $m[2] . '-' . $monthMap[$mon] . '-01';
        }
    }

    return null;
}

function sqlDateOrNull($conn, $value) {
    if ($value === null || trim((string)$value) === '') {
        return "NULL";
    }
    return "'" . mysqli_real_escape_string($conn, (string)$value) . "'";
}


// ----------------------------------------------------
// FUNGSI GET CUSTOMER OPTIONS (UNTUK PARENT)
// ----------------------------------------------------
function getCustomerOptions($conn, $selected_id = '') {
    $query = mysqli_query($conn, "SELECT customer_id, customer FROM m_customer ORDER BY customer ASC");
    $options = '<option value="">-- Pilih Parent Customer --</option>';
    while ($row = mysqli_fetch_assoc($query)) {
        $selected = ($selected_id == $row['customer_id']) ? 'selected' : '';
        $options .= '<option value="' . h($row['customer_id']) . '" data-name="' . h($row['customer']) . '" ' . $selected . '>' 
                    . h($row['customer_id']) . ' - ' . h($row['customer']) . '</option>';
    }
    return $options;
}

// ----------------------------------------------------
// FUNGSI GET SALES OPTIONS
// ----------------------------------------------------
function getSalesOptions($conn, $selected_id = '') {
    $query = mysqli_query($conn, "SELECT sales_id, sales_name FROM m_sales WHERE is_active = 'Checked' ORDER BY sales_name ASC");
    $options = '<option value="">-- Pilih Sales Founder --</option>';
    while ($row = mysqli_fetch_assoc($query)) {
        $selected = ($selected_id == $row['sales_id']) ? 'selected' : '';
        $options .= '<option value="' . h($row['sales_id']) . '" data-name="' . h($row['sales_name']) . '" ' . $selected . '>' 
                    . h($row['sales_id']) . ' - ' . h($row['sales_name']) . '</option>';
    }
    return $options;
}

// ----------------------------------------------------
// FUNGSI GET AREA OPTIONS
// ----------------------------------------------------
// ----------------------------------------------------


// ----------------------------------------------------
// LOGIC BACKEND (INSERT, UPDATE, DELETE)
// ----------------------------------------------------

// PERBAIKAN: Blok simpan hanya dieksekusi jika POST BUKAN dari tombol search
if ($_SERVER["REQUEST_METHOD"] == "POST" && !isset($_POST['btn_search'])) {
    $action_form            = $_POST['action_form'];
    $id                     = mysqli_real_escape_string($conn, trim($_POST['id']));
    
    if ($action_form == 'insert' && isset($_POST['chk_auto_id'])) {
        $q_max = mysqli_query($conn, "SELECT customer_id FROM m_customer WHERE customer_id REGEXP '^C[0-9]{7}$' ORDER BY customer_id DESC LIMIT 1");
        $row_max = mysqli_fetch_assoc($q_max);
        if ($row_max['customer_id']) {
            $last_num = intval(substr($row_max['customer_id'], 1));
            $next_num = $last_num + 1;
        } else {
            $next_num = 1;
        }
        $id = "C" . str_pad($next_num, 7, '0', STR_PAD_LEFT);
    }

    $customer               = postText($conn, 'customer');
    $city                   = postText($conn, 'city');

    // City wajib diisi
    if ($city === '') {
        $_SESSION['alert'] = "<div class='alert alert-danger p-1 mb-1 small style-crystal'>City wajib diisi!</div>";
        echo "<script>window.location.href='index.php?page=customer';</script>";
        exit;
    }

    // Field berikut otomatis disimpan '-' jika tidak diisi
    $address                = postTextDash($conn, 'address');
    $contact_person         = postTextDash($conn, 'contact_person');
    $contact_person_phone   = postTextDash($conn, 'contact_person_phone');
    $id_number              = postTextDash($conn, 'id_number');
    $id_name                = $customer; 
    $phone                  = postTextDash($conn, 'phone');
    $credit_limit           = floatval($_POST['credit_limit'] ?? 0);
    $email                  = postTextDash($conn, 'email');

    $old_code               = postText($conn, 'old_code');
    $area_raw = trim((string)($_POST['area_code'] ?? ''));
    // Pertahankan kode lama hanya jika tidak diubah pada edit.
    $legacy_unchanged = false;
    if ($action_form === 'update' && $area_raw !== '' && !in_array($area_raw, customerCodeOptions(), true)) {
        $legacy_query = mysqli_query($conn, "SELECT area_code FROM m_customer WHERE customer_id='$id'");
        $legacy_row = $legacy_query ? mysqli_fetch_assoc($legacy_query) : null;
        $legacy_unchanged = $legacy_row && $legacy_row['area_code'] === $area_raw;
    }
    if ($area_raw !== '' && !in_array($area_raw, customerCodeOptions(), true) && !$legacy_unchanged) {
        $_SESSION['alert'] = "<div class='alert alert-danger p-1 mb-1 small style-crystal'>Code tidak valid!</div>";
        echo "<script>window.location.href='index.php?page=customer';</script>";
        exit;
    }
    $area_code = mysqli_real_escape_string($conn, $area_raw);
    $effective_date_area    = monthYearToSqlDateValue($_POST['effective_date_area'] ?? '');
    $remark_area            = postText($conn, 'remark_area');
    $sales_id               = postText($conn, 'sales_id');
    $sales_name             = postText($conn, 'sales_name');
    $effective_date_sales   = monthYearToSqlDateValue($_POST['effective_date_sales'] ?? '');
    $remark_sales           = postText($conn, 'remark_sales');
    $remarks                = postText($conn, 'remarks');
    $type                   = postText($conn, 'type', 'Lokal');
    $parent_id              = postText($conn, 'parent_id');
    $parent_customer        = postText($conn, 'parent_customer');
    $bagian                 = postText($conn, 'bagian');
    $is_active              = isset($_POST['is_active']) ? 'Checked' : 'Unchecked';

    // Kolom effective_date_* di database bertipe DATE.
    // Tampilan user tetap Jun-2026, tetapi database disimpan sebagai 2026-06-01.
    if ($area_code === '') {
        $effective_date_area = null;
    } elseif ($effective_date_area === null) {
        $effective_date_area = currentMonthYearSqlDate();
    }

    if ($sales_id === '') {
        $effective_date_sales = null;
    } elseif ($effective_date_sales === null) {
        $effective_date_sales = currentMonthYearSqlDate();
    }
    
    $user_now               = $_SESSION['username'];
    $datetime_now           = date('Y-m-d H:i:s');

    if ($action_form == 'insert') {
        $cek = mysqli_query($conn, "SELECT customer_id FROM m_customer WHERE customer_id='$id'");
        if (mysqli_num_rows($cek) > 0) {
            $_SESSION['alert'] = "<div class='alert alert-danger p-1 mb-1 small style-crystal'>Gagal Simpan: ID Customer sudah terdaftar!</div>";
        } else {
            $sql_insert = "INSERT INTO m_customer (
                customer_id, customer, city, address, contact_person, contact_person_phone, 
                id_number, id_name, phone, credit_limit, email, old_code, area_code, 
                effective_date_area, remark_area, sales_id, sales_name, effective_date_sales, 
                remark_sales, remarks, type, parent_id, parent_customer, bagian, is_active, 
                user_created, date_created
            ) VALUES (
                '$id', '$customer', '$city', '$address', '$contact_person', '$contact_person_phone', 
                '$id_number', '$id_name', '$phone', '$credit_limit', '$email', '$old_code', '$area_code', 
                " . sqlDateOrNull($conn, $effective_date_area) . ", 
                '$remark_area', '$sales_id', '$sales_name', 
                " . sqlDateOrNull($conn, $effective_date_sales) . ", 
                '$remark_sales', '$remarks', '$type', '$parent_id', '$parent_customer', '$bagian', 
                '$is_active', '$user_now', '$datetime_now'
            )";
            if (mysqli_query($conn, $sql_insert)) {
                $_SESSION['alert'] = "<div class='alert alert-success p-1 mb-1 small style-crystal'>Data Customer Berhasil Disimpan!</div>";
            } else {
                $_SESSION['alert'] = "<div class='alert alert-danger p-1 mb-1 small style-crystal'>Error: " . mysqli_error($conn) . "</div>";
            }
        }
        
        echo "<script>window.location.href='index.php?page=customer';</script>";
        exit;
        
    } elseif ($action_form == 'update') {
        $sql_update = "UPDATE m_customer SET 
                        customer='$customer', city='$city', address='$address', 
                        contact_person='$contact_person', contact_person_phone='$contact_person_phone',
                        id_number='$id_number', id_name='$id_name', phone='$phone', credit_limit='$credit_limit', 
                        email='$email', old_code='$old_code', area_code='$area_code', 
                        effective_date_area = " . sqlDateOrNull($conn, $effective_date_area) . ",
                        remark_area='$remark_area',
                        sales_id='$sales_id', sales_name='$sales_name',
                        effective_date_sales = " . sqlDateOrNull($conn, $effective_date_sales) . ",
                        remark_sales='$remark_sales',
                        remarks='$remarks', type='$type', 
                        parent_id='$parent_id', parent_customer='$parent_customer', bagian='$bagian', 
                        is_active='$is_active', 
                        user_modified='$user_now', date_modified='$datetime_now' 
                       WHERE customer_id='$id'";
        if (mysqli_query($conn, $sql_update)) {
            $_SESSION['alert'] = "<div class='alert alert-success p-1 mb-1 small style-crystal'>Perubahan Data Customer Berhasil Disimpan!</div>";
        } else {
            $_SESSION['alert'] = "<div class='alert alert-danger p-1 mb-1 small style-crystal'>Error: " . mysqli_error($conn) . "</div>";
        }
        
        echo "<script>window.location.href='index.php?page=customer';</script>";
        exit;
    }
}

if (isset($_GET['action']) && $_GET['action'] == 'delete') {
    $id_del = mysqli_real_escape_string($conn, $_GET['id']);
    $delete_query = mysqli_query($conn, "DELETE FROM m_customer WHERE customer_id='$id_del'");
    if ($delete_query && mysqli_affected_rows($conn) > 0) {
        $_SESSION['alert'] = "<div class='alert alert-success p-1 mb-1 small style-crystal'>Data Customer Berhasil Dihapus!</div>";
    } else {
        $_SESSION['alert'] = "<div class='alert alert-danger p-1 mb-1 small style-crystal'>Error Delete: " . mysqli_error($conn) . "</div>";
    }
    echo "<script>window.location.href='index.php?page=customer';</script>";
    exit;
}

// Filter Pencarian
$search_keyword = "";
$where_clause = "";
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['btn_search'])) {
    $search_keyword = mysqli_real_escape_string($conn, trim($_POST['search_keyword']));
    if (!empty($search_keyword)) {
        $where_clause = "WHERE customer_id LIKE '%$search_keyword%' OR customer LIKE '%$search_keyword%' OR city LIKE '%$search_keyword%'";
    }
}
?>

<style>
    .style-crystal {
        font-family: "Segoe UI", Tahoma, Arial, sans-serif !important;
        font-size: 11px !important;
    }
    .table-crystal-report {
        font-family: "Segoe UI", Tahoma, Arial, sans-serif !important;
        font-size: 11px !important;
        border-collapse: separate !important;
        border-spacing: 0;
        width: 100%;
    }
    .table-crystal-report th {
        background-color: #f0f4f8 !important;
        color: #2b4c7e !important;
        font-weight: bold !important;
        text-align: center !important;
        padding: 2px 4px !important;
        border: 1px solid #c0cddb !important;
        white-space: nowrap !important;
    }
    .table-crystal-report thead th {
        position: sticky;
        top: 0;
        z-index: 4 !important;
    }
    .table-crystal-report thead th:nth-child(-n+5) {
        z-index: 5 !important;
    }
    .table-crystal-report td {
        padding: 1px 4px !important;
        border: 1px solid #d3d3d3 !important;
        line-height: 1.1 !important;
        white-space: nowrap !important;
        vertical-align: middle !important;
        height: 18px !important;
    }
    .table-crystal-report tbody tr:hover {
        background-color: #e8f2fe !important;
    }
    .text-uppercase-crystal {
        text-transform: uppercase !important;
    }
    .btn-micro {
        padding: 0px 3px !important;
        font-size: 9px !important;
        line-height: 1.1 !important;
        border-radius: 1px !important;
    }
    .col-cut-address {
        max-width: 180px !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
    }
    .col-cut-remarks {
        max-width: 100px !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
    }
    /* Select2 Custom Style */
    .select2-container--default .select2-selection--single {
        height: 29px !important;
        padding: 2px 0px !important;
        font-size: 11px !important;
    }
    .select2-container--default .select2-selection--single .select2-selection__rendered {
        line-height: 25px !important;
        font-size: 11px !important;
    }
    .select2-container--default .select2-selection--single .select2-selection__arrow {
        height: 27px !important;
    }
    .select2-dropdown {
        font-size: 11px !important;
    }

    /* Freeze Aksi sampai City; offset mengikuti lebar kolom aktual. */
    #customerTable tr > :nth-child(-n+5):not([colspan]) {
        position: sticky;
    }
    #customerTable tbody tr > :nth-child(-n+5):not([colspan]) {
        background: #fff;
        z-index: 2;
    }
    #customerTable tr > :nth-child(1):not([colspan]) { left: 0 !important; }
    #customerTable tr > :nth-child(2):not([colspan]) { left: var(--freeze-2, 50px) !important; }
    #customerTable tr > :nth-child(3):not([colspan]) { left: var(--freeze-3, 130px) !important; }
    #customerTable tr > :nth-child(4):not([colspan]) { left: var(--freeze-4, 280px) !important; }
    #customerTable tr > :nth-child(5):not([colspan]) { left: var(--freeze-5, 460px) !important; box-shadow: 2px 0 3px rgba(0,0,0,.15); }
    @media print {
        #customerTable tr > :nth-child(-n+5) { position: static !important; }
    }
    #customerDuplicateWarning { z-index: 11000; position: fixed; inset: 0; display: flex; align-items: center; justify-content: center; background: rgba(0,0,0,.35); padding: 16px; }
    #customerDuplicateWarning[hidden] { display: none !important; }
    #customerDuplicateWarning .warning-panel { width: 420px; max-width: 100%; background: white; border-radius: 8px; padding: 22px; box-shadow: 0 8px 30px rgba(0,0,0,.25); }
</style>

<!-- Include Select2 CSS & JS -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<!-- Month-Year Datepicker -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/plugins/monthSelect/style.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr/dist/plugins/monthSelect/index.js"></script>

<div class="style-crystal d-print-none">
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-0 pb-1 mb-1 border-bottom">
        <h5 class="fw-bold text-dark m-0"><i class="fa fa-users text-primary"></i> Master Data Customer</h5>
        <div class="btn-group gap-2">
            <!-- Tombol Export Excel -->
            <button class="btn btn-success fw-bold" onclick="window.location.href='modul/master/export_customer.php'">
                    <i class="fa fa-file-excel-o"></i> Export Excel
                </button>
            
            <!-- Tombol Import CSV -->
            <button class="btn btn-info fw-bold text-white" style="padding: 6px 14px; font-size: 12px; border-radius: 4px; box-shadow: 0 1px 2px rgba(0,0,0,0.1);" onclick="window.location.href='index.php?page=import_customer'">
                <i class="fa fa-upload" style="font-size: 14px; margin-right: 6px;"></i> 
                Import CSV
            </button>
            
            <!-- Tombol Tambah Data -->
            <button class="btn btn-primary fw-bold" style="padding: 6px 14px; font-size: 12px; border-radius: 4px; box-shadow: 0 1px 2px rgba(0,0,0,0.1);" onclick="showModalTambah()">
                <i class="fa fa-plus-circle" style="font-size: 14px; margin-right: 6px;"></i> 
                Tambah Customer
            </button>
        </div>
    </div>
    <?= $alert_message; ?>
</div>

<div class="card shadow-sm mb-1 d-print-none style-crystal">
    <div class="card-body p-1 bg-light">
        <form method="POST" action="index.php?page=customer" class="row g-2 align-items-center m-0">
            <div class="col-auto col-md-3 p-1">
                <input type="text" name="search_keyword" class="form-control form-control-sm style-crystal" style="padding: 1px 4px; height: 22px;" placeholder="Cari ID, Nama, atau Kota..." value="<?= h($search_keyword) ?>">
            </div>
            <div class="col-auto p-1">
                <button type="submit" name="btn_search" class="btn btn-xs btn-dark style-crystal" style="padding: 1px 6px; height: 22px;"><i class="fa fa-search"></i> Cari Data</button>
                <a href="index.php?page=customer" class="btn btn-xs btn-outline-secondary style-crystal" style="padding: 1px 6px; height: 22px;"><i class="fa fa-sync"></i> Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="table-responsive" style="max-height: 540px; overflow: auto; border: 1px solid #c0cddb;">
    <table id="customerTable" class="table-crystal-report table-striped">
        <thead>
            <tr>
                <th class="d-print-none" style="position: sticky; left: 0; background: #f0f4f8; z-index: 3; width: 50px;">Aksi</th>
                <th style="position: sticky; left: 40px; background: #f0f4f8; z-index: 3; width: 80px;">ID</th>
                <th style="position: sticky; left: 90px; background: #f0f4f8; z-index: 3; width: 150px; text-align: left;">Customer</th>
                <th style="position: sticky; left: 150px; background: #f0f4f8; z-index: 3; width: 180px; text-align: left;">Address</th>
                <th>City</th>
                <th style="text-align: left;">Contact Person</th>
                <th>Contact Person Phone</th>
                <th>ID Number</th>
                <th>Phone</th>
                <th style="text-align: right;">Credit Limit</th>
                <th>Email</th>
                <th>Code</th>
                <th>Sales</th>
                <th>Type</th>
                <th>Parent</th>
                <th>Bagian</th>
                <th>Is Active</th>
                <th>User Created</th>
                <th>Date Created</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $query_list = mysqli_query($conn, "SELECT * FROM m_customer $where_clause ORDER BY customer_id DESC");
            if (!$query_list) {
                echo "<tr><td colspan='19' class='text-center text-danger py-1'>Error Query: ".mysqli_error($conn)."</td></tr>";
            } elseif (mysqli_num_rows($query_list) == 0) {
                echo "<tr><td colspan='19' class='text-center text-muted py-1'>Tidak ada data customer ditemukan.</td></tr>";
            } else {
                while ($d = mysqli_fetch_assoc($query_list)) {
                ?>
                <tr>
                    <td class="text-center d-print-none" style="position: sticky; left: 0; background: #fff; z-index: 2; box-shadow: 1px 0 2px rgba(0,0,0,0.08);">
                        <?php
                            $jsonData = h(json_encode($d, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP));
                            $confirmDelete = h(json_encode('Hapus data ' . ($d['customer'] ?? '') . '?', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP));
                        ?>
                        <button type="button" class="btn btn-micro btn-warning text-dark" onclick="showModalEdit(<?= $jsonData ?>)"><i class="fa fa-edit"></i></button>
                        <a href="index.php?page=customer&action=delete&id=<?= urlencode((string)($d['customer_id'] ?? '')) ?>" class="btn btn-micro btn-danger" onclick="return confirm(<?= $confirmDelete ?>)"><i class="fa fa-trash"></i></a>
                    </td>
                    <td class="fw-bold text-secondary text-center" style="position: sticky; left: 40px; background: #fff; z-index: 2; box-shadow: 1px 0 2px rgba(0,0,0,0.08); font-family:Consolas, monospace;"><?= h($d['customer_id'] ?? '') ?></td>
                    <td class="fw-bold text-primary text-uppercase-crystal" style="position: sticky; left: 90px; background: #fff; z-index: 2; box-shadow: 1px 0 2px rgba(0,0,0,0.08); max-width: 150px; overflow: hidden; text-overflow: ellipsis;"><?= h($d['customer'] ?? '') ?></td>
                    <td class="text-uppercase-crystal col-cut-address" style="position: sticky; left: 150px; background: #fff; z-index: 2; box-shadow: 2px 0 3px rgba(0,0,0,0.1); color:#555;"><?= h($d['address'] ?? '') ?></td>
                    
                    <td class="text-uppercase-crystal"><?= h($d['city'] ?? '') ?></td>
                    <td class="text-uppercase-crystal"><?= h($d['contact_person'] ?? '') ?></td>
                    <td><?= h($d['contact_person_phone'] ?? '') ?></td>
                    <td><?= h($d['id_number'] ?? '') ?></td>
                    <td><?= h($d['phone'] ?? '') ?></td>
                    <td class="text-end fw-bold text-success"><?= number_format((float)($d['credit_limit'] ?? 0), 2) ?></td>
                    <td><?= h($d['email'] ?? '') ?></td>
                    <td class="text-center">
                        <?php 
                        if (!empty($d['area_code'])) {
                            echo '<span class="badge bg-info">' . h($d['area_code'] ?? '') . '</span>';
                        } else {
                            echo '-';
                        }
                        ?>
                    </td>
                    <td class="text-center">
                        <?php 
                        if (!empty($d['sales_name'])) {
                            echo '<span class="badge bg-success">' . h($d['sales_name'] ?? '') . '</span>';
                        } else {
                            echo '-';
                        }
                        ?>
                    </td>
                    <td class="text-center"><?= h($d['type'] ?? '') ?></td>
                    <td class="text-uppercase-crystal"><?= h($d['parent_customer'] ?? '') ?></td>
                    <td><?= h($d['bagian'] ?? '') ?></td>
                    <td class="text-center fw-bold text-secondary"><?= h($d['is_active'] ?? '') ?></td>
                    <td><?= h($d['user_created'] ?? '') ?></td>
                    <td class="text-muted" style="font-size:10px;"><?= h($d['date_created'] ?? '') ?></td>
                </tr>
                <?php } 
            } ?>
        </tbody>
    </table>
</div>

<div class="modal fade d-print-none style-crystal" id="modalCustomer" data-bs-backdrop="static" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered" style="max-width: 96%;">
        <div class="modal-content border-0 shadow-lg" style="background-color: #eef1f5;">
            <div class="modal-header bg-secondary text-white py-1 shadow-sm">
                <span class="modal-title fw-bold" id="modalTitle" style="font-size:11px;"><i class="fa fa-edit"></i> Form Master Customer</span>
                <button type="button" class="btn-close btn-close-white" style="font-size:9px; padding: 4px;" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div id="customerDuplicateWarning" hidden role="alertdialog" aria-modal="true" aria-labelledby="customerWarningTitle">
                <div class="warning-panel text-center">
                    <div class="text-warning mb-2" style="font-size:36px"><i class="fa fa-exclamation-triangle"></i></div>
                    <h5 id="customerWarningTitle">Nama Customer Sudah Terdaftar</h5>
                    <p id="customerWarningMessage" class="mb-2"></p>
                    <div id="customerWarningMatches" class="small text-secondary mb-3" style="max-height:120px;overflow:auto;white-space:pre-line"></div>
                    <p class="small">Nama yang sama belum tentu customer yang sama. Anda tetap dapat melanjutkan pengisian dan menyimpan data.</p>
                    <button type="button" id="customerWarningClose" class="btn btn-warning btn-sm px-4">OK, Lanjutkan</button>
                </div>
            </div>
            <form id="formCustomer" method="POST" action="index.php?page=customer">
                <input type="hidden" name="action_form" id="action_form" value="insert">
                <div class="modal-body p-3">
                    
                    <div class="row g-3">
                        <!-- Kolom 1: Data Dasar -->
                        <div class="col-md-4 border-end border-2 border-light shadow-xs bg-white p-3 rounded">
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">ID / Kode Customer</label>
                                <div class="input-group input-group-sm">
                                    <input type="text" name="id" id="form_id" class="form-control" placeholder="Auto" value="Auto">
                                    <div class="input-group-text bg-light">
                                        <input class="form-check-input mt-0" type="checkbox" name="chk_auto_id" id="form_chk_auto" value="1" checked onchange="toggleAutoId(this)">
                                        <label class="form-check-label small ms-1 fw-bold" for="form_chk_auto">Auto</label>
                                    </div>
                                </div>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Customer Name *</label>
                                <input type="text" name="customer" id="form_customer" class="form-control form-control-sm" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">ID Number (NIK / KTP)</label>
                                <input type="text" name="id_number" id="form_id_number" class="form-control form-control-sm">
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Address</label>
                                <textarea name="address" id="form_address" class="form-control form-control-sm" rows="3" placeholder="Alamat Pengiriman/Operasional..."></textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">City <span class="text-danger">*</span></label>
                                <input type="text" name="city" id="form_city" class="form-control form-control-sm" placeholder="Surabaya, Sidoarjo, dsb" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Phone</label>
                                <input type="text" name="phone" id="form_phone" class="form-control form-control-sm">
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Credit Limit (Rp)</label>
                                <input type="number" step="0.01" name="credit_limit" id="form_credit_limit" class="form-control form-control-sm text-end fw-bold text-success" value="0.00">
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Email</label>
                                <input type="text" name="email" id="form_email" class="form-control form-control-sm">
                            </div>
                        </div>

                        <!-- Kolom 2: Contact & Area Management -->
                        <div class="col-md-4 border-end border-2 border-light bg-white p-3 rounded">
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Contact Person</label>
                                <input type="text" name="contact_person" id="form_contact_person" class="form-control form-control-sm">
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Contact Person Phone</label>
                                <input type="text" name="contact_person_phone" id="form_contact_person_phone" class="form-control form-control-sm">
                            </div>
                            
                            <!-- AREA MANAGEMENT SECTION -->
                            <div class="border-top pt-2 mt-2">
                                <h6 class="fw-bold text-primary mb-2"><i class="fa fa-map-marker"></i> Area Management</h6>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary" for="form_area_code">Code</label>
                                    <select name="area_code" id="form_area_code" class="form-select form-select-sm select2-area" style="width: 100%;">
                                        <option value=""></option>
                                        <?php foreach (customerCodeOptions() as $optionCode): ?>
                                            <option value="<?= h($optionCode) ?>"><?= h($optionCode) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Tanggal Efektif Area</label>
                                    <input type="text" name="effective_date_area" id="form_effective_date_area" class="form-control form-control-sm month-year-picker" placeholder="Jun-2026" autocomplete="off">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Remark Area</label>
                                    <textarea name="remark_area" id="form_remark_area" class="form-control form-control-sm" rows="2" placeholder="Catatan untuk area..."></textarea>
                                </div>
                            </div>

                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Bidang / Bagian</label>
                                <select name="bagian" id="form_bagian" class="form-select form-select-sm">
                                    <option value="">-- Pilih Bidang --</option>
                                    <option value="Agriculture">Agriculture</option>
                                    <option value="Mining">Mining</option>
                                    <option value="Food & Beverage">Food & Beverage</option>
                                    <option value="Textiles / Apparel">Textiles / Apparel</option>
                                    <option value="Chemicals">Chemicals</option>
                                    <option value="Pharmaceuticals">Pharmaceuticals</option>
                                    <option value="Metal & Machinery">Metal & Machinery</option>
                                    <option value="Electronics">Electronics</option>
                                    <option value="Construction">Construction</option>
                                    <option value="Trade (Wholesale/Retail)">Trade (Wholesale/Retail)</option>
                                    <option value="Transportation">Transportation</option>
                                    <option value="Utilities (Energy/Water)">Utilities (Energy/Water)</option>
                                    <option value="Banking/Finance">Banking/Finance</option>
                                    <option value="Insurance">Insurance</option>
                                    <option value="Services (Consulting,IT,etc.)">Services (Consulting,IT,etc.)</option>
                                    <option value="Healthcare">Healthcare</option>
                                    <option value="Public Sector/Government">Public Sector/Government</option>
                                    <option value="Education">Education</option>
                                    <option value="Others/Miscellaneous">Others/Miscellaneous</option>
                                </select>
                            </div>
                            <div class="mb-0">
                                <label class="form-label fw-bold mb-0 text-secondary">Old Code</label>
                                <input type="text" name="old_code" id="form_old_code" class="form-control form-control-sm">
                            </div>
                        </div>

                        <!-- Kolom 3: Parent, Sales & Others -->
                        <div class="col-md-4 bg-white p-3 rounded">
                            <!-- SALES FOUNDER SECTION -->
                            <div class="border-bottom pb-2 mb-2">
                                <h6 class="fw-bold text-success mb-2"><i class="fa fa-user"></i> Sales Founder</h6>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Pilih Sales</label>
                                    <select name="sales_id" id="form_sales_id" class="form-select form-select-sm select2-sales" style="width: 100%;">
                                        <?= getSalesOptions($conn, '') ?>
                                    </select>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Nama Sales</label>
                                    <input type="text" name="sales_name" id="form_sales_name" class="form-control form-control-sm" readonly placeholder="Terisi otomatis dari pilihan sales">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Tanggal Efektif Sales</label>
                                    <input type="text" name="effective_date_sales" id="form_effective_date_sales" class="form-control form-control-sm month-year-picker" placeholder="Jun-2026" autocomplete="off">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Remark Sales</label>
                                    <textarea name="remark_sales" id="form_remark_sales" class="form-control form-control-sm" rows="2" placeholder="Catatan untuk sales..."></textarea>
                                </div>
                            </div>

                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Remark (General)</label>
                                <textarea name="remarks" id="form_remarks" class="form-control form-control-sm" rows="2" placeholder="Tulis catatan atau riwayat khusus di sini..."></textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold mb-0 text-secondary">Type</label>
                                <select name="type" id="form_type" class="form-select form-select-sm">
                                    <option value="Lokal">Lokal</option>
                                    <option value="Ekspor">Ekspor</option>
                                    <option value="Intercompany">Intercompany</option>
                                </select>
                            </div>

                            <!-- PARENT CUSTOMER SECTION -->
                           <!-- PARENT CUSTOMER SECTION -->
                            <div class="border-top pt-2 mt-2">
                                <h6 class="fw-bold text-warning mb-2"><i class="fa fa-sitemap"></i> Parent Customer</h6>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Parent Name</label>
                                    <select name="parent_id" id="form_parent_id" class="form-select form-select-sm select2-parent" style="width: 100%;">
                                        <option value="">-- Pilih Parent Customer --</option>
                                        <?php
                                        $query_parent = mysqli_query($conn, "SELECT customer_id, customer FROM m_customer ORDER BY customer ASC");
                                        while ($row_parent = mysqli_fetch_assoc($query_parent)) {
                                            // Tampilkan hanya nama customer saja di dropdown
                                            echo '<option value="' . h($row_parent['customer_id']) . '" data-code="' . h($row_parent['customer_id']) . '">' 
                                                . h($row_parent['customer']) . '</option>';
                                        }
                                        ?>
                                    </select>
                                    <small class="text-muted">Pilih nama customer yang menjadi parent/induk</small>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-bold mb-0 text-secondary">Parent Code</label>
                                    <input type="text" name="parent_customer" id="form_parent_customer" class="form-control form-control-sm" readonly placeholder="Akan terisi otomatis">
                                    <small class="text-muted">Kode parent akan terisi otomatis berdasarkan pilihan</small>
                                </div>
                            </div>

                            <div class="mb-0 pt-2 border-top">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="form_is_active" value="Checked" checked>
                                    <label class="form-check-label fw-bold text-dark" for="form_is_active">Is Active</label>
                                </div>
                            </div>
                        </div>

                    </div> 
                </div>
                <div class="modal-footer bg-light py-2">
                    <button type="button" class="btn btn-sm btn-secondary fw-bold" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary fw-bold px-3"><i class="fa fa-save"></i> Save Customer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
var bootstrapModal;
var customerCheckVersion = 0;
var customerLastChecked = '';
var customerWarningReturnFocus = null;
function resetCustomerNameCheck() {
    customerCheckVersion++;
    customerLastChecked = '';
    document.getElementById('customerDuplicateWarning').hidden = true;
}
function closeCustomerWarning() {
    document.getElementById('customerDuplicateWarning').hidden = true;
    if (customerWarningReturnFocus && document.contains(customerWarningReturnFocus)) customerWarningReturnFocus.focus();
}
function initCustomerFreeze() {
    var table = document.getElementById('customerTable');
    if (!table) return;
    var cells = Array.from(table.tHead.rows[0].cells).slice(0,5);
    function update() {
        var left = 0;
        cells.forEach(function(cell,i) {
            table.style.setProperty('--freeze-' + (i+1), left + 'px');
            left += cell.getBoundingClientRect().width;
        });
    }
    update();
    window.addEventListener('resize', update);
    if (typeof ResizeObserver !== 'undefined') {
        var observer = new ResizeObserver(update);
        cells.forEach(function(cell) { observer.observe(cell); });
    }
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(update);
}
async function checkCustomerDuplicate() {
    var input = document.getElementById('form_customer');
    var name = input.value.trim();
    var exclude = document.getElementById('action_form').value === 'update' ? document.getElementById('form_id').value : '';
    var normalizedName = name.toLowerCase().replace(/[\s.,]+/g, '');
    var key = JSON.stringify([normalizedName, exclude]);
    if (!normalizedName || key === customerLastChecked) return;
    var version = ++customerCheckVersion;
    try {
        var response = await fetch('modul/master/customer.php?ajax=check_customer_name', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            body: new URLSearchParams({customer:name, exclude_id:exclude})
        });
        if (!response.ok) throw new Error('HTTP ' + response.status);
        var result = await response.json();
        if (!result.ok) throw new Error('Duplicate check failed');
        if (version !== customerCheckVersion || input.value.trim() !== name || !document.getElementById('modalCustomer').classList.contains('show')) return;
        customerLastChecked = key;
        if (!result.matches.length) return;
        customerWarningReturnFocus = document.activeElement;
        document.getElementById('customerWarningMessage').textContent = 'Nama "' + name + '" sudah ditemukan di database.';
        document.getElementById('customerWarningMatches').textContent = result.matches.map(function(row) { return row.id + ' - ' + row.name; }).join('\n');
        document.getElementById('customerDuplicateWarning').hidden = false;
        document.getElementById('customerWarningClose').focus();
    } catch (err) {
        console.warn('Pengecekan nama customer gagal:', err);
    }
}

document.addEventListener("DOMContentLoaded", function() {
    bootstrapModal = new bootstrap.Modal(document.getElementById('modalCustomer'));
    initCustomerFreeze();
    document.getElementById('form_customer').addEventListener('blur', checkCustomerDuplicate);
    document.getElementById('form_customer').addEventListener('input', function() { customerCheckVersion++; });
    document.getElementById('customerWarningClose').addEventListener('click', closeCustomerWarning);
    document.getElementById('customerDuplicateWarning').addEventListener('keydown', function(e) {
        if (e.key === 'Escape' || e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); if (e.key === 'Escape') closeCustomerWarning(); }
    });
    document.getElementById('modalCustomer').addEventListener('hide.bs.modal', resetCustomerNameCheck);
    
    $('.select2-area').select2({
        dropdownParent: $('#modalCustomer'),
        placeholder: "-- Pilih Code --",
        allowClear: true,
        width: '100%'
    });

    // Initialize Select2 untuk Sales
    $('.select2-sales').select2({
        dropdownParent: $('#modalCustomer'),
        placeholder: "-- Pilih Sales Founder --",
        allowClear: true,
        width: '100%'
    });
    
    // Initialize Select2 untuk Parent Customer
    $('.select2-parent').select2({
        dropdownParent: $('#modalCustomer'),
        placeholder: "-- Pilih Parent Customer --",
        allowClear: true,
        width: '100%'
    });

    // Month-Year datepicker. Tampilan: Jun-2026. Database tetap disimpan: 2026-06-01.
    if (typeof flatpickr !== 'undefined' && typeof monthSelectPlugin !== 'undefined') {
        flatpickr('.month-year-picker', {
            plugins: [new monthSelectPlugin({
                shorthand: true,
                dateFormat: 'M-Y',
                altFormat: 'M-Y'
            })],
            allowInput: true
        });
    }

    // Jika area dipilih, tanggal efektif area otomatis terisi bulan-tahun saat ini.
    $('#form_area_code').on('change', function() {
        if ($(this).val() && !$('#form_effective_date_area').val()) {
            $('#form_effective_date_area').val(getCurrentMonthYear());
        }
    });
    
    // Event handler untuk sales select
    $('#form_sales_id').on('change', function() {
        var selectedOption = $(this).find('option:selected');
        var salesName = selectedOption.text(); // Ambil nama sales dari text option
        var salesId = selectedOption.val(); // Ambil ID sales
        
        $('#form_sales_name').val(salesName || '');
        if (salesId && !$('#form_effective_date_sales').val()) {
            $('#form_effective_date_sales').val(getCurrentMonthYear());
        }
    });
    
    // Validasi dan default '-' sebelum submit
    $('#formCustomer').on('submit', function(e) {
        if (!String($('#form_city').val() || '').trim()) {
            e.preventDefault();
            alert('City wajib diisi!');
            $('#form_city').focus();
            return false;
        }

        setDashIfEmpty('form_id_number');
        setDashIfEmpty('form_address');
        setDashIfEmpty('form_phone');
        setDashIfEmpty('form_email');
        setDashIfEmpty('form_contact_person');
        setDashIfEmpty('form_contact_person_phone');

        if ($('#form_area_code').val() && !$('#form_effective_date_area').val()) {
            $('#form_effective_date_area').val(getCurrentMonthYear());
        }
        if ($('#form_sales_id').val() && !$('#form_effective_date_sales').val()) {
            $('#form_effective_date_sales').val(getCurrentMonthYear());
        }
    });

    // Event handler untuk parent select - Update code berdasarkan pilihan
    $('#form_parent_id').on('change', function() {
        var selectedOption = $(this).find('option:selected');
        var parentCode = selectedOption.val(); // Ambil customer_id sebagai code
        var parentName = selectedOption.text(); // Ambil nama customer
        
        // Isi parent_customer dengan customer_id (sebagai code)
        $('#form_parent_customer').val(parentCode || '');
        
        // Optional: Tampilkan informasi untuk debugging
        if (parentCode) {
            console.log('Parent terpilih: ' + parentName + ' dengan kode: ' + parentCode);
        }
    });
});

function getCurrentMonthYear() {
    var monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var now = new Date();
    return monthNames[now.getMonth()] + '-' + now.getFullYear();
}

function formatMonthYear(value) {
    if (!value) return '';
    value = String(value);

    // Jika sudah format Jun-2026, langsung pakai
    if (/^[A-Za-z]{3}-\d{4}$/.test(value)) {
        return value;
    }

    // Jika format lama dari database DATE: 2026-06-01 / 2026-06-26
    var match = value.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (match) {
        var monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        var monthIndex = parseInt(match[2], 10) - 1;
        return monthNames[monthIndex] + '-' + match[1];
    }

    return value;
}

function setDashIfEmpty(fieldId) {
    var el = document.getElementById(fieldId);
    if (el && !String(el.value || '').trim()) {
        el.value = '-';
    }
}

function toggleAutoId(checkboxElement) {
    var idInput = document.getElementById('form_id');
    if (checkboxElement.checked) {
        idInput.value = "Auto";
        idInput.readOnly = true;
    } else {
        idInput.value = "";
        idInput.readOnly = false;
        idInput.focus();
    }
}

function showModalTambah() {
    resetCustomerNameCheck();
    document.getElementById('formCustomer').reset();
    document.getElementById('action_form').value = 'insert';
    document.getElementById('modalTitle').innerHTML = '<i class="fa fa-plus-circle text-primary"></i> Create New Master Customer';
    
    var chkAuto = document.getElementById('form_chk_auto');
    chkAuto.checked = true;
    chkAuto.disabled = false;
    
    var idInput = document.getElementById('form_id');
    idInput.value = "Auto";
    idInput.readOnly = true;
    
    document.getElementById('form_is_active').checked = true;
    
    // Reset select2 values
    $('#form_area_code option[data-legacy]').remove();
    $('#form_area_code').val('').trigger('change');
    $('#form_sales_id').val('').trigger('change');
    $('#form_parent_id').val('').trigger('change');
    $('#form_sales_name').val('');
    $('#form_parent_customer').val('');
    
    bootstrapModal.show();
}

function showModalEdit(dataObj) {
    resetCustomerNameCheck();
    document.getElementById('formCustomer').reset();
    document.getElementById('action_form').value = 'update';
    document.getElementById('modalTitle').innerHTML = '<i class="fa fa-edit text-warning"></i> Modify Customer Asset: ' + dataObj.customer;
    
    var chkAuto = document.getElementById('form_chk_auto');
    chkAuto.checked = false;
    chkAuto.disabled = true;
    
    var idInput = document.getElementById('form_id');
    idInput.value = dataObj.customer_id;
    idInput.readOnly = true;

    document.getElementById('form_customer').value = dataObj.customer;
    document.getElementById('form_city').value = dataObj.city;
    document.getElementById('form_address').value = dataObj.address;
    document.getElementById('form_contact_person').value = dataObj.contact_person;
    document.getElementById('form_contact_person_phone').value = dataObj.contact_person_phone;
    document.getElementById('form_id_number').value = dataObj.id_number;
    document.getElementById('form_phone').value = dataObj.phone;
    document.getElementById('form_credit_limit').value = dataObj.credit_limit;
    document.getElementById('form_email').value = dataObj.email;
    document.getElementById('form_old_code').value = dataObj.old_code;
    
    // Area fields
    var areaSelect = $('#form_area_code');
    areaSelect.find('option[data-legacy]').remove();
    var savedArea = dataObj.area_code || '';
    if (savedArea && !areaSelect.find('option').filter(function() { return this.value === savedArea; }).length) {
        areaSelect.append($(new Option(savedArea + ' (kode lama)', savedArea)).attr('data-legacy', '1'));
    }
    areaSelect.val(savedArea).trigger('change');
    document.getElementById('form_effective_date_area').value = formatMonthYear(dataObj.effective_date_area || '');
    document.getElementById('form_remark_area').value = dataObj.remark_area || '';
    
    // Sales fields
    $('#form_sales_id').val(dataObj.sales_id || '').trigger('change');
    document.getElementById('form_sales_name').value = dataObj.sales_name || '';
    document.getElementById('form_effective_date_sales').value = formatMonthYear(dataObj.effective_date_sales || '');
    document.getElementById('form_remark_sales').value = dataObj.remark_sales || '';
    
    document.getElementById('form_type').value = dataObj.type || 'Lokal';
    
    // Parent fields
     $('#form_parent_id').val(dataObj.parent_id || '').trigger('change');
    document.getElementById('form_parent_customer').value = dataObj.parent_customer || '';
    
    document.getElementById('form_bagian').value = dataObj.bagian || '';
    document.getElementById('form_remarks').value = dataObj.remarks || '';
    
    document.getElementById('form_is_active').checked = (dataObj.is_active === 'Checked');

    bootstrapModal.show();
}

window.showModalTambah = showModalTambah;
window.showModalEdit = showModalEdit;
window.toggleAutoId = toggleAutoId;
</script>