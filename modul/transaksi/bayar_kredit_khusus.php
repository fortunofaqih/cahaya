<?php
/* Dua penyelesaian kredit historis yang disetujui Finance.
 * Reporting only: tidak mengubah head_bayar, detail_bayar, retur, titip,
 * invoice, atau snapshot opening. Bukan transaksi kas/refund baru.
 */
function bkk_case(string $key): array {
    $cases = [
        'SIGIT' => ['customer'=>'C0000029','name'=>'SIGIT PLASTIK','date'=>'2026-11-30','period'=>'2026-11-01','amount'=>80000,'marker'=>'HIST_CREDIT_SIGIT_20261130','ref'=>'','opening'=>43040000],
        'KAYU' => ['customer'=>'C0000035','name'=>'KAYU MAS','date'=>'2026-12-02','period'=>'2026-12-01','amount'=>480570,'marker'=>'HIST_CREDIT_KAYU_B-000000804','ref'=>'B-000000804','opening'=>502355105],
    ];
    if (!isset($cases[$key])) throw new RuntimeException('Kasus kredit historis tidak valid.');
    return $cases[$key];
}
function bkk_stmt(mysqli $conn, string $sql, string $types='', array $args=[]): mysqli_stmt {
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('Gagal membaca data penyesuaian.');
    if ($types !== '') $stmt->bind_param($types,...$args);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Gagal memproses data penyesuaian.'); }
    return $stmt;
}
function bkk_one(mysqli $conn,string $sql,string $types='',array $args=[]): ?array {
    $s=bkk_stmt($conn,$sql,$types,$args); $result=$s->get_result();
    $row=$result->fetch_assoc(); $s->close(); return $row ?: null;
}
function bkk_existing(mysqli $conn,array $c): ?array {
    return bkk_one($conn,"SELECT id, period_date, bayar_adjust, remarks FROM aging_migration_adjustment WHERE customer_id=? AND (period_date BETWEEN ? AND LAST_DAY(?) OR LEFT(COALESCE(remarks,''),CHAR_LENGTH(?))=?) LIMIT 1",'sssss',[$c['customer'],$c['period'],$c['period'],$c['marker'],$c['marker']]);
}
function bkk_kayu_matches(mysqli $conn): bool {
    $row=bkk_one($conn,"SELECT db.id FROM head_bayar hb JOIN detail_bayar db ON db.bayar_no=hb.bayar_no WHERE hb.bayar_no='B-000000804' AND hb.customer_id='C0000035' AND hb.bayar_date='2026-12-02' AND db.id=1010 AND db.payment_source='OPENING' AND db.opening_id=14 AND db.opening_effect_piutang=1 AND db.invoice_amount=502355105.00 AND db.bayar_amount=32050030.00 AND db.cash_amount=32050030.00 AND db.titip_amount=0 AND db.sisa_after=0 LIMIT 1");
    return $row !== null;
}
function bkk_token(): string {
    if (empty($_SESSION['bkk_csrf'])) $_SESSION['bkk_csrf']=bin2hex(random_bytes(32));
    return $_SESSION['bkk_csrf'];
}
function bkk_escape($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function bkk_panel(string $key, ?array $existing, string $error=''): void {
    $c=bkk_case($key); $isKayu=$key==='KAYU';
    $action=$isKayu?'update_bayar.php':'save_bayar.php';
    $money=number_format($c['amount'],2,',','.');
    ?>
    <div class="form-card" id="bkk-panel" <?= !$isKayu?'hidden':'' ?>>
      <div class="form-section" style="margin-bottom:0">
        <div class="form-section-title">Penyesuaian Kredit Historis (-) — <?= bkk_escape($c['name']) ?></div>
        <div class="form-section-body">
          <?php if($error!==''): ?>
            <div class="warning-box warning-danger"><?= bkk_escape($error) ?></div>
          <?php elseif($existing): ?>
            <div class="warning-box warning-info">Penyesuaian tidak tersedia: sudah ada adjustment pada periode ini atau referensi kasus sudah tercatat. Periksa data existing; tidak ada penyesuaian kedua.</div>
          <?php else: ?>
            <form method="POST" action="modul/transaksi/<?= bkk_escape($action) ?>" id="bkk-form">
              <input type="hidden" name="bkk_action" value="<?= bkk_escape($key) ?>">
              <input type="hidden" name="bkk_csrf" value="<?= bkk_escape(bkk_token()) ?>">
              <input type="hidden" name="customer_id" value="<?= bkk_escape($c['customer']) ?>">
              <input type="hidden" name="bayar_no" value="<?= bkk_escape($c['ref']) ?>">
              <div class="form-grid-3">
                <div class="ff"><label>Customer</label><input readonly value="<?= bkk_escape($c['customer'].' | '.$c['name']) ?>"></div>
                <div class="ff"><label>Tanggal penyesuaian</label><input readonly value="<?= bkk_escape(date('d-M-Y',strtotime($c['date']))) ?>"></div>
                <div class="ff"><label>Cutoff</label><input readonly value="31-Jul-2026"></div>
                <?php if($isKayu): ?>
                  <div class="ff"><label>Bayar OPENING existing</label><input readonly value="32.050.030,00"></div>
                  <div class="ff"><label>Bayar sekarang (nominal pengajuan)</label><input name="bkk_requested" inputmode="numeric" required value="32.530.600,00" pattern="32\\.530\\.600,00|32530600"></div>
                  <div class="ff"><label>Selisih yang diselesaikan</label><input readonly value="480.570,00"></div>
                <?php else: ?>
                  <div class="ff"><label>Sisa kredit historis</label><input readonly value="-<?= $money ?>"></div>
                <?php endif; ?>
                <div class="ff"><label>Mutasi kolom BAYAR (Aging dan Kartu Piutang)</label><input readonly value="-<?= $money ?>"></div>
                <div class="ff"><label>Saldo kredit kasus setelah penyesuaian</label><input readonly value="0,00"></div>
                <div class="ff field-full"><label>Referensi konfirmasi Finance / customer (wajib)</label><textarea name="bkk_reason" required maxlength="120" rows="2" placeholder="Isi referensi konfirmasi kredit tidak akan diminta / dipakai lagi"></textarea></div>
                <div class="ff field-full"><label class="checkbox-line"><input type="checkbox" name="bkk_confirm" value="1" required> Saya telah memeriksa Aging pada periode terkait: kredit -Rp <?= $money ?> masih ada, belum diselesaikan melalui jalur lain, dan customer menyetujui pelepasan kredit ini.</label></div>
              </div>
              <div class="warning-box warning-info">Penyesuaian non-kas masuk Aging dan Kartu Piutang; tidak mengubah nominal kas existing, retur, atau titip. <?= $isKayu?'Referensi B-000000804 tetap; tidak menambah nilai OPENING.':'Tidak membuat No. Bayar baru.' ?></div>
              <div style="display:flex;justify-content:flex-end;margin-top:8px"><button type="submit" class="btn-vs btn-success">Simpan Penyesuaian Aging</button></div>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php
}
function bkk_handle(mysqli $conn,string $expected): void {
    if (!isset($_POST['bkk_action'])) return; // Jalur normal identik.
    $back=$expected==='KAYU'?'edit_bayar&bayar_no=B-000000804':'add_bayar';
    $tx=false; $locked=false; $lockName='';
    try {
        if ($_SERVER['REQUEST_METHOD']!=='POST' || !is_string($_POST['bkk_action']) || $_POST['bkk_action']!==$expected || empty($_SESSION['username']) || empty($_SESSION['bkk_csrf']) || !is_string($_POST['bkk_csrf']??null) || !hash_equals($_SESSION['bkk_csrf'],$_POST['bkk_csrf'])) throw new RuntimeException('Request penyesuaian tidak valid.');
        $c=bkk_case($expected);
        if (($_POST['customer_id']??null)!==$c['customer'] || ($_POST['bayar_no']??null)!==$c['ref'] || ($_POST['bkk_confirm']??null)!=='1') throw new RuntimeException('Customer, referensi atau konfirmasi tidak valid.');
        if ($expected==='KAYU' && !in_array($_POST['bkk_requested']??null,['32.530.600,00','32.530.600','32530600,00','32530600'],true)) throw new RuntimeException('Nominal khusus Kayu Mas harus Rp 32.530.600,00.');
        $reason=$_POST['bkk_reason']??null;
        if (!is_string($reason) || trim($reason)==='' || strlen(trim($reason))>120) throw new RuntimeException('Referensi konfirmasi wajib diisi, maksimal 120 byte.');
        $col=bkk_one($conn,"SHOW COLUMNS FROM aging_migration_adjustment LIKE 'id'");
        if (!$col || stripos((string)($col['Extra']??''),'auto_increment')===false) throw new RuntimeException('ID aging_migration_adjustment belum AUTO_INCREMENT. Periksa struktur tabel; tidak ada data yang diubah.');
        $lk=bkk_one($conn,"SELECT CONCAT('bkk:',SHA1(CONCAT(DATABASE(),':',?))) AS lock_name",'s',[$c['customer']]);
        $lockName=(string)$lk['lock_name'];
        $lr=bkk_one($conn,'SELECT GET_LOCK(?,10) AS ok','s',[$lockName]);
        $locked=(int)($lr['ok']??0)===1;
        if (!$locked) throw new RuntimeException('Penyesuaian sedang diproses. Coba kembali.');
        $conn->begin_transaction(); $tx=true;
        $mc=bkk_one($conn,"SELECT customer_id FROM m_customer WHERE customer_id=? AND COALESCE(is_active,'Checked')='Checked' FOR UPDATE",'s',[$c['customer']]);
        if (!$mc) throw new RuntimeException('Customer tidak aktif atau tidak ditemukan.');
        $opening=bkk_one($conn,"SELECT opening_id, opening_date, opening_balance FROM customer_opening_balance WHERE customer_id=? AND opening_date<='2026-07-31' AND LOWER(COALESCE(status,'Active'))='active' ORDER BY opening_id DESC LIMIT 1 FOR UPDATE",'s',[$c['customer']]);
        if (!$opening || $opening['opening_date']!=='2026-07-31' || abs((float)$opening['opening_balance']-$c['opening'])>0.01 || ($expected==='KAYU' && (int)$opening['opening_id']!==14)) throw new RuntimeException('Snapshot cutoff tidak sama dengan data yang diverifikasi.');
        if ($expected==='KAYU') {
            $hb=bkk_one($conn,"SELECT bayar_no FROM head_bayar WHERE bayar_no='B-000000804' AND customer_id='C0000035' FOR UPDATE");
            $db=bkk_one($conn,"SELECT id FROM detail_bayar WHERE id=1010 AND bayar_no='B-000000804' FOR UPDATE");
            if (!$hb || !$db || !bkk_kayu_matches($conn)) throw new RuntimeException('Pembayaran OPENING Kayu Mas telah berubah. Penyesuaian diblokir.');
        }
        if (bkk_existing($conn,$c)) throw new RuntimeException('Adjustment sudah tersedia pada periode tersebut atau referensi telah diproses. Tidak boleh dicatat ulang.');
        $amount=-(float)$c['amount'];
        $remarks=$c['marker'].' | non-kas; user='.substr((string)$_SESSION['username'],0,40).' | '.trim($reason);
        $stmt=bkk_stmt($conn,'INSERT INTO aging_migration_adjustment (period_date,customer_id,awal_adjust,penjualan_adjust,bayar_adjust,titip_adjust,opening_payment_adjust,remarks) VALUES (?,?,0,0,?,0,0,?)','ssds',[$c['period'],$c['customer'],$amount,$remarks]);
        $stmt->close();
        $saved=bkk_existing($conn,$c);
        if (!$saved || abs((float)$saved['bayar_adjust']-$amount)>0.001 || $saved['period_date']!==$c['period'] || strpos((string)$saved['remarks'],$c['marker'])!==0) throw new RuntimeException('Verifikasi penyesuaian gagal.');
        $conn->commit(); $tx=false;
        $msg='Penyesuaian Aging '.$c['name'].' berhasil: -Rp '.number_format($c['amount'],2,',','.').'. Pembayaran kas tidak diubah; Kartu Piutang membaca adjustment.';
        $class='success';
    } catch (Throwable $e) {
        if ($tx) $conn->rollback();
        error_log('Penyesuaian kredit historis: '.$e->getMessage());
        $msg='Penyesuaian gagal: '.$e->getMessage(); $class='danger';
    } finally {
        if ($locked) { try { bkk_one($conn,'SELECT RELEASE_LOCK(?)','s',[$lockName]); } catch(Throwable $ignore) {} }
    }
    $_SESSION['alert']='<div class="alert alert-'.$class.'">'.bkk_escape($msg).'</div>';
    header('Location: ../../index.php?page='.$back); exit;
}

/* Kayu: dua mutasi terpisah, referensi sama dengan helper Kartu Piutang. */
function bkk_kayu_state(mysqli $conn): array {
    $out=['create'=>false,'settle'=>false];
    $defs=['create'=>['HIST_CREDIT_KAYU_CREATE_B-000000804','2026-12-01',480570], 'settle'=>['HIST_CREDIT_KAYU_SETTLE_20261130','2026-11-01',-480570]];
    foreach($defs as $k=>[$marker,$period,$amount]) {
        $prefix=$marker.' |';
        $st=bkk_stmt($conn,"SELECT * FROM aging_migration_adjustment WHERE customer_id='C0000035' AND LEFT(COALESCE(remarks,''),CHAR_LENGTH(?))=?",'ss',[$prefix,$prefix]);
        $rows=$st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
        if (!$rows) continue;
        if(count($rows)!==1 || $rows[0]['period_date']!==$period || (float)$rows[0]['bayar_adjust']!== (float)$amount) throw new RuntimeException('Adjustment Kayu tidak valid/ganda.');
        foreach(['awal_adjust','penjualan_adjust','titip_adjust','opening_payment_adjust'] as $col) if((float)$rows[0][$col]!==0.0) throw new RuntimeException('Komponen adjustment Kayu tidak valid.');
        $out[$k]=true;
    }
    if($out['settle']&&!$out['create']) throw new RuntimeException('Kredit Kayu tanpa referensi pembentukan.');
    $legacy=bkk_one($conn,"SELECT id FROM aging_migration_adjustment WHERE customer_id='C0000035' AND LEFT(COALESCE(remarks,''),CHAR_LENGTH('HIST_CREDIT_KAYU_B-000000804 |'))='HIST_CREDIT_KAYU_B-000000804 |' LIMIT 1");
    if($legacy) throw new RuntimeException('Adjustment Kayu versi lama ditemukan; rekonsiliasi dahulu.');
    return $out;
}
function bkk_kayu_form(string $mode, array $state): void {
    $edit=$mode==='create'; $id=$edit?'bkk-kayu-edit':'bkk-kayu-add';
    if($edit && $state['create']) { echo '<div class="warning-box warning-info">Penyesuaian Kayu Mas sudah tercatat. Nominal kas asli tetap Rp 32.050.030. '.($state['settle']?'Kredit sudah diselesaikan.':'Lanjutkan Add Bayar tanggal 30-Nov-2026.').'</div>'; return; }
    ?>
    <div class="form-card" id="<?= $id ?>-panel" <?= $edit?'':'hidden' ?>>
      <div class="form-section-title">Penyesuaian Kredit Historis — KAYU MAS</div>
      <form method="POST" id="<?= $id ?>" action="modul/transaksi/<?= $edit?'update_bayar.php':'save_bayar.php' ?>">
        <input type="hidden" name="bkk_action" value="<?= $edit?'KAYU_CREATE':'KAYU_SETTLE' ?>">
        <input type="hidden" name="bkk_csrf" value="<?= bkk_escape(bkk_token()) ?>">
        <input type="hidden" name="customer_id" value="C0000035">
        <input type="hidden" name="bayar_no" value="B-000000804">
        <?php if ($edit): ?><input type="hidden" name="bkk_requested" id="bkk-kayu-requested" value=""><?php endif; ?>
        <p><?= $edit?'Ubah Bayar Sekarang pada baris SALDO AWAL menjadi 32.530.600,00. Selisih +480.570 dicatat non-kas pada 02-Dec-2026.':'Sisa kredit: -480.570,00 | Bayar sekarang: -480.570,00 | Sisa kredit: 0,00. Tanggal penyelesaian: 30-Nov-2026.' ?></p>
        <div class="warning-box warning-info">Penyelesaian 30-Nov mendahului tanggal pembentukan 02-Dec. Mutasi November dan Desember berbeda. Hanya lanjut bila Finance menyetujui koreksi lintas periode; tidak mengubah kas.</div>
        <div class="ff"><label>Referensi konfirmasi Finance (wajib)</label><textarea name="bkk_reason" required maxlength="120" rows="2"></textarea></div>
        <label class="checkbox-line"><input type="checkbox" name="bkk_confirm" value="1" required> Saya memverifikasi nominal, saldo kredit, dan menyetujui tanggal lintas periode.</label>
        <button class="btn-vs btn-success" type="submit"><?= $edit?'Update Penyesuaian Kayu Mas':'Simpan Penyelesaian Kredit' ?></button>
      </form>
    </div>
    <?php
}
/* Terima format rupiah yang ekuivalen, tetapi tetap wajib tepat 32530600. */
function bkk_kayu_valid_requested($raw): bool {
    if (!is_string($raw)) return false;
    $v = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', trim($raw));
    if ($v === null) return false;
    $v = preg_replace('/^Rp\.?/i', '', $v);
    return preg_match('/\A(?:32530600(?:[.,]0{1,2})?|32\.530\.600(?:,0{1,2})?|32,530,600(?:\.0{1,2})?)\z/D', $v) === 1;
}
function bkk_kayu_handle(mysqli $conn,string $mode): void {
    $edit=$mode==='create'; $back=$edit?'edit_bayar&bayar_no=B-000000804':'add_bayar'; $tx=false;$locked=false;$lock='';
    try {
        if($_SERVER['REQUEST_METHOD']!=='POST'||($_POST['bkk_action']??null)!==($edit?'KAYU_CREATE':'KAYU_SETTLE')||empty($_SESSION['username'])||empty($_SESSION['bkk_csrf'])||!is_string($_POST['bkk_csrf']??null)||!hash_equals($_SESSION['bkk_csrf'],$_POST['bkk_csrf'])||($_POST['customer_id']??null)!=='C0000035'||($_POST['bayar_no']??null)!=='B-000000804'||($_POST['bkk_confirm']??null)!=='1') throw new RuntimeException('Request tidak valid.');
        if ($edit && !bkk_kayu_valid_requested($_POST['bkk_requested'] ?? null)) throw new RuntimeException('Bayar Sekarang wajib Rp 32.530.600. Pastikan nominal pada baris SALDO AWAL sudah diubah dan gunakan tombol Update Penyesuaian Kayu Mas.');
        $reason=$_POST['bkk_reason']??null; if(!is_string($reason)||trim($reason)===''||strlen(trim($reason))>120) throw new RuntimeException('Referensi konfirmasi wajib diisi (maks. 120 byte).');
        $lock=bkk_one($conn,"SELECT CONCAT('bkk:',SHA1(CONCAT(DATABASE(),':','C0000035'))) AS lock_name")['lock_name'];
        $locked=(int)(bkk_one($conn,'SELECT GET_LOCK(?,10) AS ok','s',[$lock])['ok']??0)===1; if(!$locked) throw new RuntimeException('Penyesuaian sedang diproses.');
        $conn->begin_transaction();$tx=true;
        if(!bkk_one($conn,"SELECT customer_id FROM m_customer WHERE customer_id='C0000035' AND COALESCE(is_active,'Checked')='Checked' FOR UPDATE")) throw new RuntimeException('Customer tidak aktif.');
        if(!bkk_one($conn,"SELECT opening_id FROM customer_opening_balance WHERE opening_id=14 AND customer_id='C0000035' AND opening_date='2026-07-31' AND opening_balance=502355105 AND LOWER(COALESCE(status,'Active'))='active' FOR UPDATE")) throw new RuntimeException('Snapshot cutoff berubah.');
        bkk_one($conn,"SELECT bayar_no FROM head_bayar WHERE bayar_no='B-000000804' FOR UPDATE");
        bkk_one($conn,"SELECT id FROM detail_bayar WHERE id=1010 FOR UPDATE");
        if(!bkk_kayu_matches($conn)) throw new RuntimeException('Pembayaran OPENING asli berubah; rekonsiliasi dahulu.');
        $state=bkk_kayu_state($conn);
        if($edit ? $state['create'] : (!$state['create']||$state['settle'])) throw new RuntimeException('Tahapan tidak tersedia atau telah diproses.');
        $period=$edit?'2026-12-01':'2026-11-01';$amount=$edit?480570.0:-480570.0;
        $marker=$edit?'HIST_CREDIT_KAYU_CREATE_B-000000804':'HIST_CREDIT_KAYU_SETTLE_20261130';
        if(bkk_one($conn,"SELECT id FROM aging_migration_adjustment WHERE customer_id='C0000035' AND period_date BETWEEN ? AND LAST_DAY(?) LIMIT 1",'ss',[$period,$period])) throw new RuntimeException('Adjustment lain pada periode ini ditemukan; rekonsiliasi dahulu.');
        $remarks=$marker.' | non-kas; user='.substr((string)$_SESSION['username'],0,40).' | '.trim($reason);
        $st=bkk_stmt($conn,"INSERT INTO aging_migration_adjustment (period_date,customer_id,awal_adjust,penjualan_adjust,bayar_adjust,titip_adjust,opening_payment_adjust,remarks) VALUES (?,'C0000035',0,0,?,0,0,?)",'sds',[$period,$amount,$remarks]);$st->close();
        $after=bkk_kayu_state($conn);if(!$after[$mode]) throw new RuntimeException('Verifikasi gagal.');
        $conn->commit();$tx=false;$msg=$edit?'Kredit Kayu Mas terbentuk. Lanjutkan Add Bayar.':'Kredit Kayu Mas diselesaikan.';$class='success';
    } catch(Throwable $e) {if($tx)$conn->rollback();$msg='Penyesuaian gagal: '.$e->getMessage();$class='danger';}
    finally {if($locked)try{bkk_one($conn,'SELECT RELEASE_LOCK(?)','s',[$lock]);}catch(Throwable $ignored){}}
    $_SESSION['alert']='<div class="alert alert-'.$class.'">'.bkk_escape($msg).'</div>';header('Location: ../../index.php?page='.$back);exit;
}
