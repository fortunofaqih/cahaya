<?php
// modul/master/export_customer.php
session_start();
if (!isset($_SESSION['username'])) { die("Akses ditolak. Silakan login terlebih dahulu."); }
include __DIR__ . '/../../koneksi.php';
while (ob_get_level() > 0) { ob_end_clean(); }
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
$filename = "Master_Customer_Lengkap_" . date('Ymd_His') . ".xls";
header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
header("Content-Disposition: attachment; filename=\"{$filename}\"");
header("Cache-Control: no-cache, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");
function e($value) {
    if ($value === null || $value === '') return '';
    $value = (string)$value;
    if (preg_match('/^[=+\-@]/', $value)) $value = "'" . $value;
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
function eUpper($value) { return e(strtoupper((string)$value)); }
function eText($value) { return ($value === null || $value === '') ? '' : '&#9;' . e($value); }
function eMoney($value) { return number_format((float)$value, 2, '.', ','); }
function eStatus($value) { return ((string)$value === 'Checked') ? 'Active' : 'Inactive'; }
$query = mysqli_query($conn, "SELECT * FROM m_customer ORDER BY customer_id ASC");
if (!$query) die("Gagal export customer: " . htmlspecialchars(mysqli_error($conn), ENT_QUOTES, 'UTF-8'));
$columns = [
    ['Customer ID', 'customer_id', 'nowrap center text-format', 'eText'],
    ['Customer', 'customer', '', 'eUpper'],
    ['City', 'city', '', 'eUpper'],
    ['Address', 'address', '', 'e'],
    ['NPWP Address', 'npwp_address', '', 'e'],
    ['Contact Person', 'contact_person', '', 'e'],
    ['CP Phone', 'contact_person_phone', 'nowrap text-format', 'eText'],
    ['NPWP', 'npwp', 'nowrap text-format', 'eText'],
    ['ID Number', 'id_number', 'nowrap text-format', 'eText'],
    ['ID Name', 'id_name', '', 'e'],
    ['Phone', 'phone', 'nowrap text-format', 'eText'],
    ['Fax', 'fax', 'nowrap text-format', 'eText'],
    ['Credit Limit', 'credit_limit', 'right nowrap number-format', 'eMoney'],
    ['Email', 'email', '', 'e'],
    ['Old Code', 'old_code', 'nowrap text-format', 'eText'],
    ['Code', 'area_code', 'nowrap text-format', 'eText'],
    ['Effective Date Area', 'effective_date_area', 'nowrap text-format', 'eText'],
    ['Remark Area', 'remark_area', '', 'e'],
    ['Sales ID', 'sales_id', 'nowrap text-format', 'eText'],
    ['Sales Name', 'sales_name', '', 'e'],
    ['Effective Date Sales', 'effective_date_sales', 'nowrap text-format', 'eText'],
    ['Remark Sales', 'remark_sales', '', 'e'],
    ['Remarks', 'remarks', '', 'e'],
    ['Type', 'type', 'center', 'e'],
    ['Tax Type', 'tax_type', 'center', 'e'],
    ['Parent ID', 'parent_id', 'nowrap text-format', 'eText'],
    ['Parent Customer', 'parent_customer', '', 'e'],
    ['ID TKU', 'id_tku', 'nowrap text-format', 'eText'],
    ['Bagian', 'bagian', '', 'e'],
    ['Transaction Tax', 'transaction_tax', '', 'e'],
    ['Transaction Tax Child', 'transaction_tax_child', '', 'e'],
    ['Is Active', 'is_active', 'center', 'eStatus'],
    ['User Created', 'user_created', 'nowrap', 'e'],
    ['Date Created', 'date_created', 'nowrap text-format', 'eText'],
    ['User Modified', 'user_modified', 'nowrap', 'e'],
    ['Date Modified', 'date_modified', 'nowrap text-format', 'eText'],
 ];
?>
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><style>
 table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 10pt; }
 th, td { border: 1px solid #aaa; padding: 2px 5px; height: 20px; vertical-align: top; }
 th { background: #e9ecef; font-weight: bold; white-space: nowrap; text-align: center; }
 td { white-space: normal; word-break: break-word; max-width: 250px; }
 td.nowrap { white-space: nowrap; }
 td.right { text-align: right; }
 td.center { text-align: center; }
 td.text-format { mso-number-format: "\\@"; }
 td.number-format { mso-number-format: "#,##0.00"; }
</style></head><body><table><thead><tr>
<?php foreach ($columns as $col): ?><th><?= e($col[0]) ?></th><?php endforeach; ?>
</tr></thead><tbody>
<?php while ($row = mysqli_fetch_assoc($query)): ?>
<tr><?php foreach ($columns as [$label, $field, $class, $formatter]): ?>
<td class="<?= e($class) ?>"><?= $formatter($row[$field] ?? '') ?></td>
<?php endforeach; ?></tr>
<?php endwhile; ?>
</tbody></table></body></html>
<?php mysqli_free_result($query); exit; ?>
