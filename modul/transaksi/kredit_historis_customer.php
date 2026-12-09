<?php
/* UI TERPISAH: tidak mengubah pemrosesan Add Bayar / Edit Bayar reguler. */
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['username'])) { header('Location: ../../login.php'); exit; }
/* Akses untuk semua user yang sudah login; validasi transaksi tetap berlaku. */
require __DIR__ . '/../../koneksi.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
mysqli_set_charset($conn, 'utf8mb4');
function kh($x){return htmlspecialchars((string)($x ?? ''),ENT_QUOTES,'UTF-8');}
if (empty($_SESSION['kh_csrf'])) $_SESSION['kh_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['kh_csrf'];
$credits=[];
try {
    $res=mysqli_query($conn,"SELECT c.*, mc.customer AS customer_name FROM historical_customer_credit c JOIN m_customer mc ON mc.customer_id=c.customer_id ORDER BY c.id");
    while ($r=mysqli_fetch_assoc($res)) $credits[]=$r;
} catch(Throwable $e){exit('Jalankan SQL migrasi terlebih dahulu. Detail: '.kh($e->getMessage()));}
$customerOptions=[];
$rc=mysqli_query($conn,"SELECT customer_id, customer FROM m_customer WHERE COALESCE(is_active,'Checked')='Checked' ORDER BY customer");
while($r=mysqli_fetch_assoc($rc)) $customerOptions[]=$r;
$invoices=[];
/* Source khusus pilot: hanya invoice single shipping TANPA penggunaan retur; kas lainnya tetap lewat Add Bayar. */
$q="SELECT hi.customer_id,hi.invoice_no,MAX(TRIM(di.shipping_no)) AS shipping_no,
           ROUND(SUM(CASE WHEN COALESCE(di.total,0)>0 THEN di.total ELSE COALESCE(di.subtotal,0) END),0) AS nominal,
           COALESCE((SELECT SUM(d.bayar_amount) FROM detail_bayar d WHERE d.invoice_no=hi.invoice_no),0) AS paid,
           (SELECT COUNT(DISTINCT TRIM(d2.shipping_no)) FROM det_invoice d2 WHERE d2.invoice_no=hi.invoice_no AND TRIM(COALESCE(d2.shipping_no,''))<>'') AS shipping_count,
           (SELECT COUNT(*) FROM detail_bayar d3 WHERE d3.invoice_no=hi.invoice_no AND TRIM(COALESCE(d3.return_id,''))<>'') AS return_links,
           (SELECT COUNT(*) FROM head_retur_invoice r WHERE r.invoice_no=hi.invoice_no AND LOWER(COALESCE(r.status,'Open'))<>'cancelled') AS return_count
    FROM head_invoice hi JOIN det_invoice di ON di.invoice_no=hi.invoice_no
    WHERE hi.invoice_date>='2026-08-01' AND hi.invoice_no NOT LIKE '%CP-MCP%'
      AND TRIM(COALESCE(di.shipping_no,''))<>'' AND di.shipping_no NOT LIKE '%CP-MCP%'
    GROUP BY hi.customer_id,hi.invoice_no
    HAVING shipping_count=1 AND return_links=0 AND return_count=0 AND nominal-paid>0.01
    ORDER BY hi.invoice_date DESC";
try { $res=mysqli_query($conn,$q); while($r=mysqli_fetch_assoc($res))$invoices[]=$r; }catch(Throwable $e){$invoiceError=$e->getMessage();}
$flash=$_SESSION['kh_flash']??'';unset($_SESSION['kh_flash']);
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Kredit Historis Customer</title>
<style>body{font:13px 'Segoe UI',Arial;background:#f1f3f6;color:#223;margin:0;padding:18px}.wrap{max-width:1060px;margin:auto}.head{background:#1e3c72;color:white;border-radius:6px;padding:16px}.card{background:white;border:1px solid #dce2ea;margin-top:13px;padding:17px;border-radius:6px}h3{margin:0 0 12px;color:#1e3c72}label{display:block;margin:10px 0 4px;font-weight:600}select,input,textarea{padding:8px;width:100%;max-width:620px;box-sizing:border-box;border:1px solid #bfc8d4;border-radius:4px}button,.btn{display:inline-block;border:0;background:#1e7e54;color:white;padding:10px 15px;border-radius:4px;text-decoration:none;cursor:pointer;margin-top:12px}.secondary{background:#677381}.note{color:#654f17;background:#fff8e5;border:1px solid #f3dfab;padding:10px;margin-top:10px}table{border-collapse:collapse;width:100%}td,th{border:1px solid #dde2e7;padding:8px;text-align:left}th{background:#eef4fd}.flash{background:#e5f5e9;padding:10px;white-space:pre-line}</style></head><body><div class="wrap"><div class="head"><h2>Kredit Lebih Bayar Historis</h2><p>Aktivasi atau pemakaian kredit — bukan mutasi Titip atau penerimaan Cash baru.</p><a class="btn secondary" href="../../index.php?page=add_bayar">Kembali ke Add Bayar</a></div>
<?php if($flash):?><div class="card flash"><?=kh($flash)?></div><?php endif;?>
<div class="card"><h3>Register Kredit</h3><table><thead><tr><th>Customer</th><th>Sumber</th><th>Disetujui</th><th>Aktif</th><th>Tersisa</th></tr></thead><tbody>
<?php foreach($credits as $c):?><tr><td><?=kh($c['customer_id'].' - '.$c['customer_name'])?></td><td><?=kh($c['source_ref'])?></td><td>Rp <?=number_format((float)$c['approved_amount'],2,',','.')?></td><td><?=kh($c['activated_bayar_no']?:'BELUM')?></td><td>Rp <?=number_format((float)$c['available_amount'],2,',','.')?></td></tr><?php endforeach;?></tbody></table></div>
<div class="card"><h3>1. Daftarkan Sumber Kredit Historis</h3>
<div class="note">Hanya untuk kredit historis yang sudah diverifikasi dari Aging, Kartu Piutang dan dokumen transaksi. Nilai Aging negatif bukan bukti otomatis bahwa kredit boleh diaktifkan. Daftarkan satu kali untuk setiap sumber kredit; jangan daftarkan ulang kredit SIGIT yang sudah aktif.</div>
<form action="save_kredit_historis.php" method="post">
<input type="hidden" name="kh_csrf" value="<?=kh($csrf)?>"><input type="hidden" name="action" value="register">
<label>Customer</label><input name="customer_id" list="kh_customers" required placeholder="Ketik ID customer (contoh C0000029)" maxlength="50" autocomplete="off">
<datalist id="kh_customers"><?php foreach($customerOptions as $co):?><option value="<?=kh($co['customer_id'])?>"><?=kh($co['customer'])?></option><?php endforeach;?></datalist>
<label>Referensi Asal Kredit (unik per customer)</label><input name="source_ref" maxlength="120" required placeholder="Contoh: KREDIT-LEBIH-20261130-REFERENSI">
<label>Nominal Kredit Terverifikasi (Rp)</label><input name="approved_amount" type="number" min="0.01" step="0.01" max="999999999999.99" required>
<label>Dasar Verifikasi (wajib)</label><textarea name="remarks" minlength="15" maxlength="500" rows="3" required placeholder="Periode Aging, nominal saldo negatif, nomor transaksi/dokumen sumber, dan alasan kredit masih tersedia"></textarea>
<label style="font-weight:normal"><input type="checkbox" name="verified" value="1" style="width:auto" required> Saya telah mencocokkan nilai kredit dengan Aging, Kartu Piutang, pembayaran/retur dan kredit yang sudah diaktifkan, serta memastikan tidak dihitung ganda.</label>
<button onclick="return confirm('Daftarkan sumber kredit ini? Pastikan bukan kredit yang sudah pernah diaktifkan.')">Daftarkan Kredit</button>
</form></div>
<div class="card"><h3>2. Aktivasi Kredit Historis</h3><div class="note">Aktivasi mencatat BAYAR negatif sesuai nominal yang didaftarkan dan membentuk kredit untuk dipakai kembali. Periksa saldo Aging terakhir dan bukti sebelum aktivasi. Proses ini bukan Cash, bukan Titip dan bukan Retur baru.</div>
<form action="save_kredit_historis.php" method="post"><input type="hidden" name="kh_csrf" value="<?=kh($csrf)?>"><input type="hidden" name="action" value="activate"><label>Kredit</label><select name="credit_id" required><option value="">-- Pilih --</option><?php foreach($credits as $c):if(!$c['activated_bayar_no']):?><option value="<?= (int)$c['id'] ?>"><?=kh($c['customer_id'].' | '.$c['source_ref'].' | Rp '.number_format((float)$c['approved_amount'],0,',','.'))?></option><?php endif;endforeach;?></select>
<label>Tanggal Aktivasi</label><input type="date" name="effective_date" value="<?=date('Y-m-d')?>" min="2026-12-01" required><label>Catatan verifikasi tambahan</label><textarea name="remarks" required rows="2" placeholder="Dasar verifikasi kelebihan bayar"></textarea><button onclick="return confirm('Pastikan nilai kredit historis telah diverifikasi dan belum diselesaikan sebelumnya. Aktivasi tidak dapat diedit dari Edit Bayar normal. Lanjutkan?')">Aktivasi kredit</button></form></div>
<div class="card"><h3>3. Gunakan Kredit untuk Invoice</h3><p>Untuk invoice baru single-shipping yang belum mempunyai retur terkait. Jika masih ada kekurangan bayar, gunakan Add Bayar normal setelah pemakaian kredit ini.</p>
<?php if(isset($invoiceError)):?><p><?=kh($invoiceError)?></p><?php endif;?>
<form action="save_kredit_historis.php" method="post"><input type="hidden" name="kh_csrf" value="<?=kh($csrf)?>"><input type="hidden" name="action" value="use"><label>Sumber Kredit Aktif</label><select name="credit_id" required id="credit"><option value="">-- Pilih --</option><?php foreach($credits as $c):if($c['activated_bayar_no'] && (float)$c['available_amount']>0.01):?><option value="<?= (int)$c['id'] ?>" data-cid="<?=kh($c['customer_id'])?>"><?=kh($c['customer_name'].' | tersedia Rp '.number_format((float)$c['available_amount'],0,',','.'))?></option><?php endif;endforeach;?></select>
<label>Invoice / Shipping Tujuan</label><select name="invoice_shipping" id="invoice" required><option value="">-- Pilih kredit dahulu --</option><?php foreach($invoices as $i):?><option value="<?=kh($i['invoice_no'].'|'.$i['shipping_no'])?>" data-cid="<?=kh($i['customer_id'])?>" hidden><?=kh($i['invoice_no'].' / '.$i['shipping_no'].' | sisa Rp '.number_format((float)$i['nominal']-(float)$i['paid'],0,',','.'))?></option><?php endforeach;?></select>
<label>Nominal Kredit Digunakan (Rupiah)</label><input name="amount" type="number" min="1" step="1" required><label>Tanggal Pemakaian</label><input type="date" name="effective_date" value="<?=date('Y-m-d')?>" min="2026-12-01" required><label>Catatan</label><textarea name="remarks" rows="2"></textarea><button onclick="return confirm('Gunakan saldo kredit untuk invoice ini?')">Gunakan Kredit</button></form></div>
</div><script>const credit=document.getElementById('credit'),inv=document.getElementById('invoice');credit.addEventListener('change',()=>{const cid=credit.options[credit.selectedIndex]?.dataset.cid||'';inv.value='';Array.from(inv.options).forEach(o=>{o.hidden=!!o.dataset.cid&&o.dataset.cid!==cid;o.disabled=!!o.dataset.cid&&o.dataset.cid!==cid;});});credit.dispatchEvent(new Event('change'));</script></body></html>
