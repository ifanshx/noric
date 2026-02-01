<?php 
require_once '../../config/database.php';
date_default_timezone_set('Asia/Jakarta');
cek_login(); 

// --- 1. CONFIG JAM KERJA (DARI DATABASE BARU) ---
$q_set = mysqli_query($conn, "SELECT * FROM settings_jam_kerja WHERE id=1");
$aturan = mysqli_fetch_assoc($q_set);

if (!$aturan) {
    die("<div style='padding:20px; color:red; font-weight:bold;'>Error: Konfigurasi Jam Kerja tidak ditemukan.</div>");
}

// Parameter Waktu & Durasi
$JAM_MASUK      = $aturan['jam_masuk'];            
$JAM_IST_OUT    = $aturan['jam_istirahat_keluar']; 
$JAM_IST_IN     = $aturan['jam_istirahat_masuk'];  
$JAM_PULANG     = $aturan['jam_pulang'];           

// Parameter Target & Toleransi
$TARGET_FULL    = (int)$aturan['target_menit_full'];  
$TARGET_HALF    = (int)$aturan['target_menit_half'];  
$MIN_MAKAN      = (int)$aturan['min_menit_makan']; 
// (Toleransi telat dll, opsional untuk slip gaji tapi ada di DB)

// Parameter Lembur
$LEM_MIN        = (int)$aturan['lembur_min'];         
$LEM_MAX        = (int)$aturan['lembur_max'];         
$LEM_POT        = (int)$aturan['lembur_pengurang'];   

// HITUNG RANGE WAKTU SCAN (MIDPOINT LOGIC - SESUAI SETTING BARU)
$r_masuk_start = date('H:i:s', strtotime("$JAM_MASUK - {$aturan['durasi_sebelum_masuk']} minutes"));
$r_masuk_end   = date('H:i:s', strtotime("$JAM_MASUK + {$aturan['durasi_setelah_masuk']} minutes"));

// Istirahat (Hardcode range 60 menit sebelum/sesudah jam set, atau sesuaikan kebutuhan)
$ts_out = strtotime($JAM_IST_OUT);
$ts_in  = strtotime($JAM_IST_IN);
$ts_mid = $ts_out + (($ts_in - $ts_out) / 2); 

$r_ist_out_start = date('H:i:s', strtotime("$JAM_IST_OUT - 60 minutes"));
$r_ist_out_end   = date('H:i:s', $ts_mid); 

$r_ist_in_start  = date('H:i:s', $ts_mid + 1); 
$r_ist_in_end    = date('H:i:s', strtotime("$JAM_IST_IN + 60 minutes"));

$r_plg_start   = date('H:i:s', strtotime("$JAM_PULANG - {$aturan['durasi_sebelum_pulang']} minutes"));
$r_plg_end     = date('H:i:s', strtotime("$JAM_PULANG + {$aturan['durasi_setelah_pulang']} minutes"));


