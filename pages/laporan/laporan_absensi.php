<?php 
require_once '../../config/database.php';
// Set Timezone agar sinkron dengan data mesin
date_default_timezone_set('Asia/Jakarta');
cek_login(); 

if ($_SESSION['role'] !== 'admin') {
    header("Location: ../dashboard.php");
    exit;
}

// --- 1. CONFIG & SETTINGS ---
$q_set = mysqli_query($conn, "SELECT * FROM settings_jam_kerja WHERE id=1");
$aturan = mysqli_fetch_assoc($q_set);

if (!$aturan) {
    echo "<script>alert('Harap isi pengaturan jam kerja dahulu!'); window.location='../dashboard.php';</script>";
    exit;
}

// Parameter Waktu & Target
$JAM_MASUK      = $aturan['jam_masuk'];            
$JAM_IST_OUT    = $aturan['jam_istirahat_keluar']; 
$JAM_IST_IN     = $aturan['jam_istirahat_masuk'];  
$JAM_PULANG     = $aturan['jam_pulang'];           

$TARGET_FULL    = (int)$aturan['target_menit_full']; 
$TARGET_HALF    = (int)$aturan['target_menit_half']; 
$MIN_MAKAN      = (int)$aturan['min_menit_makan'];
$TOL_TELAT      = (int)$aturan['toleransi_telat'];
$LEM_MIN        = (int)$aturan['lembur_min'];
$LEM_MAX        = (int)$aturan['lembur_max'];
$LEM_POT        = (int)$aturan['lembur_pengurang'];

// HITUNG RANGE SCAN (MIDPOINT LOGIC)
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


// --- 2. FILTER PERIODE (DEFAULT: MINGGU INI) ---
// Menggunakan 'monday this week' dan 'sunday this week' agar otomatis mengikuti minggu berjalan
$default_awal  = date('Y-m-d', strtotime('monday this week'));
$default_akhir = date('Y-m-d', strtotime('sunday this week'));

$tgl_awal  = isset($_GET['tgl_awal']) ? $_GET['tgl_awal'] : $default_awal;
$tgl_akhir = isset($_GET['tgl_akhir']) ? $_GET['tgl_akhir'] : $default_akhir;
$filter_id = isset($_GET['user_id']) ? $_GET['user_id'] : '';

$period_obj = new DatePeriod(new DateTime($tgl_awal), new DateInterval('P1D'), new DateTime($tgl_akhir . ' +1 day'));

// --- 3. PRE-FETCH DATA ---
$sql_user = "SELECT id, fullname, pin FROM users WHERE role IN ('user', 'kepala_toko', 'kepala_bengkel')";
if(!empty($filter_id)) { $sql_user .= " AND id='$filter_id'"; }
$sql_user .= " ORDER BY fullname ASC";
$q_users = mysqli_query($conn, $sql_user);
$list_users = []; while($r = mysqli_fetch_assoc($q_users)) $list_users[] = $r;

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
$report_data = [];
$stats = ['hadir' => 0, 'telat' => 0, 'plg_awal' => 0, 'lembur' => 0];

