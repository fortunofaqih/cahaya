<?php
// index.php
// ======================================================================
// HANDLER UNTUK BACKUP (DOWNLOAD, DELETE, ACTION)
// ======================================================================
if (isset($_GET['download']) || isset($_GET['delete']) || isset($_GET['action'])) {
    include 'koneksi.php';
    
    // Jika ada parameter download, delete, atau action=backup
    if (isset($_GET['download']) || isset($_GET['delete']) || (isset($_GET['action']) && $_GET['action'] == 'backup')) {
        include 'modul/program/backup.php';
        exit;
    }
}

// ======================================================================
// AJAX INTERSCEPTOR
// ======================================================================
if (isset($_GET['action'])) {
    include 'koneksi.php';
    $page = isset($_GET['page']) ? $_GET['page'] : '';
    
    if ($page == 'sop') {
        include 'modul/transaksi/sop.php';
        exit;
    }
}

// ======================================================================
// LOAD HEADER & PROTEKSI SESSION
// ======================================================================
include 'header.php';

// ======================================================================
// ROUTING HALAMAN
// ======================================================================
$page = isset($_GET['page']) ? $_GET['page'] : 'dashboard';

switch ($page) {
    case 'dashboard':
        // Cek maintenance mode untuk IT Admin
        $configQuery = "SELECT maintenance_mode FROM sys_config WHERE id_config = 1";
        $configResult = mysqli_query($conn, $configQuery);
        $configData = mysqli_fetch_assoc($configResult);
        
        if ($configData && $configData['maintenance_mode'] == '1' && $_SESSION['id_role'] == 1) {
            echo "
            <div class='alert alert-warning alert-dismissible fade show' role='alert'>
                <i class='fa fa-exclamation-triangle me-2'></i>
                <strong>⚠️ Maintenance Mode AKTIF!</strong> 
                Hanya IT Admin yang dapat mengakses sistem. 
                Nonaktifkan di <a href='index.php?page=konfigurasi' class='alert-link'>Konfigurasi Server</a>
                <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
            </div>
            ";
        }
        
       echo "
        <div class='d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom'>
            <h1 class='h4'>Dashboard Utama</h1>
        </div>
        <div class='alert alert-info'>Selamat Datang kembali, <b>".htmlspecialchars($_SESSION['username'] ?? '')."</b>! Selamat Bekerja, anda terdaftar sebagai petugas <b>".htmlspecialchars($_SESSION['nama_role'] ?? '')."</b>.</div>
        ";
        break;

    // --- MODUL MASTER DATA ---
    case 'customer':
         echo '<script>document.getElementById("ksoRouteLoading").hidden = false;</script>';

        $ksoOutputBuffer = ob_get_status();
        if (ob_get_level() === 1 && ($ksoOutputBuffer['name'] ?? '') === 'default output handler') {
            ob_end_flush();
        }
        flush();
        include 'modul/master/customer.php';
        break;
    case 'import_customer':
        include 'modul/master/import_customer.php';
        break;
    case 'import_uom':
        include 'modul/master/import_uom_page.php';
        break;
    case 'export_customer':
        include 'modul/master/export_customer.php';
        break;
    case 'area':
        include 'modul/master/area.php';
        break;
    case 'marketing':
        include 'modul/master/marketing.php';
        break;
    case 'sales':
        include 'modul/master/sales.php';
        break;
    case 'inventory':
         echo '<script>document.getElementById("ksoRouteLoading").hidden = false;</script>';

        $ksoOutputBuffer = ob_get_status();
        if (ob_get_level() === 1 && ($ksoOutputBuffer['name'] ?? '') === 'default output handler') {
            ob_end_flush();
        }
        flush();
        include 'modul/master/inventory.php';
        break;
    case 'category':
        include 'modul/master/category.php';
        break;
    case 'gudang':
        include 'modul/master/gudang.php';
        break;
    case 'mesin':
        include 'modul/master/mesin.php';
        break;
    case 'export_mesin':
        include 'modul/master/export_mesin.php';
        break;
    case 'import_mesin':
        include 'modul/master/import_mesin.php';
        break;
    case 'uom':
        include 'modul/master/uom.php';
        break;

    // --- MODUL TRANSAKSI ---
    case 'sales_order':
        include 'modul/transaksi/sales_order.php';
        break;
    case 'edit_sales_order':
        include 'modul/transaksi/edit_sales_order.php';
        break;
    case 'save_sales_order':
        include 'modul/transaksi/save_sales_order.php';
        break;
    case 'update_sales_order':
        include 'modul/transaksi/update_sales_order.php';
        break;
    case 'add_sales_order':
        include 'modul/transaksi/add_sales_order.php';
        break;
    case 'sop':
        include 'modul/transaksi/sop.php';
        break;
    case 'shipping':
        include 'modul/transaksi/shipping.php';
        break;
    case 'add_shipping':
        include 'modul/transaksi/add_shipping.php';
        break;
    case 'save_shipping':
        include 'modul/transaksi/save_shipping.php';
        break;
    case 'edit_shipping':
        include 'modul/transaksi/edit_shipping.php';
        break;
    case 'update_shipping':
        include 'modul/transaksi/update_shipping.php';
        break;
    case 'delete_shipping':
        include 'modul/transaksi/delete_shipping.php';
        break;
    case 'cetak_shipping':
        include 'modul/transaksi/cetak_shipping.php';
        break;
    case 'rekap_sales_order':
        include 'modul/transaksi/rekap_sales_order.php';
        break;
    case 'cetak_rekap_sales_order':
        include 'modul/transaksi/cetak_rekap_sales_order.php';
        break;
	 case 'kartu_stok_order_customer':
        echo '<script>document.getElementById("ksoRouteLoading").hidden = false;</script>';

        $ksoOutputBuffer = ob_get_status();
        if (ob_get_level() === 1 && ($ksoOutputBuffer['name'] ?? '') === 'default output handler') {
            ob_end_flush();
        }
        flush();

        include 'modul/transaksi/kartu_stok_order_customer.php';
        break;
    case 'cetak_kartu_stok_order_customer':
        include 'modul/transaksi/cetak_kartu_stok_order_customer.php';
        break;
    case 'ajax_kartu_stok_order_customer_detail':
        include 'modul/transaksi/ajax_kartu_stok_order_customer_detail.php';
        break;
    case 'invoice':
        include 'modul/transaksi/invoice.php';
        break;
    case 'add_invoice_other_customer':
        define('OC_ROUTED', true);
        include 'modul/transaksi/add_invoice_other_customer.php';
        break;
    case 'save_invoice_other_customer':
        define('OC_ROUTED', true);
        include 'modul/transaksi/save_invoice_other_customer.php';
        break;
    case 'edit_invoice_other_customer':
        define('OC_ROUTED', true);
        include 'modul/transaksi/edit_invoice_other_customer.php';
        break;
    case 'update_invoice_other_customer':
        define('OC_ROUTED', true);
        include 'modul/transaksi/update_invoice_other_customer.php';
        break;
    case 'add_invoice':
        include 'modul/transaksi/add_invoice.php';
        break;
    case 'save_invoice':
        include 'modul/transaksi/save_invoice.php';
        break;
    case 'cetak_invoice':
        include 'modul/transaksi/cetak_invoice.php';
        break;
	case 'cetak_invoice_full':
        include 'modul/transaksi/cetak_invoice_full.php';
        break;
    case 'edit_invoice':
        include 'modul/transaksi/edit_invoice.php';
        break;
	 case 'update_invoice':
        include 'modul/transaksi/update_invoice.php';
        break;
    case 'delete_invoice':
        include 'modul/transaksi/delete_invoice.php';
        break;
	 case 'cetak_slip_shipping':
        include 'modul/transaksi/cetak_slip_shipping.php';
        break;
    case 'cetak_slip_without_uom_default':
        include 'modul/transaksi/cetak_slip_without_uom_default.php';
        break;
	case 'kartu_piutang':
        include 'modul/transaksi/kartu_piutang.php';
        break;
    case 'cetak_kartu_piutang':
        include 'modul/transaksi/cetak_kartu_piutang.php';
        break;
    case 'pembayaran':
         echo '<script>document.getElementById("ksoRouteLoading").hidden = false;</script>';

        $ksoOutputBuffer = ob_get_status();
        if (ob_get_level() === 1 && ($ksoOutputBuffer['name'] ?? '') === 'default output handler') {
            ob_end_flush();
        }
        flush();
        include 'modul/transaksi/pembayaran.php';
        break;
    case 'add_bayar':
        include 'modul/transaksi/add_bayar.php';
        break;
    case 'edit_bayar':
        include 'modul/transaksi/edit_bayar.php';
        break;
	 
	case 'titip_uang':
        include 'modul/transaksi/titip_uang.php';
        break;
    case 'add_titip':
        include 'modul/transaksi/add_titip.php';
        break;
    case 'edit_titip':
        include 'modul/transaksi/edit_titip.php';
        break;
    case 'detail_titip':
        include 'modul/transaksi/detail_titip.php';
        break;
	case 'aging_piutang':
        include 'modul/transaksi/aging_piutang.php';
        break;
    case 'cetak_aging_piutang_global':
        include 'modul/transaksi/cetak_aging_piutang_global.php';
        break;
    case 'cetak_aging_piutang_detail':
         echo '<script>document.getElementById("ksoRouteLoading").hidden = false;</script>';

        $ksoOutputBuffer = ob_get_status();
        if (ob_get_level() === 1 && ($ksoOutputBuffer['name'] ?? '') === 'default output handler') {
            ob_end_flush();
        }
        flush();
        include 'modul/transaksi/cetak_aging_piutang_detail.php';
        break;
	    case 'return_invoice':
        include 'modul/transaksi/return_invoice.php';
        break;
    case 'add_return':
        include 'modul/transaksi/add_return.php';
        break;
    case 'save_return':
        include 'modul/transaksi/save_return.php';
        break;
    case 'edit_return':
        include 'modul/transaksi/edit_return.php';
        break;
    case 'update_return':
        include 'modul/transaksi/update_return.php';
        break;
    case 'delete_return':
        include 'modul/transaksi/delete_return.php';
        break;
    case 'ajax_return_orders':
        include 'modul/transaksi/ajax_return_orders.php';
        break;
    case 'ajax_return_shipping_detail':
        include 'modul/transaksi/ajax_return_shipping_detail.php';
        break;
    case 'ajax_return_shipping':
        include 'modul/transaksi/ajax_return_shipping.php';
        break;
    case 'get_return_detail':
        include 'modul/transaksi/get_return_detail.php';
        break;
    case 'print_return':
        include 'modul/transaksi/print_return.php';
        break;
	case 'register_penjualan_global':
        include 'modul/transaksi/register_penjualan_global.php';
        break;
    case 'cetak_register_penjualan_global':
        include 'modul/transaksi/cetak_register_penjualan_global.php';
        break;
    case 'saldo_awal':
        include 'modul/transaksi/saldo_awal.php';
        break;
     case 'add_saldo_awal':
        include 'modul/transaksi/add_saldo_awal.php';
        break;   
    case 'save_saldo_awal':
        include 'modul/transaksi/save_saldo_awal.php';
        break;
    case 'edit_saldo_awal':
        include 'modul/transaksi/edit_saldo_awal.php';
        break;
    case 'update_saldo_awal':
        include 'modul/transaksi/update_saldo_awal.php';
        break;
    case 'delete_saldo_awal':
        include 'modul/transaksi/delete_saldo_awal.php';
        break;
    case 'add_return_mcp':
        include 'modul/transaksi/add_return_mcp.php';
        break;
    case 'save_return_mcp':
        include 'modul/transaksi/save_return_mcp.php';
        break;
    case 'edit_return_mcp':
        include 'modul/transaksi/edit_return_mcp.php';
        break;
    case 'update_return_mcp':
        include 'modul/transaksi/update_return_mcp.php';
        break;
    case 'rekap_detail_penjualan':
        include 'modul/transaksi/rekap_detail_penjualan.php';
        break;
    case 'cetak_rekap_detail_penjualan':
        include 'modul/transaksi/cetak_rekap_detail_penjualan.php';
        break;
    case 'register_penjualan_global_detail':
        include 'modul/transaksi/register_penjualan_global_detail.php';
        break;
    case 'cetak_register_penjualan_global_detail':
        include 'modul/transaksi/cetak_register_penjualan_global_detail.php';
        break;
    case 'register_penjualan_perincian':
        include 'modul/transaksi/register_penjualan_perincian.php';
        break;
    case 'cetak_register_penjualan_global_return':
        include 'modul/transaksi/cetak_register_penjualan_global_return.php';
        break;
    case 'register_penjualan_global_return':
        include 'modul/transaksi/register_penjualan_global_return.php';
        break;
    case 'register_penjualan_dinamis':
        include 'modul/transaksi/register_penjualan_dinamis.php';
        break;
    case 'cetak_register_penjualan_dinamis':
        include 'modul/transaksi/cetak_register_penjualan_dinamis.php';
        break;
    case 'koreksi_invoice':
        include 'modul/transaksi/koreksi_invoice.php';
        break;
    case 'save_koreksi_invoice':
        include 'modul/transaksi/save_koreksi_invoice.php';
        break;
    case 'edit_koreksi_invoice':
        include 'modul/transaksi/edit_koreksi_invoice.php';
        break;
    case 'delete_koreksi_invoice':
        include 'modul/transaksi/delete_koreksi_invoice.php';
        break;
    case 'diagnostic_aging_piutang_rev6_6_customer':
        include 'modul/transaksi/diagnostic_aging_piutang_rev6_6_customer.php';
        break;
    case 'history_qty':
        include 'modul/transaksi/history_qty.php';
        break;
  case 'cetak_history_qty':
        include 'modul/transaksi/cetak_history_qty.php';
        break;
    case 'penyelesaian_kredit':
        include 'modul/transaksi/penyelesaian_kredit.php';
        break;
     case 'cetak_laporan_penyelesaian_kredit':
        include 'modul/transaksi/cetak_laporan_penyelesaian_kredit.php';
        break;
     case 'kredit_historis_customer':
        include 'modul/transaksi/kredit_historis_customer.php';
        break;
   
    // --- PROGRAM / KEAMANAN ---
    case 'ganti-password':
        include 'modul/program/ganti_password.php';
        break;
    case 'user-akses':
        include 'modul/program/user_management.php';
        break;
    case 'add-menu':
        include 'modul/program/add_menu.php';
        break;
    case 'konfigurasi':
        include 'modul/program/konfigurasi.php';
        break;
    case 'backup':
        include 'modul/program/backup.php';
        break;

    // --- DEFAULT ---
    default:
        echo "<div class='alert alert-danger mt-3'>Halaman Modul tidak ditemukan atau Anda tidak memiliki akses!</div>";
        break;
}

// ======================================================================
// LOAD FOOTER
// ======================================================================
include 'footer.php';
?>