<?php
/* Khusus mutasi non-kas yang terverifikasi; jangan membaca adjustment migrasi umum.
 * period_date adalah awal bulan untuk Aging. Tanggal ledger mengikuti referensi kasus.
 */
function kp_kredit_khusus(mysqli $conn, string $cid, string $start, string $end): array {
    $result = ['before'=>0.0,'rows'=>[]];
    $cases = [
        'C0000029'=>[['HIST_CREDIT_SIGIT_20261130','2026-11-01','2026-11-30',-80000,'Penyelesaian Kredit Historis','']],
        'C0000035'=>[
            ['HIST_CREDIT_KAYU_CREATE_B-000000804','2026-12-01','2026-12-02',480570,'Penyesuaian OPENING (non-kas)','B-000000804'],
            ['HIST_CREDIT_KAYU_SETTLE_20261130','2026-11-01','2026-11-30',-480570,'Penyelesaian Kredit Historis',''],
        ],
    ];
    if (!isset($cases[$cid])) return $result;
    $exists=$conn->query("SHOW TABLES LIKE 'aging_migration_adjustment'");
    if (!$exists || !$exists->num_rows) return $result;
    foreach ($cases[$cid] as [$marker,$period,$date,$amount,$label,$ref]) {
        if ($date > $end) continue;
        $stmt=$conn->prepare("SELECT id,bayar_adjust,awal_adjust,penjualan_adjust,titip_adjust,opening_payment_adjust FROM aging_migration_adjustment WHERE customer_id=? AND period_date=? AND LEFT(COALESCE(remarks,''),CHAR_LENGTH(?))=?");
        $prefix=$marker.' |';
        $stmt->bind_param('ssss',$cid,$period,$prefix,$prefix);
        $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (!$rows) continue;
        if (count($rows)!==1 || abs((float)$rows[0]['bayar_adjust']-$amount)>0.001) throw new RuntimeException('Data penyesuaian kredit historis tidak valid atau ganda: '.$marker);
        foreach (['awal_adjust','penjualan_adjust','titip_adjust','opening_payment_adjust'] as $k) {
            if (abs((float)$rows[0][$k])>0.001) throw new RuntimeException('Komponen penyesuaian kredit tidak valid: '.$marker);
        }
        $signed=(float)$rows[0]['bayar_adjust'];
        if ($date < $start) { $result['before'] += $signed; continue; }
        $result['rows'][]=[
            'trans_date'=>$date,'shipping_no'=>$label,'return_id'=>'','bayar_no'=>$ref,
            'payment_source'=>'HIST_CREDIT_ADJUSTMENT','opening_id'=>0,'penjualan'=>0.0,
            'retur'=>0.0,'retur_effect_piutang'=>0.0,'pembayaran'=>$signed,'payment_effect_piutang'=>$signed,
            'titip'=>0.0,'titip_effect_piutang'=>0.0,'row_type'=>'PAYMENT_HIST_CREDIT',
            'sort_order'=>60,'ref_sort'=>$marker,'historical_only'=>0,
        ];
    }
    return $result;
}
