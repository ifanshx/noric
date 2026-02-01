<?php 
require_once '../../config/database.php';
// Set Timezone
date_default_timezone_set('Asia/Jakarta');
cek_login(); 

if ($_SESSION['role'] !== 'admin') {
    echo "<script>window.location='../dashboard.php';</script>";
    exit;
}

// --- 1. CONFIG & SETTINGS ---
$q_set = mysqli_query($conn, "SELECT * FROM settings_jam_kerja WHERE id=1");
$aturan = mysqli_fetch_assoc($q_set);

if (!$aturan) {
    die("<div style='padding:20px; color:red; font-weight:bold;'>Error: Konfigurasi Jam Kerja belum diatur.</div>");
}

// Parameter Waktu & Target
$JAM_MASUK      = $aturan['jam_masuk'];            
$JAM_IST_OUT    = $aturan['jam_istirahat_keluar']; 
$JAM_IST_IN     = $aturan['jam_istirahat_masuk'];  
$JAM_PULANG     = $aturan['jam_pulang'];           

$TARGET_FULL    = (int)$aturan['target_menit_full']; 
$TARGET_HALF    = (int)$aturan['target_menit_half']; 
$MIN_MAKAN      = (int)$aturan['min_menit_makan'];
$LEM_MIN        = (int)$aturan['lembur_min'];
$LEM_MAX        = (int)$aturan['lembur_max'];
$LEM_POT        = (int)$aturan['lembur_pengurang'];

// HITUNG RANGE SCAN
$r_masuk_start = date('H:i:s', strtotime("$JAM_MASUK - {$aturan['durasi_sebelum_masuk']} minutes"));
$r_masuk_end   = date('H:i:s', strtotime("$JAM_MASUK + {$aturan['durasi_setelah_masuk']} minutes"));

$ts_out = strtotime($JAM_IST_OUT);
$ts_in  = strtotime($JAM_IST_IN);
$ts_mid = $ts_out + (($ts_in - $ts_out) / 2); 

$r_ist_out_start = date('H:i:s', strtotime("$JAM_IST_OUT - 60 minutes"));
$r_ist_out_end   = date('H:i:s', $ts_mid); 

$r_ist_in_start  = date('H:i:s', $ts_mid + 1); 
$r_ist_in_end    = date('H:i:s', strtotime("$JAM_IST_IN + 60 minutes"));

$r_plg_start   = date('H:i:s', strtotime("$JAM_PULANG - {$aturan['durasi_sebelum_pulang']} minutes"));
$r_plg_end     = date('H:i:s', strtotime("$JAM_PULANG + {$aturan['durasi_setelah_pulang']} minutes"));


// --- 2. FILTER PERIODE ---
$default_awal  = date('Y-m-d', strtotime('monday this week'));
$default_akhir = date('Y-m-d', strtotime('sunday this week'));
$tgl_awal  = isset($_GET['tgl_awal']) ? $_GET['tgl_awal'] : $default_awal;
$tgl_akhir = isset($_GET['tgl_akhir']) ? $_GET['tgl_akhir'] : $default_akhir;

$period_obj = new DatePeriod(new DateTime($tgl_awal), new DateInterval('P1D'), new DateTime($tgl_akhir . ' +1 day'));

$jumlah_sabtu = 0;
foreach ($period_obj as $dt) { if ($dt->format('N') == 6) $jumlah_sabtu++; }

// --- 3. PRE-FETCH DATA ABSENSI ---
$absen_map = [];
$tgl_akhir_scan = date('Y-m-d H:i:s', strtotime($tgl_akhir . ' +1 day 07:00:00'));
$sql_absen = "SELECT pin, scan_date FROM absensi WHERE scan_date BETWEEN '$tgl_awal 00:00:00' AND '$tgl_akhir_scan' ORDER BY scan_date ASC";
$q_raw = mysqli_query($conn, $sql_absen);

while($r = mysqli_fetch_assoc($q_raw)) {
    $scan_ts = strtotime($r['scan_date']);
    $tgl_aktual = date('Y-m-d', $scan_ts);
    $jam = date('H:i:s', $scan_ts);
    
    if ($jam >= "00:00:00" && $jam <= "07:00:00") {
        $tgl_idx = date('Y-m-d', strtotime($tgl_aktual . ' -1 day'));
    } else {
        $tgl_idx = $tgl_aktual;
    }
    $absen_map[$r['pin']][$tgl_idx][] = $jam;
}

// --- 4. DATA PROCESSING ---
$laporan_tetap = [];
$laporan_borongan = [];