foreach($period_obj as $dt) {
    $curr_date = $dt->format('Y-m-d');
    $is_libur  = ($dt->format('N') == 7); 
    
    foreach($list_users as $u) {
        $pin = $u['pin'];
        $d = [
            'tanggal' => $curr_date, 
            'nama' => $u['fullname'], 
            'pin' => $pin,
            'in' => null, 'ist_out' => null, 'ist_in' => null, 'out' => null,
            'telat' => 0, 'plg_awal' => 0, 'durasi' => 0, 'lembur' => 0,
            'status' => $is_libur ? 'Libur' : 'Alpha',
            'badge' => $is_libur ? 'badge-libur' : 'badge-alpha',
            'is_shift_siang' => false,
            'potongan_ist' => 0,
            'is_maghrib' => false, 
            'ket' => [] 
        ];

        if(isset($absen_map[$pin][$curr_date])) {
            $scans = $absen_map[$pin][$curr_date];
            
            // DETEKSI SCAN
            foreach($scans as $jam) {
                if ($jam >= $r_masuk_start && $jam <= $r_masuk_end) { if(!$d['in']) $d['in'] = $jam; }
                elseif ($jam >= $r_ist_out_start && $jam <= $r_ist_out_end) { $d['ist_out'] = $jam; }
                elseif ($jam >= $r_ist_in_start && $jam <= $r_ist_in_end) { 
                    if(!$d['in']) { $d['in'] = $jam; $d['is_shift_siang'] = true; } else { $d['ist_in'] = $jam; }
                }
                elseif (($jam >= $r_plg_start && $jam <= $r_plg_end) || ($jam >= "00:00:00" && $jam <= "07:00:00")) { $d['out'] = $jam; }
                elseif ($jam > $r_plg_end) { $d['out'] = $jam; }
            }

            // HALF DAY LOGIC
            if ($d['in'] && empty($d['out'])) {
                $potential_out = $d['ist_in'] ? $d['ist_in'] : $d['ist_out'];
                if ($potential_out) {
                     $t_in = strtotime("$curr_date ".$d['in']); $t_pot = strtotime("$curr_date ".$potential_out);
                     if (floor(($t_pot - $t_in) / 60) >= $TARGET_HALF) {
                         $d['out'] = $potential_out;
                         if($d['ist_in'] == $potential_out) $d['ist_in'] = null;
                         if($d['ist_out'] == $potential_out) $d['ist_out'] = null;
                         $d['ket'][] = "Half Day"; 
                     }
                }
            }

            // CALCULATE
            if($d['in']) {
                $d['status'] = 'HADIR'; $d['badge'] = 'badge-full';
                $stats['hadir']++;

                $ts_in = strtotime("$curr_date ".$d['in']);
                $jam_target = $d['is_shift_siang'] ? $JAM_IST_IN : $JAM_MASUK;
                $ts_target = strtotime("$curr_date $jam_target");
                
                if($ts_in > ($ts_target + ($TOL_TELAT * 60))) {
                    $d['telat'] = floor(($ts_in - $ts_target) / 60);
                    $stats['telat']++;
                }

                if ($d['out']) {
                    $ts_out = strtotime("$curr_date ".$d['out']);
                    if($ts_out < $ts_in) $ts_out += 86400;

                    if (!$d['is_shift_siang'] && !in_array("Half Day", $d['ket'])) {
                        $ts_target_plg = strtotime("$curr_date $JAM_PULANG");
                        if ($ts_out < $ts_target_plg) {
                            $selisih = floor(($ts_target_plg - $ts_out) / 60);
                            if ($selisih > $TOL_PLG_AWAL) {
                                $d['plg_awal'] = $selisih;
                                $stats['plg_awal']++;
                            }
                        }
                    }

                    $dur_kotor = floor(($ts_out - $ts_in)/60);
                    $potongan = 0;
                    if (!$d['is_shift_siang']) {
                        $ts_ist_out_real = strtotime("$curr_date $JAM_IST_OUT");
                        $ts_ist_in_real  = strtotime("$curr_date $JAM_IST_IN");
                        if ($ts_in < $ts_ist_out_real && $ts_out > $ts_ist_in_real && !in_array("Half Day", $d['ket'])) {
                            $potongan = 60; 
                            if(!$d['ist_out'] && !$d['ist_in']) $d['ket'][] = "Auto Pot.";
                        }
                    }
                    $d['potongan_ist'] = $potongan;
                    $d['durasi'] = max(0, $dur_kotor - $potongan);

                    if ($d['durasi'] > $TARGET_FULL) {
                        $raw_lembur = $d['durasi'] - $TARGET_FULL;
                        if ($ts_out > strtotime("$curr_date 18:00:00")) {
                            $raw_lembur -= $LEM_POT; 
                            $d['is_maghrib'] = true;
                        }
                        if ($raw_lembur >= $LEM_MIN) {
                            $d['lembur'] = min($raw_lembur, $LEM_MAX);
                            $stats['lembur'] += $d['lembur'];
                        }
                    }
                    
                    if ($d['durasi'] < $TARGET_HALF) $d['badge'] = 'badge-low';
                    elseif ($d['durasi'] < $TARGET_FULL) $d['badge'] = 'badge-half';
                    
                } else {
                    $d['badge'] = 'badge-low';
                    $d['ket'][] = "Lupa Pulang";
                }
            }
        }
        $report_data[] = $d;
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <?php include '../../layout/header.php'; ?>
    <link href="https://fonts.googleapis.com/css2?family=Roboto+Mono:wght@500&family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        :root { --blue: #2563eb; --red: #dc2626; --green: #16a34a; --orange: #ca8a04; }
        body { background: #f8fafc; font-family: 'Inter', sans-serif; color: #334155; }
        .wrapper { padding: 25px; max-width: 100%; margin: 0 auto; }
        
        /* HEADER RESPONSIVE */
        .page-header { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 20px; flex-wrap: wrap; gap: 15px; }
        .page-title { font-size: 24px; font-weight: 800; color: #0f172a; margin: 0; }
        .page-subtitle { color: #64748b; font-size: 14px; margin-top: 5px; }
        .btn-print { background: #fff; color: #333; border: 1px solid #ccc; padding: 10px 20px; border-radius: 8px; font-weight: 600; cursor: pointer; transition: 0.2s; white-space: nowrap; }
        .btn-print:hover { background: #f1f5f9; }

        /* FILTER RESPONSIVE */
        .filter-box { 
            background: white; padding: 15px; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); 
            display: flex; gap: 10px; margin-bottom: 25px; border: 1px solid #e2e8f0; align-items: center; flex-wrap: wrap;
        }
        .form-input { padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; font-weight: 600; color: #334155; height: 42px; }
        .btn-filter { background: #0f172a; color: white; padding: 0 25px; border-radius: 8px; font-weight: 600; font-size: 14px; border: none; cursor: pointer; height: 42px; transition: 0.2s; }
        .btn-filter:hover { background: #1e293b; }

        /* STATS GRID */
        .stats-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card { background: white; padding: 15px; border-radius: 12px; border: 1px solid #e2e8f0; border-left: 4px solid #cbd5e1; }
        .stat-label { font-size: 10px; text-transform: uppercase; font-weight: 700; color: #64748b; letter-spacing: 0.5px; }
        .stat-val { font-size: 24px; font-weight: 800; color: #0f172a; margin-top: 5px; }
        .bc-blue { border-left-color: var(--blue); } .c-blue { color: var(--blue); }
        .bc-red { border-left-color: var(--red); } .c-red { color: var(--red); }
        .bc-org { border-left-color: var(--orange); } .c-org { color: var(--orange); }
        .bc-grn { border-left-color: var(--green); } .c-grn { color: var(--green); }

        /* TABLE & WRAPPER */
        .card-table { background: white; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.02); }
        
        .table-responsive { 
            width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; 
        }
        
        .table-data { width: 100%; border-collapse: collapse; min-width: 800px; /* Force scroll on small screens */ }
        
        .table-data th { 
            background: #f8fafc; padding: 12px 10px; font-size: 11px; font-weight: 700; 
            text-transform: uppercase; color: #475569; border-bottom: 1px solid #e2e8f0; 
            text-align: center; white-space: nowrap; position: sticky; top: 0;
        }
        .table-data td { padding: 12px 10px; border-bottom: 1px solid #f1f5f9; font-size: 13px; text-align: center; vertical-align: middle; white-space: nowrap; }
        .table-data tr:last-child td { border-bottom: none; }
        .text-left { text-align: left !important; }
        
        /* COMPONENTS */
        .mono { font-family: 'Roboto Mono', monospace; font-weight: 500; font-size: 12px; }
        .badge { padding: 4px 10px; border-radius: 50px; font-size: 10px; font-weight: 700; display: inline-block; white-space: nowrap; }
        .badge-full { background: #dcfce7; color: #15803d; }
        .badge-half { background: #fef9c3; color: #a16207; }
        .badge-low { background: #fee2e2; color: #b91c1c; }
        .badge-alpha { background: #f1f5f9; color: #94a3b8; }
        .badge-libur { background: #f8fafc; color: #cbd5e1; border: 1px dashed #cbd5e1; }
        
        .tag-shift { font-size: 9px; background: #dbeafe; color: #1e40af; padding: 2px 6px; border-radius: 4px; font-weight: 700; margin-left: 5px; }
        .tag-warn { font-size: 9px; color: #dc2626; font-weight: 700; display: block; margin-top: 2px; }
        .txt-red { color: #dc2626; font-weight: 700; }
        .txt-blue { color: #2563eb; font-weight: 700; }
        
        /* MOBILE TWEAKS */
        @media (max-width: 768px) {
            .content-wrapper { padding: 15px; }
            .page-header { flex-direction: column; align-items: flex-start; }
            .page-header > div, .page-header button { width: 100%; }
            
            .filter-box { flex-direction: column; align-items: stretch; }
            .form-input { width: 100%; }
            .btn-filter { width: 100%; }
            
            .stat-val { font-size: 20px; }
        }

        @media print {
            .no-print { display: none; }
            .wrapper { padding: 0; }
            .card-table { border: none; box-shadow: none; }
            .table-data th, .table-data td { border: 1px solid #000; padding: 5px; }
            .table-responsive { overflow: visible; }
        }
    </style>
</head>
<body>
    <?php include '../../layout/sidebar.php'; ?>
    <div class="content-wrapper">
        <div class="wrapper">
            
            <div class="page-header no-print">
                <div>
                    <h1 class="page-title">Laporan Absensi</h1>
                    <p class="page-subtitle">Periode: <?= date('d M Y', strtotime($tgl_awal)) ?> s/d <?= date('d M Y', strtotime($tgl_akhir)) ?></p>
                </div>
                <button onclick="window.print()" class="btn-print">
                    <i class="fa fa-print"></i> Cetak / PDF
                </button>
            </div>

            <div class="filter-box no-print">
                <form method="GET" style="display:flex; gap:10px; width:100%; flex-wrap:wrap; align-items:center;">
                    <div style="flex:1; min-width: 140px;">
                        <input type="date" name="tgl_awal" value="<?= $tgl_awal ?>" class="form-input" style="width:100%">
                    </div>
                    <div style="flex:1; min-width: 140px;">
                        <input type="date" name="tgl_akhir" value="<?= $tgl_akhir ?>" class="form-input" style="width:100%">
                    </div>
                    <div style="flex:2; min-width: 200px;">
                        <select name="user_id" class="form-input" style="width:100%">
                            <option value="">-- Semua Karyawan --</option>
                            <?php foreach($list_users as $u): ?>
                                <option value="<?= $u['id'] ?>" <?= ($filter_id==$u['id'])?'selected':'' ?>><?= $u['fullname'] ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn-filter" style="flex:0 0 auto; min-width:100px;">Tampilkan</button>
                </form>
            </div>

            <div class="stats-row no-print">
                <div class="stat-card bc-blue">
                    <div class="stat-label c-blue">Kehadiran</div>
                    <div class="stat-val"><?= $stats['hadir'] ?></div>
                </div>
                <div class="stat-card bc-red">
                    <div class="stat-label c-red">Terlambat</div>
                    <div class="stat-val"><?= $stats['telat'] ?></div>
                </div>
                <div class="stat-card bc-org">
                    <div class="stat-label c-org">Pulang Awal</div>
                    <div class="stat-val"><?= $stats['plg_awal'] ?></div>
                </div>
                <div class="stat-card bc-grn">
                    <div class="stat-label c-grn">Lembur (Menit)</div>
                    <div class="stat-val"><?= number_format($stats['lembur']) ?></div>
                </div>
            </div>

            <div class="card-table">
                <div class="table-responsive">
                    <table class="table-data">
                        <thead>
                            <tr>
                                <th width="80">Tanggal</th>
                                <th class="text-left">Nama Karyawan</th>
                                <th>Masuk</th>
                                <th>Ist.Keluar</th>
                                <th>Ist.Masuk</th>
                                <th>Pulang</th>
                                <th>Telat</th>
                                <th>Durasi</th>
                                <th>Lembur</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($report_data as $r): ?>
                            <tr>
                                <td class="mono"><?= date('d/m', strtotime($r['tanggal'])) ?></td>
                                <td class="text-left">
                                    <span style="font-weight:600; font-size:13px;"><?= $r['nama'] ?></span>
                                    <div style="font-size:10px; color:#94a3b8;">PIN: <?= $r['pin'] ?></div>
                                </td>
                                <td class="mono">
                                    <?= $r['in'] ? date('H:i', strtotime($r['in'])) : '-' ?>
                                    <?= $r['is_shift_siang'] ? '<span class="tag-shift">SIANG</span>' : '' ?>
                                </td>
                                <td class="mono" style="color:#64748b;"><?= $r['ist_out'] ? date('H:i', strtotime($r['ist_out'])) : '-' ?></td>
                                <td class="mono" style="color:#64748b;"><?= $r['ist_in'] ? date('H:i', strtotime($r['ist_in'])) : '-' ?></td>
                                <td class="mono" style="font-weight:700;">
                                    <?= $r['out'] ? date('H:i', strtotime($r['out'])) : '-' ?>
                                </td>
                                <td>
                                    <?= $r['telat'] > 0 ? '<span class="txt-red">'.$r['telat'].'m</span>' : '-' ?>
                                </td>
                                <td>
                                    <?php if($r['durasi'] > 0): 
                                        $jam = floor($r['durasi']/60); $mnt = $r['durasi']%60;
                                        echo "<b>{$jam}</b>j <b>{$mnt}</b>m";
                                    else: echo "-"; endif; ?>
                                </td>
                                <td>
                                    <?php 
                                    if($r['lembur'] > 0) {
                                        $lj = floor($r['lembur']/60); 
                                        $lm = $r['lembur']%60;
                                        echo "<span class='txt-blue'>+{$lj}j {$lm}m</span>";
                                        if($r['is_maghrib']) {
                                            echo "<span class='tag-warn' style='color:#f59e0b;'>Pot. Maghrib</span>";
                                        }
                                    } else {
                                        echo "-";
                                    }
                                    ?>
                                </td>
                                <td>
                                    <span class="badge <?= $r['badge'] ?>"><?= $r['status'] ?></span>
                                    <?php foreach($r['ket'] as $k) echo "<span class='tag-warn'>$k</span>"; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            
                            <?php if(empty($report_data)): ?>
                            <tr><td colspan="10" style="padding:30px; color:#94a3b8;">Tidak ada data absensi untuk periode ini.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
    <?php include '../../layout/footer.php'; ?>
</body>
</html>