<?php
require __DIR__.'/invoice_other_common.php';
if($_SERVER['REQUEST_METHOD']!=='POST'||!isset($_SESSION['oc_csrf'])||!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['oc_csrf'],$_POST['csrf'])){http_response_code(403);exit('Request tidak valid.');}
$invoiceNo='';$locked=false;$tx=false;
try{
 $invoiceNo=oc_text($_POST,'invoice_no',30);
 $date=oc_date(oc_text($_POST,'invoice_date',10));
 $customerId=oc_text($_POST,'customer_id',20);$address=oc_text($_POST,'customer_address',65535);$city=oc_text($_POST,'customer_city',100);
 $station=oc_text($_POST,'station',50)?:'FACTORY';$type=oc_text($_POST,'payment_type',20);$term=oc_text($_POST,'payment_term',20);$daysRaw=oc_text($_POST,'days',10);$remarks=oc_text($_POST,'remarks_invoice',65535);
 if(!$customerId||!$type||$term===''||$remarks===''||!preg_match('/^\d{1,4}$/D',$daysRaw))throw new RuntimeException('Customer, payment type, term, days dan referensi retur wajib diisi.');$days=(int)$daysRaw;
 $items=$_POST['items']??null;if(!is_array($items)||count($items)<1||count($items)>100)throw new RuntimeException('Minimal 1 dan maksimal 100 item.');
 $lines=[];$sum=0;
 foreach($items as $row){if(!is_array($row))throw new RuntimeException('Detail tidak valid.');$id=oc_text($row,'inventory_id',50);$name=oc_text($row,'inventory_name');$category=oc_category($row);$qty=oc_num($row,'qty');$pack=oc_num($row,'qty_pack');$uom=strtoupper(oc_text($row,'uom',30));$up=strtoupper(oc_text($row,'uom_pack',30));$price=oc_num($row,'price',6);$eff=$pack>0?$pack:$qty;if(!$name||!$uom||($pack>0&&!$up)||$eff<=0||$price<=0)throw new RuntimeException('Nama, satuan, qty efektif dan harga wajib valid.');$sub=round($eff*$price,2,PHP_ROUND_HALF_UP);$sum+=$sub;$lines[]=[$id?:null,$name,$category,$qty,$uom,$pack,$up?:null,$price,$sub];}
 $total=round($sum,0,PHP_ROUND_HALF_UP);if($total<=0||$total>9999999999999)throw new RuntimeException('Grand Total di luar batas.');
 if(!$oc_edit){$locked=(int)(oc_one("SELECT GET_LOCK(CONCAT(DATABASE(),':invoice_other_no'),10) AS ok")['ok']??0)===1;if(!$locked)throw new RuntimeException('Nomor invoice sedang diproses. Coba lagi.');}
 $conn->begin_transaction();$tx=true;
 $c=oc_rows("SELECT customer_id,customer FROM m_customer WHERE customer_id=? AND COALESCE(is_active,'Checked')='Checked' FOR UPDATE",[$customerId]);if(count($c)!==1||trim((string)$c[0]['customer'])==='')throw new RuntimeException('Customer tidak aktif atau tidak unik.');$name=$c[0]['customer'];$user=$_SESSION['username'];
 if($oc_edit){$old=oc_one("SELECT * FROM head_invoice WHERE invoice_no=? AND invoice_type='OTHER_CUSTOMER' FOR UPDATE",[$invoiceNo]);if(!$old)throw new RuntimeException('Invoice manual tidak ditemukan.');oc_guard_edit($old);if((float)$old['down_payment']!=0||(float)$old['titip_applied']!=0)throw new RuntimeException('Invoice memiliki DP/titip; update diblokir.');
 oc_query("UPDATE head_invoice SET invoice_date=?,customer_id=?,customer_name=?,customer_address=?,customer_city=?,station=?,payment_type=?,payment_term=?,days=?,currency='IDR',remarks_invoice=?,subtotal=?,grand_total=?,payment_balance=?,piutang=?,user_modified=?,date_modified=NOW() WHERE invoice_no=? AND invoice_type='OTHER_CUSTOMER'",[$date,$customerId,$name,$address,$city,$station,$type,$term,$days,$remarks,$total,$total,$total,$total,$user,$invoiceNo])->close();
 oc_query('DELETE FROM det_invoice_manual WHERE invoice_no=?',[$invoiceNo])->close();
 $s=oc_query('UPDATE det_invoice SET subtotal=?,total=?,remarks_shipping=?,user_modified=?,date_modified=NOW() WHERE invoice_no=? AND shipping_no IS NULL',[$total,$total,$remarks,$user,$invoiceNo]);$s->close();
 }else{
 $invoiceNo=oc_next();if(oc_one('SELECT invoice_no FROM head_invoice WHERE invoice_no=? FOR UPDATE',[$invoiceNo]))throw new RuntimeException('Nomor invoice sudah digunakan. Coba lagi.');
 oc_query("INSERT INTO head_invoice (invoice_no,invoice_date,customer_id,customer_name,customer_address,customer_city,order_no,order_date,station,payment_type,payment_term,days,currency,remarks_invoice,subtotal,grand_total,down_payment,titip_applied,payment_balance,piutang,status,approval_status,create_user,date_created,invoice_type) VALUES (?,?,?,?,?,?,NULL,NULL,?,?,?,?,'IDR',?,?,?,0,0,?,?,'Open','Pending',?,NOW(),'OTHER_CUSTOMER')",[$invoiceNo,$date,$customerId,$name,$address,$city,$station,$type,$term,$days,$remarks,$total,$total,$total,$total,$user])->close();
 oc_query('INSERT INTO det_invoice (invoice_no,shipping_no,shipping_date,order_no,subtotal,total,remarks_shipping,create_user,date_created) VALUES (?,NULL,NULL,NULL,?,?,?,?,NOW())',[$invoiceNo,$total,$total,$remarks,$user])->close();
 }
 foreach($lines as $line){oc_query('INSERT INTO det_invoice_manual (invoice_no,inventory_id,inventory_name,category,qty,uom,qty_pack,uom_pack,price,subtotal) VALUES (?,?,?,?,?,?,?,?,?,?)',array_merge([$invoiceNo],$line))->close();}
 $h=oc_one('SELECT customer_id,subtotal,grand_total,piutang,payment_balance FROM head_invoice WHERE invoice_no=?',[$invoiceNo]);$d=oc_one('SELECT COUNT(*) n,COUNT(shipping_no) ships,SUM(subtotal) sub,SUM(total) tot FROM det_invoice WHERE invoice_no=?',[$invoiceNo]);$m=oc_one('SELECT COUNT(*) n,SUM(subtotal) sub FROM det_invoice_manual WHERE invoice_no=?',[$invoiceNo]);
 if(!$h||$h['customer_id']!==$customerId||(int)$d['n']!==1||(int)$d['ships']!==0||(int)$m['n']!==count($lines)||round((float)$m['sub'],0,PHP_ROUND_HALF_UP)!==$total)throw new RuntimeException('Verifikasi detail gagal.');foreach([$h['subtotal'],$h['grand_total'],$h['piutang'],$h['payment_balance'],$d['sub'],$d['tot']] as $v){if(abs((float)$v-$total)>0.001)throw new RuntimeException('Verifikasi nominal gagal.');}
 $conn->commit();$tx=false;oc_alert('Invoice '.$invoiceNo.' berhasil disimpan.','success');$url='index.php?page=invoice';
}catch(Throwable $e){if($tx)$conn->rollback();error_log('Invoice other customer: '.$e->getMessage());oc_alert('Gagal: '.$e->getMessage());$url=$oc_edit?'index.php?page=edit_invoice_other_customer&invoice_no='.urlencode($invoiceNo):'index.php?page=add_invoice_other_customer';}
finally{if($locked)oc_one("SELECT RELEASE_LOCK(CONCAT(DATABASE(),':invoice_other_no'))");}
oc_go($url);