// --- 2. DATA USER & LOGIKA BARU ---
$my_uid = $_SESSION['user_id'];
// UPDATE: Ambil jabatan untuk cek mandor
$q_user = mysqli_query($conn, "
    SELECT u.*, g.gaji_pokok, g.uang_makan, g.gaji_lembur, mj.nama_jabatan
    FROM users u 
    LEFT JOIN gaji_karyawan g ON u.id = g.user_id 
    LEFT JOIN master_jabatan mj ON u.jabatan_id = mj.id
    WHERE u.id = '$my_uid'
");
$user_data = mysqli_fetch_assoc($q_user);

// Cek apakah Mandor (via Jabatan)
$is_mandor_role = (stripos($user_data['nama_jabatan'], 'Leader') !== false) ? 1 : 0;

// Logika Anggota Tim vs Mandor
$is_anggota_borongan = ($user_data['status_karyawan'] == 'Borongan' && !empty($user_data['tim_id']) && $is_mandor_role == 0);
$is_mandor_borongan  = ($user_data['status_karyawan'] == 'Borongan' && $is_mandor_role == 1);


// --- 3. FILTER PERIODE ---
$default_awal  = date('Y-m-d', strtotime('monday this week'));
$default_akhir = date('Y-m-d', strtotime('sunday this week'));

$tgl_awal  = isset($_GET['tgl_awal']) ? $_GET['tgl_awal'] : $default_awal;
$tgl_akhir = isset($_GET['tgl_akhir']) ? $_GET['tgl_akhir'] : $default_akhir;

// --- 4. ENGINE HITUNG GAJI ---
$gaji = [
    'gapok_total' => 0, 'makan_hak' => 0, 'lembur_total_rp' => 0, 'borongan_total' => 0,
    'kasbon_total' => 0, 'um_diambil' => 0, 'pot_um_anggota' => 0,
    'thp' => 0, 'lembur_menit_total' => 0, 
    'detail_log' => [], 'detail_produksi' => [], 'detail_um_anggota' => []
];

// =========================================================
// A. LOGIKA PENDAPATAN (KARYAWAN TETAP)
// =========================================================
if ($user_data['status_karyawan'] === 'Tetap') {
    $pin = $user_data['pin'];
    $absen_raw = [];
    
    $tgl_akhir_plus = date('Y-m-d H:i:s', strtotime($tgl_akhir . ' +1 day 07:00:00'));
    $q_absen = mysqli_query($conn, "SELECT scan_date FROM absensi WHERE pin = '$pin' AND scan_date BETWEEN '$tgl_awal 00:00:00' AND '$tgl_akhir_plus' ORDER BY scan_date ASC");
    
    while($row = mysqli_fetch_assoc($q_absen)) {
        $scan_ts = strtotime($row['scan_date']);
        $tgl_aktual = date('Y-m-d', $scan_ts);
        $jam = date('H:i:s', $scan_ts);
        
        // Logika Shift Malam (Scan 00-07 pagi masuk ke hari sebelumnya)
        if ($jam >= "00:00:00" && $jam <= "07:00:00") {
            $tgl_idx = date('Y-m-d', strtotime($tgl_aktual . ' -1 day'));
        } else {
            $tgl_idx = $tgl_aktual;
        }
        $absen_raw[$tgl_idx][] = $jam;
    }

    $period = new DatePeriod(new DateTime($tgl_awal), new DateInterval('P1D'), new DateTime($tgl_akhir . ' +1 day'));
    
    foreach ($period as $dt_obj) {
        $curr = $dt_obj->format('Y-m-d');
        if ($dt_obj->format('N') == 7) continue; // Skip Minggu

        $log = ['tgl' => $curr, 'status' => 'Alpha', 'ket' => '-'];

        if (isset($absen_raw[$curr])) {
            $scans = $absen_raw[$curr];
            $in = null; $out = null; $ist_out = null; $ist_in = null;
            $is_shift_siang = false; $is_half_day = false;

            // Simple Logic Scan Capture
            foreach($scans as $jam) {
                if ($jam >= $r_masuk_start && $jam <= $r_masuk_end) { if(!$in) $in = $jam; }
                elseif ($jam >= $r_ist_out_start && $jam <= $r_ist_out_end) { $ist_out = $jam; }
                elseif ($jam >= $r_ist_in_start && $jam <= $r_ist_in_end) { 
                    if(!$in) { $in = $jam; $is_shift_siang = true; } else { $ist_in = $jam; }
                }
                elseif (($jam >= $r_plg_start && $jam <= $r_plg_end) || ($jam >= "00:00:00" && $jam <= "07:00:00")) { $out = $jam; }
                elseif ($jam > $r_plg_end) { $out = $jam; }
            }

            // Cek Half Day (Jika pulang saat istirahat)
            if ($in && empty($out)) {
                $pot_out = $ist_in ? $ist_in : $ist_out;
                if ($pot_out) {
                     $t_in = strtotime("$curr $in"); $t_pot = strtotime("$curr $pot_out");
                     if (floor(($t_pot - $t_in) / 60) >= $TARGET_HALF) {
                         $out = $pot_out; $is_half_day = true;
                     }
                }
            }

            if ($in) {
                $log['status'] = "Hadir";
                if ($out) {
                    $ts_in = strtotime("$curr $in");
                    $ts_out = strtotime("$curr $out");
                    if ($ts_out < $ts_in) $ts_out += 86400; // Cross day

                    $durasi_menit = floor(($ts_out - $ts_in) / 60);
                    
                    // Potong jam istirahat jika bukan shift siang & bukan setengah hari
                    if (!$is_shift_siang) {
                        $ts_ist_out_real = strtotime("$curr $JAM_IST_OUT");
                        $ts_ist_in_real  = strtotime("$curr $JAM_IST_IN");
                        if ($ts_in < $ts_ist_out_real && $ts_out > $ts_ist_in_real && !$is_half_day) {
                            $durasi_menit -= 60;
                        }
                    }
                    $durasi_bersih = max(0, $durasi_menit);

                    // Hitung Uang Makan
                    if ($durasi_bersih >= $MIN_MAKAN) {
                        $gaji['makan_hak'] += $user_data['uang_makan'];
                    }

                    // Hitung Gapok
                    if ($durasi_bersih >= $TARGET_FULL) {
                        $gaji['gapok_total'] += $user_data['gaji_pokok'];
                        $log['status'] = "Full Day";
                        
                        // Hitung Lembur
                        $menit_lembur = $durasi_bersih - $TARGET_FULL;
                        // Potong maghrib jika lewat jam 18:00
                        if ($ts_out > strtotime("$curr 18:00:00")) $menit_lembur -= $LEM_POT;
                        
                        if ($menit_lembur >= $LEM_MIN) {
                            $menit_lembur = min($menit_lembur, $LEM_MAX);
                            $gaji['lembur_menit_total'] += $menit_lembur;
                            $gaji['lembur_total_rp'] += ($menit_lembur / 60) * $user_data['gaji_lembur'];
                            $log['status'] = "Lembur";
                        }
                    } else {
                        // Pro Rata (Opsional, di sini dihitung proporsional)
                        $upah_pro_rata = ($durasi_bersih / $TARGET_FULL) * $user_data['gaji_pokok'];
                        $gaji['gapok_total'] += $upah_pro_rata;
                        $log['status'] = ($durasi_bersih >= $TARGET_HALF) ? "Half Day" : "Low Hour";
                    }
                    
                    $jam_show = floor($durasi_bersih/60);
                    $menit_show = $durasi_bersih%60;
                    $log['ket'] = "Durasi: {$jam_show}j {$menit_show}m";

                } else {
                    $log['status'] = "Invalid"; $log['ket'] = "Lupa Pulang";
                }
            }
        }
        $gaji['detail_log'][] = $log;
    }
}

// =========================================================
// B. LOGIKA PENDAPATAN (KARYAWAN BORONGAN)
// =========================================================
if ($user_data['status_karyawan'] == 'Borongan') {
    // UPDATE NAMA TABEL: hasil_produksi_borongan
    $q_prod = mysqli_query($conn, "
        SELECT * FROM hasil_produksi_borongan 
        WHERE user_id = '$my_uid' 
        AND status = 'Approved' 
        AND tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir' 
        ORDER BY tanggal ASC
    ");
    while($prod = mysqli_fetch_assoc($q_prod)) {
        $gaji['detail_produksi'][] = $prod;
        $gaji['borongan_total'] += $prod['total_upah'];
    }
    
    // Jika Anggota Tim -> Hasilnya 0 (Diambil Mandor)
    if ($is_anggota_borongan) {
        $gaji['borongan_total'] = 0; 
    }
}

// =========================================================
// C. LOGIKA POTONGAN
// =========================================================

// 1. Kasbon
$jumlah_sabtu = 0;
foreach (new DatePeriod(new DateTime($tgl_awal), new DateInterval('P1D'), new DateTime($tgl_akhir . ' +1 day')) as $d) {
    if ($d->format('N') == 6) $jumlah_sabtu++;
}
if ($jumlah_sabtu > 0) {
    $q_bon = mysqli_query($conn, "SELECT nominal, tenor, terbayar FROM kasbon WHERE user_id = '$my_uid' AND status = 'Approved' AND (nominal - terbayar) > 0");
    while ($b = mysqli_fetch_assoc($q_bon)) {
        $cicilan = ceil($b['nominal'] / $b['tenor']);
        $sisa = $b['nominal'] - $b['terbayar'];
        $gaji['kasbon_total'] += min($cicilan * $jumlah_sabtu, $sisa);
    }
}

// 2. Uang Makan Sendiri (Yang Diambil)
$q_um = mysqli_query($conn, "SELECT SUM(nominal) as total FROM uang_makan WHERE user_id = '$my_uid' AND status = 'Approved' AND tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir'");
$d_um = mysqli_fetch_assoc($q_um);
$um_total_diambil = $d_um['total'] ?? 0;

// Logika Tampilan Potongan Uang Makan
if ($is_anggota_borongan) {
    // Anggota tidak bayar, dibayarin Mandor
    $gaji['um_diambil'] = 0; 
} else {
    $gaji['um_diambil'] = $um_total_diambil;
}

// 3. Potongan Uang Makan Anggota (Khusus Mandor)
if ($is_mandor_borongan) {
    $tim_id = $user_data['tim_id']; // UPDATE: Pakai tim_id
    // Cari anggota tim ini
    $q_anggota = mysqli_query($conn, "SELECT id FROM users WHERE tim_id='$tim_id' AND id != '$my_uid'"); // Exclude diri sendiri
    $ids_anggota = [];
    while($agm = mysqli_fetch_assoc($q_anggota)) { $ids_anggota[] = $agm['id']; }

    if(!empty($ids_anggota)) {
        $ids_str = implode(',', $ids_anggota);
        $q_um_agg = mysqli_query($conn, "SELECT SUM(nominal) as total FROM uang_makan WHERE user_id IN ($ids_str) AND status = 'Approved' AND tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir'");
        $d_agg = mysqli_fetch_assoc($q_um_agg);
        $gaji['pot_um_anggota'] = $d_agg['total'] ?? 0;

        // Detail siapa saja
        if ($gaji['pot_um_anggota'] > 0) {
            $q_dt_um = mysqli_query($conn, "SELECT u.fullname, um.nominal, um.tanggal FROM uang_makan um JOIN users u ON um.user_id = u.id WHERE um.user_id IN ($ids_str) AND um.status = 'Approved' AND um.tanggal BETWEEN '$tgl_awal' AND '$tgl_akhir' ORDER BY um.tanggal ASC");
            while($row_um = mysqli_fetch_assoc($q_dt_um)) { $gaji['detail_um_anggota'][] = $row_um; }
        }
    }
}

// FINAL THP
$pendapatan = $gaji['gapok_total'] + $gaji['makan_hak'] + $gaji['lembur_total_rp'] + $gaji['borongan_total'];
$potongan   = $gaji['kasbon_total'] + $gaji['um_diambil'] + $gaji['pot_um_anggota'];
$gaji['thp'] = max(0, $pendapatan - $potongan);

$label_periode = date('d M Y', strtotime($tgl_awal)) . " - " . date('d M Y', strtotime($tgl_akhir));
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <?php include '../../layout/header.php'; ?>
    <link href="https://fonts.googleapis.com/css2?family=Courier+Prime:wght@400;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" />
    <style>
        :root { --primary: #1e293b; --accent: #4f46e5; --success: #10b981; --danger: #ef4444; --bg-body: #f8fafc; }
        body { background-color: var(--bg-body); font-family: 'Plus Jakarta Sans', sans-serif; color: #334155; }
        
        .content-wrapper { padding: 30px 20px; }
        
        /* CARD SLIP */
        .slip-card { 
            max-width: 600px; margin: 0 auto; background: #fff; border-radius: 16px; 
            box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); 
            overflow: hidden; position: relative; border-top: 5px solid var(--accent);
        }
        .slip-header { 
            text-align: center; padding: 30px 20px 20px; border-bottom: 2px dashed #e2e8f0; background: #fff;
        }
        .slip-title { font-weight: 800; font-size: 20px; text-transform: uppercase; letter-spacing: 0.5px; color: var(--primary); }
        .slip-subtitle { font-size: 13px; color: #64748b; margin-top: 5px; font-weight: 500; }
        
        .slip-body { padding: 30px; }
        
        /* ROWS & ITEMS */
        .section-header { 
            font-size: 11px; text-transform: uppercase; color: #94a3b8; font-weight: 700; 
            margin: 20px 0 10px; letter-spacing: 0.5px; 
        }
        
        .row-item { 
            display: flex; justify-content: space-between; align-items: center; 
            padding: 10px 0; border-bottom: 1px dashed #f1f5f9; font-size: 14px; 
        }
        .row-item:last-child { border-bottom: none; }
        .row-label { color: #475569; font-weight: 500; }
        .row-val { font-family: 'Courier Prime', monospace; font-weight: 700; color: #1e293b; }
        
        .val-plus { color: var(--success); }
        .val-min { color: var(--danger); }
        
        /* TOTAL BOX */
        .total-box { 
            background: #f8fafc; padding: 20px; border-radius: 12px; margin-top: 25px; 
            display: flex; justify-content: space-between; align-items: center; border: 1px solid #e2e8f0;
        }
        .total-label { font-weight: 800; color: var(--primary); font-size: 14px; }
        .total-val { font-family: 'Courier Prime', monospace; font-weight: 700; color: var(--accent); font-size: 22px; }

        /* FILTER BAR */
        .filter-bar { 
            display: flex; gap: 10px; margin-bottom: 25px; justify-content: center; flex-wrap: wrap;
        }
        .date-input { 
            padding: 10px 15px; border: 1px solid #cbd5e1; border-radius: 8px; 
            font-size: 14px; font-weight: 600; color: #334155; 
        }
        .btn-filter { 
            background: var(--accent); color: white; border: none; padding: 10px 25px; 
            border-radius: 8px; font-size: 14px; font-weight: 700; cursor: pointer; 
            box-shadow: 0 4px 6px rgba(79, 70, 229, 0.2); transition: 0.2s;
        }
        .btn-filter:hover { transform: translateY(-2px); }

        /* TABLE LOG (TETAP) */
        .log-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
        .log-table th { text-align: left; padding: 10px; background: #f8fafc; color: #64748b; font-weight: 700; border-radius: 6px; }
        .log-table td { padding: 10px; border-bottom: 1px solid #f1f5f9; color: #334155; }
        .badge { padding: 4px 10px; border-radius: 6px; font-size: 10px; font-weight: 700; text-transform: uppercase; }
        .bg-green { background: #dcfce7; color: #166534; }
        .bg-red { background: #fee2e2; color: #991b1b; }

        .btn-print { 
            display: block; width: 100%; margin-top: 30px; padding: 16px; 
            background: #1e293b; color: white; text-align: center; border-radius: 12px; 
            font-weight: 700; border: none; cursor: pointer; transition: 0.2s; font-size: 14px;
        }
        .btn-print:hover { background: #0f172a; transform: translateY(-2px); }

        /* Tanda Tangan */
        .signature-box { display: none; margin-top: 50px; padding: 0 20px; justify-content: space-between; }
        .sign-col { text-align: center; width: 35%; }
        .sign-title { font-weight: 600; margin-bottom: 60px; font-size: 12px; text-transform: uppercase; color: #64748b; }
        .sign-line { border-top: 1px solid #1e293b; font-weight: 700; padding-top: 5px; font-size: 13px; }

        /* PRINT SETTINGS */
        @media print {
            @page { margin: 0; size: auto; }
            body { background: white; -webkit-print-color-adjust: exact; margin: 0; padding: 0; }
            .no-print, .main-sidebar, .content-header, .navbar, .main-footer { display: none !important; }
            .content-wrapper { padding: 20px; margin: 0; }
            .slip-card { box-shadow: none; border: 1px solid #000; border-top: 1px solid #000; max-width: 100%; border-radius: 0; margin: 0; }
            .slip-header { border-bottom: 2px solid #000; background: none !important; }
            .slip-title, .slip-subtitle { color: #000 !important; }
            .btn-print { display: none; }
            .val-plus, .val-min, .total-val { color: #000 !important; }
            .total-box { border: 1px solid #000; background: none; }
            .signature-box { display: flex; }
        }
        
        /* Mobile */
        @media (max-width: 600px) {
            .filter-bar { flex-direction: column; }
            .date-input, .btn-filter { width: 100%; }
        }
    </style>
</head>
<body>
    <?php include '../../layout/sidebar.php'; ?>
    <div class="content-wrapper">
        <div class="filter-bar no-print">
            <form method="GET" style="display:flex; gap:10px; flex-wrap:wrap; width:100%; justify-content:center;">
                <input type="date" name="tgl_awal" value="<?= $tgl_awal ?>" class="date-input">
                <input type="date" name="tgl_akhir" value="<?= $tgl_akhir ?>" class="date-input">
                <button type="submit" class="btn-filter"><i class="fa fa-search"></i> Tampilkan Slip</button>
            </form>
        </div>

        <div class="slip-card">
            <div class="slip-header">
                <div style="font-weight: 800; font-size: 24px; letter-spacing: 2px; margin-bottom: 5px;">NORIC RACING</div>
                <div class="slip-title">SLIP GAJI KARYAWAN</div>
                <div class="slip-subtitle" style="margin-top:10px; font-weight:700; color:#1e293b;"><?= strtoupper($user_data['fullname']) ?></div>
                <div class="slip-subtitle"><?= $label_periode ?></div>
            </div>
            
            <div class="slip-body">
                <?php if ($is_anggota_borongan): ?>
                    <div style="text-align:center; padding:50px 20px; color:#64748b; background:#f8fafc; border-radius:12px; border:1px dashed #cbd5e1;">
                        <i class="fa fa-users fa-3x" style="margin-bottom:15px; color:#94a3b8;"></i>
                        <h4 style="margin:0 0 5px; color:#1e293b;">ANGGOTA TIM</h4>
                        <p style="margin:0; font-size:13px;">Slip gaji dan pembagian upah dikelola langsung oleh <b>Ketua Tim (Mandor)</b>.</p>
                    </div>
                <?php else: ?>
                    
                    <div class="section-header">PENERIMAAN (INCOME)</div>
                    <?php if ($user_data['status_karyawan'] == 'Tetap'): ?>
                        <div class="row-item">
                            <span class="row-label">Gaji Pokok (Hadir Full)</span>
                            <span class="row-val val-plus">Rp <?=number_format($gaji['gapok_total'])?></span>
                        </div>
                        <div class="row-item">
                            <span class="row-label">Uang Makan</span>
                            <span class="row-val val-plus">Rp <?=number_format($gaji['makan_hak'])?></span>
                        </div>
                        <div class="row-item">
                            <span class="row-label">Lembur (<?= floor($gaji['lembur_menit_total']/60) ?> Jam)</span>
                            <span class="row-val val-plus">Rp <?=number_format($gaji['lembur_total_rp'])?></span>
                        </div>
                    <?php else: ?>
                        <div class="row-item">
                            <span class="row-label">Hasil Borongan</span>
                            <span class="row-val val-plus">Rp <?=number_format($gaji['borongan_total'])?></span>
                        </div>
                        <?php if(!empty($gaji['detail_produksi'])): ?>
                            <div style="margin:5px 0 15px 15px; font-size:11px; color:#64748b; border-left:2px solid #e2e8f0; padding-left:10px;">
                                <?php foreach($gaji['detail_produksi'] as $p): ?>
                                    <div style="display:flex; justify-content:space-between; margin-bottom:2px;">
                                        <span><?= $p['jenis_pekerjaan'] ?> <b style="color:#1e293b;">(<?= $p['jumlah'] ?>)</b></span>
                                        <span><?= number_format($p['total_upah']) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="section-header">POTONGAN (DEDUCTION)</div>
                    
                    <?php if($gaji['um_diambil'] > 0): ?>
                        <div class="row-item">
                            <span class="row-label">Ambilan Uang Makan</span>
                            <span class="row-val val-min">Rp <?=number_format($gaji['um_diambil'])?></span>
                        </div>
                    <?php endif; ?>
                    
                    <?php if($gaji['pot_um_anggota'] > 0): ?>
                        <div class="row-item">
                            <span class="row-label">Uang Makan Anggota (Mandor)</span>
                            <span class="row-val val-min">Rp <?=number_format($gaji['pot_um_anggota'])?></span>
                        </div>
                        <?php if(!empty($gaji['detail_um_anggota'])): ?>
                            <div style="margin:5px 0 15px 15px; font-size:11px; color:#64748b; border-left:2px solid #ef4444; padding-left:10px;">
                                <?php foreach($gaji['detail_um_anggota'] as $da): ?>
                                    <div style="display:flex; justify-content:space-between; margin-bottom:2px;">
                                        <span>- <?= $da['fullname'] ?> (<?= date('d/m', strtotime($da['tanggal'])) ?>)</span>
                                        <span><?= number_format($da['nominal']) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if($gaji['kasbon_total'] > 0): ?>
                        <div class="row-item">
                            <span class="row-label">Cicilan Kasbon</span>
                            <span class="row-val val-min">Rp <?=number_format($gaji['kasbon_total'])?></span>
                        </div>
                    <?php endif; ?>

                    <?php if($gaji['um_diambil'] == 0 && $gaji['kasbon_total'] == 0 && $gaji['pot_um_anggota'] == 0): ?>
                        <div class="row-item" style="color:#94a3b8; font-style:italic;">
                            <span class="row-label">- Tidak ada potongan -</span>
                            <span class="row-val">0</span>
                        </div>
                    <?php endif; ?>

                    <div class="total-box">
                        <span class="total-label">TAKE HOME PAY</span>
                        <span class="total-val">Rp <?=number_format($gaji['thp'])?></span>
                    </div>

                    <?php if ($user_data['status_karyawan'] == 'Tetap'): ?>
                        <div class="section-header no-print" style="margin-top:25px;">RINGKASAN KEHADIRAN</div>
                        <div class="no-print" style="max-height: 200px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:10px;">
                            <table class="log-table">
                                <thead><tr><th>Tanggal</th><th>Status</th><th>Keterangan</th></tr></thead>
                                <tbody>
                                    <?php foreach($gaji['detail_log'] as $l): ?>
                                        <tr>
                                            <td style="font-weight:600;"><?= date('d/m', strtotime($l['tgl'])) ?></td>
                                            <td><span class="badge <?= ($l['status']=='Hadir' || $l['status']=='Full Day' || $l['status']=='Lembur' ?'bg-green':'bg-red') ?>"><?= $l['status'] ?></span></td>
                                            <td><?= $l['ket'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <div class="signature-box">
                        <div class="sign-col">
                            <div class="sign-title">Penerima</div>
                            <div class="sign-line"><?= $user_data['fullname'] ?></div>
                        </div>
                        <div class="sign-col">
                            <div class="sign-title">Admin Keuangan</div>
                            <div class="sign-line">...........................</div>
                        </div>
                    </div>

                    <button onclick="window.print()" class="btn-print no-print">
                        <i class="fa fa-print"></i> CETAK SLIP GAJI
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>