$stats_tetap = ['gapok'=>0, 'makan'=>0, 'lembur'=>0, 'denda'=>0, 'kasbon'=>0, 'thp'=>0];
$stats_borongan = ['borongan'=>0, 'kasbon'=>0, 'thp'=>0];

// QUERY USER
$q_users = mysqli_query($conn, "
    SELECT u.id, u.pin, u.fullname, u.status_karyawan, u.tim_id, u.role, mj.nama_jabatan,
    COALESCE(g.gaji_pokok, 0) as gaji_pokok, 
    COALESCE(g.uang_makan, 0) as uang_makan, 
    COALESCE(g.gaji_lembur, 0) as gaji_lembur 
    FROM users u 
    LEFT JOIN gaji_karyawan g ON u.id = g.user_id 
    LEFT JOIN master_jabatan mj ON u.jabatan_id = mj.id
    WHERE u.role IN ('user', 'kepala_bengkel') 
    ORDER BY u.fullname ASC
");

while ($u = mysqli_fetch_assoc($q_users)) {
    $uid = $u['id'];
    $pin = $u['pin'];
    
    // Deteksi Role Leader
    $is_leader = (stripos($u['nama_jabatan'], 'Leader') !== false) ? 1 : 0;

    // --- FILTER BARU: SKIP ANGGOTA BORONGAN ---
    // Jika Borongan AND Punya Tim AND Bukan Leader => Skip
    if ($u['status_karyawan'] == 'Borongan' && !empty($u['tim_id']) && $is_leader == 0) {
        continue; 
    }
    // ------------------------------------------

    $row = [
        'nama' => $u['fullname'], 'jenis' => $u['status_karyawan'],
        'gapok' => 0, 'makan_hak' => 0, 'lembur_duit' => 0, 'borongan' => 0,
        'telat_menit_total' => 0, 'lembur_menit_total' => 0, 
        'kasbon_duit' => 0, 'thp' => 0, 'hari_kerja' => 0, 'info_extra' => '', 
        'pot_pro_rata' => 0, 'um_diambil' => 0, 'pot_um_anggota' => 0
    ];

    // Label Info Extra
    if($u['role'] == 'kepala_bengkel') {
        $row['info_extra'] = 'Kepala Bengkel';
    } elseif($u['status_karyawan'] == 'Borongan') {
        if($is_leader) $row['info_extra'] = 'Mandor';
        else $row['info_extra'] = 'Perorangan'; // Anggota sudah di skip di atas
    }

    // A. LOGIKA GAJI TETAP
    if ($u['status_karyawan'] === 'Tetap' || $u['role'] === 'kepala_bengkel') {
        foreach ($period_obj as $dt) {
            $curr = $dt->format('Y-m-d');
            if ($dt->format('N') == 7) continue; 
            
            if (isset($absen_map[$pin][$curr])) {
                $scans = $absen_map[$pin][$curr];
                $in = null; $out = null; $ist_out = null; $ist_in = null;
                $is_shift_siang = false; $is_half_day = false;

                foreach($scans as $jam) {
                    if ($jam >= $r_masuk_start && $jam <= $r_masuk_end) { if(!$in) $in = $jam; }
                    elseif ($jam >= $r_ist_out_start && $jam <= $r_ist_out_end) { $ist_out = $jam; }
                    elseif ($jam >= $r_ist_in_start && $jam <= $r_ist_in_end) { 
                        if(!$in) { $in = $jam; $is_shift_siang = true; } else { $ist_in = $jam; }
                    }
                    elseif (($jam >= $r_plg_start && $jam <= $r_plg_end) || ($jam >= "00:00:00" && $jam <= "07:00:00")) { $out = $jam; }
                    elseif ($jam > $r_plg_end) { $out = $jam; }
                }

                if ($in && empty($out)) {
                    $pot_out = $ist_in ? $ist_in : $ist_out;
                    if ($pot_out) {
                         $t_in = strtotime("$curr $in"); $t_pot = strtotime("$curr $pot_out");
                         if (floor(($t_pot - $t_in) / 60) >= $TARGET_HALF) {
                             $out = $pot_out; $is_half_day = true;
                         }
                    }
                }

                if ($in && $out) {
                    $ts_in = strtotime("$curr $in");
                    $ts_out = strtotime("$curr $out");
                    if($ts_out < $ts_in) $ts_out += 86400; 
                    
                    $durasi_menit = floor(($ts_out - $ts_in) / 60);
                    
                    if (!$is_shift_siang) {
                        $ts_ist_out_real = strtotime("$curr $JAM_IST_OUT");
                        $ts_ist_in_real  = strtotime("$curr $JAM_IST_IN");
                        if ($ts_in < $ts_ist_out_real && $ts_out > $ts_ist_in_real && !$is_half_day) {
                            $durasi_menit -= 60;
                        }
                    }
                    $durasi_bersih = max(0, $durasi_menit);

                    if ($durasi_bersih >= $MIN_MAKAN) $row['makan_hak'] += $u['uang_makan'];
                    
                    if ($durasi_bersih >= $TARGET_FULL) {
                        $row['gapok'] += $u['gaji_pokok']; 
                        $row['hari_kerja'] += 1;
                        
                        $menit_lembur = $durasi_bersih - $TARGET_FULL;
                        if ($ts_out > strtotime("$curr 18:00:00")) $menit_lembur -= $LEM_POT; 
                        
                        if ($menit_lembur >= $LEM_MIN) {
                            $menit_lembur = min($menit_lembur, $LEM_MAX);
                            $row['lembur_menit_total'] += $menit_lembur;
                        }
                    } else {
                        $rasio = $durasi_bersih / $TARGET_FULL;
                        $gaji_dapat = $u['gaji_pokok'] * $rasio;
                        $row['gapok'] += $gaji_dapat;
                        $row['pot_pro_rata'] += ($u['gaji_pokok'] - $gaji_dapat);
                        $row['hari_kerja'] += $rasio;
                    }
                }
            }
        }
        $row['lembur_duit'] = ($row['lembur_menit_total'] / 60) * $u['gaji_lembur'];
    } 
    
    // B. LOGIKA BORONGAN (Hanya Mandor & Perorangan yang lolos kesini)
    else {
        $res_prod = mysqli_query($conn, "SELECT SUM(total_upah) as upah FROM hasil_produksi_borongan WHERE user_id = '$uid' AND status = 'Approved' AND tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir'");
        $data_prod = mysqli_fetch_assoc($res_prod);
        $row['borongan'] = $data_prod['upah'] ?? 0;
    }

    // C. POTONGAN KASBON & UANG MAKAN
    $kasbon_murni = 0;
    if ($jumlah_sabtu > 0) {
        $res_bon = mysqli_query($conn, "SELECT nominal, tenor, terbayar FROM kasbon WHERE user_id = '$uid' AND status = 'Approved' AND (nominal - terbayar) > 0");
        while ($b = mysqli_fetch_assoc($res_bon)) {
            $cicilan = ceil($b['nominal'] / $b['tenor']);
            $sisa = $b['nominal'] - $b['terbayar'];
            $kasbon_murni += min($cicilan * $jumlah_sabtu, $sisa);
        }
    }

    $res_um = mysqli_query($conn, "SELECT SUM(nominal) as total FROM uang_makan WHERE user_id = '$uid' AND status = 'Approved' AND tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir'");
    $um_diambil = mysqli_fetch_assoc($res_um)['total'] ?? 0;

    $pot_mandor = 0;
    // Jika Mandor, Hitung Uang Makan Anggota
    if ($is_leader == 1 && !empty($u['tim_id'])) {
        $tim_id = $u['tim_id'];
        $q_agg = mysqli_query($conn, "SELECT id FROM users WHERE tim_id = '$tim_id' AND id != '$uid'");
        $ids = []; while($a = mysqli_fetch_assoc($q_agg)) $ids[] = $a['id'];
        
        if(!empty($ids)) {
            $str_ids = implode(',', $ids);
            $q_um_agg = mysqli_query($conn, "SELECT SUM(nominal) as total FROM uang_makan WHERE user_id IN ($str_ids) AND status = 'Approved' AND tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir'");
            $pot_mandor = mysqli_fetch_assoc($q_um_agg)['total'] ?? 0;
        }
    }

    // Anggota sudah di-skip, jadi logic dibawah ini untuk Mandor/Perorangan
    $row['um_diambil'] = $um_diambil; 
    $row['kasbon_duit'] = $kasbon_murni + $um_diambil + $pot_mandor;
    
    $pendapatan = $row['gapok'] + $row['makan_hak'] + $row['lembur_duit'] + $row['borongan'];
    $row['thp'] = max(0, $pendapatan - $row['kasbon_duit']);

    if ($u['status_karyawan'] === 'Tetap' || $u['role'] === 'kepala_bengkel') {
        $laporan_tetap[] = $row;
        $stats_tetap['gapok'] += $row['gapok']; $stats_tetap['makan'] += $row['makan_hak'];
        $stats_tetap['lembur'] += $row['lembur_duit']; $stats_tetap['denda'] += $row['pot_pro_rata'];
        $stats_tetap['kasbon'] += $row['kasbon_duit']; $stats_tetap['thp'] += $row['thp'];
    } else {
        $laporan_borongan[] = $row;
        $stats_borongan['borongan'] += $row['borongan'];
        $stats_borongan['kasbon'] += $row['kasbon_duit']; $stats_borongan['thp'] += $row['thp'];
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <?php include '../../layout/header.php'; ?>
    <link href="https://fonts.googleapis.com/css2?family=Courier+Prime:wght@400;700&family=Inter:wght@400;500;600;800&display=swap" rel="stylesheet">
    <style>
        .laporan-wrapper { font-family: 'Inter', sans-serif; color: #1f2937; padding: 20px; }
        :root { --accent-green: #10b981; --accent-red: #ef4444; --accent-blue: #3b82f6; --accent-orange: #f97316; }
        
        .page-header-custom { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 25px; }
        .page-header-custom h1 { font-size: 24px; font-weight: 800; margin: 0; }
        
        /* RESPONSIVE FILTER BAR */
        .filter-bar { 
            background: #fff; padding: 15px 20px; border-radius: 12px; border: 1px solid #e5e7eb; 
            display: flex; gap: 10px; margin-bottom: 25px; align-items:center; flex-wrap: wrap;
        }
        .date-input { border: 1px solid #e5e7eb; padding: 8px; border-radius: 8px; font-size:13px; }
        .btn-apply { background: #1f2937; color: #fff; padding: 8px 20px; border-radius: 8px; cursor: pointer; border:none; transition: 0.2s; }
        .btn-apply:hover { background: #374151; }

        /* RESPONSIVE TABLE WRAPPER */
        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; margin-bottom: 40px; border-radius: 16px; border: 1px solid #e5e7eb; }
        .table-custom { width: 100%; border-collapse: collapse; background: #fff; min-width: 800px; /* Min width agar scrollable */ }
        .table-custom th { background: #f9fafb; padding: 15px; font-size: 11px; text-transform: uppercase; color: #6b7280; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
        .table-custom td { padding: 12px 15px; border-bottom: 1px solid #f3f4f6; font-size: 13px; text-align:center; vertical-align: middle; white-space: nowrap; }
        .table-custom tfoot td { background: #f8fafc; font-weight: 800; border-top: 2px solid #e5e7eb; color: #374151; padding: 15px; }
        
        .font-mono { font-family: 'Courier Prime', monospace; font-weight: 700; }
        .val-plus { color: #15803d; } .val-min { color: #b91c1c; } .val-thp { color: #2563eb; font-weight: 800; }
        
        .section-divider { 
            background: #f3f4f6; border-left: 5px solid #1f2937; padding: 10px 15px; 
            margin-bottom: 15px; font-size: 14px; font-weight: 800; color: #1f2937; 
            border-radius: 4px; text-transform: uppercase; letter-spacing: 0.5px;
        }
        
        .total-box {
            background: #1f2937; color: #fff; padding: 20px; border-radius: 16px; 
            display: flex; justify-content: space-between; align-items: center;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
        }

        /* MOBILE QUERY */
        @media (max-width: 768px) {
            .content-wrapper { padding: 15px; }
            .page-header-custom { flex-direction: column; align-items: flex-start; gap: 15px; }
            .page-header-custom button { width: 100%; }
            .filter-bar { flex-direction: column; align-items: stretch; }
            .date-input { width: 100%; }
            .btn-apply { width: 100%; }
            .total-box { flex-direction: column; text-align: center; gap: 10px; }
        }

        @media print { 
            .no-print { display: none !important; } 
            .table-custom th, .table-custom td { border: 1px solid #000; } 
            .table-responsive { border: none; overflow: visible; }
            @page { size: landscape; margin: 10mm; } 
        }
    </style>
</head>
<body>
    <?php include '../../layout/sidebar.php'; ?>
    <div class="content-wrapper">
        <div class="laporan-wrapper">
            <div class="page-header-custom no-print">
                <div>
                    <h1>Laporan Penggajian</h1>
                    <p style="color:#64748b; margin-top:5px;">Periode: <b><?= date('d M Y', strtotime($tgl_awal)) ?></b> - <b><?= date('d M Y', strtotime($tgl_akhir)) ?></b></p>
                </div>
                <button onclick="window.print()" class="btn-apply"><i class="fa fa-print"></i> Cetak PDF</button>
            </div>

            <div class="filter-bar no-print">
                <form method="GET" style="display:flex; gap:10px; flex-wrap:wrap; width:100%; align-items:center;">
                    <div style="flex:1;">
                        <input type="date" name="tgl_awal" value="<?= $tgl_awal ?>" class="date-input" style="width:100%">
                    </div>
                    <span style="font-weight:bold; color:#9ca3af;">s/d</span>
                    <div style="flex:1;">
                        <input type="date" name="tgl_akhir" value="<?= $tgl_akhir ?>" class="date-input" style="width:100%">
                    </div>
                    <button type="submit" class="btn-apply" style="min-width:100px;">Filter</button>
                </form>
            </div>

            <div class="section-divider">KARYAWAN TETAP & HARIAN</div>
            <div class="table-responsive">
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th style="text-align:left;">Nama Karyawan</th>
                            <th>Status</th>
                            <th>Gaji Pokok</th>
                            <th>Makan</th>
                            <th>Lembur</th>
                            <th>Pot. Pro-Rata</th>
                            <th>Kasbon/UM</th>
                            <th>THP FINAL</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($laporan_tetap as $r): ?>
                        <tr>
                            <td style="text-align:left; font-weight:700;">
                                <?= $r['nama'] ?>
                                <div style="font-size:10px; font-weight:400; color:#64748b;">Hari Kerja: <?= number_format($r['hari_kerja'],1) ?></div>
                            </td>
                            <td><small><?= $r['jenis'] ?><br><?= $r['info_extra'] ?></small></td>
                            <td class="font-mono">Rp <?= number_format($r['gapok']) ?></td>
                            <td class="font-mono">Rp <?= number_format($r['makan_hak']) ?></td>
                            <td class="font-mono val-plus">+<?= number_format($r['lembur_duit']) ?></td>
                            <td class="font-mono val-min">-<?= number_format($r['pot_pro_rata']) ?></td>
                            <td class="font-mono val-min">-<?= number_format($r['kasbon_duit']) ?></td>
                            <td class="font-mono val-thp">Rp <?= number_format($r['thp']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($laporan_tetap)): ?>
                            <tr><td colspan="8" style="padding:20px; color:#9ca3af;">Tidak ada data.</td></tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="2" style="text-align:right;">SUBTOTAL TETAP</td>
                            <td class="font-mono">Rp <?= number_format($stats_tetap['gapok']) ?></td>
                            <td class="font-mono">Rp <?= number_format($stats_tetap['makan']) ?></td>
                            <td class="font-mono val-plus">+<?= number_format($stats_tetap['lembur']) ?></td>
                            <td class="font-mono val-min">-<?= number_format($stats_tetap['denda']) ?></td>
                            <td class="font-mono val-min">-<?= number_format($stats_tetap['kasbon']) ?></td>
                            <td class="font-mono val-thp">Rp <?= number_format($stats_tetap['thp']) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="section-divider">KARYAWAN BORONGAN (MANDOR & PERORANGAN)</div>
            <div class="table-responsive">
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th style="text-align:left;">Nama Karyawan</th>
                            <th>Status</th>
                            <th>Upah Borongan</th>
                            <th>Kasbon/UM</th>
                            <th>THP FINAL</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($laporan_borongan as $r): ?>
                        <tr>
                            <td style="text-align:left; font-weight:700;"><?= $r['nama'] ?></td>
                            <td><small><?= $r['jenis'] ?><br><?= $r['info_extra'] ?></small></td>
                            <td class="font-mono val-plus">Rp <?= number_format($r['borongan']) ?></td>
                            <td class="font-mono val-min">-<?= number_format($r['kasbon_duit']) ?></td>
                            <td class="font-mono val-thp">Rp <?= number_format($r['thp']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($laporan_borongan)): ?>
                            <tr><td colspan="5" style="padding:20px; color:#9ca3af;">Tidak ada data.</td></tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="2" style="text-align:right;">SUBTOTAL BORONGAN</td>
                            <td class="font-mono">Rp <?= number_format($stats_borongan['borongan']) ?></td>
                            <td class="font-mono val-min">-<?= number_format($stats_borongan['kasbon']) ?></td>
                            <td class="font-mono val-thp">Rp <?= number_format($stats_borongan['thp']) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            
            <div class="total-box">
                <span style="font-weight: 800; font-size: 16px; text-transform:uppercase; letter-spacing:1px;">Grand Total Pengeluaran Gaji</span>
                <span class="font-mono" style="font-size: 24px;">Rp <?= number_format($stats_tetap['thp'] + $stats_borongan['thp']) ?></span>
            </div>
        </div>
    </div>
    <?php include '../../layout/footer.php'; ?>
</body>
</html>