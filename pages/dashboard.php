<?php 
// UBAH DARI INI:
ini_set('display_errors', 0); 
error_reporting(E_ALL);

// MENJADI INI (Hanya untuk sementara saat mencari error):
ini_set('display_errors', 1); 
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// --- 2. KONEKSI & SESSION ---
require_once '../config/database.php';
date_default_timezone_set('Asia/Jakarta');
session_start();

if (!isset($_SESSION['status']) || $_SESSION['status'] != "login") {
    header("location:../../index.php?pesan=belum_login");
    exit;
}

$my_id    = $_SESSION['user_id'];
$role     = $_SESSION['role'] ?? 'user';
$fullname = isset($_SESSION['fullname']) ? explode(' ', $_SESSION['fullname'])[0] : 'User';

// --- 3. HELPER FUNCTIONS ---
function get_safe_single_val($conn, $query) {
    $result = mysqli_query($conn, $query);
    if ($result && mysqli_num_rows($result) > 0) {
        $row = mysqli_fetch_assoc($result);
        return $row['val'] ?? 0;
    }
    return 0;
}

// Fungsi Ambil Foto User (Default Inisial jika kosong)
function get_user_photo($url, $name) {
    if (!empty($url)) {
        return htmlspecialchars($url);
    }
    return "https://ui-avatars.com/api/?name=".urlencode($name)."&background=e0e7ff&color=4f46e5&bold=true&size=128";
}

// --- 4. CONFIG JAM KERJA & LOGIKA HITUNG ---
$q_set = mysqli_query($conn, "SELECT * FROM settings_jam_kerja WHERE id=1");
$aturan = ($q_set && mysqli_num_rows($q_set) > 0) ? mysqli_fetch_assoc($q_set) : [];

$jam_masuk = $aturan['jam_masuk'] ?? "08:00";
$target_full = $aturan['target_menit_full'] ?? 420;
$toleransi = $aturan['toleransi_telat'] ?? 5;

// Range Scan Absen
$range_masuk_start    = $aturan['range_masuk_start'] ?? "04:00:00";
$range_masuk_end      = $aturan['range_masuk_end'] ?? "10:30:00";
$range_pulang_start   = $aturan['range_pulang_start'] ?? "14:00:01";
$range_pulang_end     = $aturan['range_pulang_end'] ?? "23:59:59";

// Jam Istirahat (Untuk kalkulasi Net Duration)
$jam_ist_out = $aturan['jam_istirahat_keluar'] ?? "12:00";
$jam_ist_in  = $aturan['jam_istirahat_masuk'] ?? "13:00";

// Default JS Variables
$js_jam_masuk = 0;
$js_status_kerja = "belum"; 
$js_break_start_ts = 0; 
$js_break_end_ts   = 0;

// --- AMBIL DATA USER UTAMA ---
$q_user_info = mysqli_query($conn, "SELECT pin FROM users WHERE id='$my_id'");
$d_user_info = mysqli_fetch_assoc($q_user_info);
$user_pin    = $d_user_info['pin'] ?? '';

// Default Foto Header
$header_photo = get_user_photo("", $fullname);

// Cari Foto Terbaru di Absensi untuk Header
if (!empty($user_pin)) {
    $q_photo = mysqli_query($conn, "SELECT photo_url FROM absensi WHERE pin='$user_pin' AND photo_url IS NOT NULL AND photo_url != '' ORDER BY scan_date DESC LIMIT 1");
    if ($q_photo && mysqli_num_rows($q_photo) > 0) {
        $d_photo = mysqli_fetch_assoc($q_photo);
        $header_photo = $d_photo['photo_url'];
    }
}

// ============================================================
// LOGIKA 1: ADMIN (KPI STATISTIK)
// ============================================================
if ($role == 'admin') {
    $today = date('Y-m-d');
    $cnt_hadir = get_safe_single_val($conn, "SELECT COUNT(DISTINCT pin) as val FROM absensi WHERE DATE(scan_date) = '$today'");
    $cnt_pending = get_safe_single_val($conn, "SELECT COUNT(*) as val FROM orderan WHERE status='Pending'");
    $cnt_proses = get_safe_single_val($conn, "SELECT COUNT(*) as val FROM orderan WHERE status='Proses'");
    $prod_today = get_safe_single_val($conn, "SELECT SUM(jumlah) as val FROM produksi_borongan WHERE tanggal='$today'");

    $kpi_list = [
        ['val' => $cnt_hadir, 'label' => 'Hadir Hari Ini', 'icon' => 'fa-users', 'color' => 'blue'],
        ['val' => $cnt_pending, 'label' => 'Order Pending', 'icon' => 'fa-clock', 'color' => 'orange'],
        ['val' => $cnt_proses, 'label' => 'Order Proses', 'icon' => 'fa-spinner', 'color' => 'teal'],
        ['val' => number_format($prod_today), 'label' => 'Output Produksi', 'icon' => 'fa-box-open', 'color' => 'green']
    ];

    // Query List Absen (Join User + Absen)
    $q_list_query = "SELECT a.*, u.fullname FROM absensi a LEFT JOIN users u ON a.pin = u.pin WHERE DATE(a.scan_date) = CURDATE() ORDER BY a.scan_date DESC LIMIT 8";
} 
// ============================================================
// LOGIKA 2: USER (STATUS & INFO) - DENGAN NET DURATION
// ============================================================
else {
    $today = date('Y-m-d');
    $q_absen = mysqli_query($conn, "SELECT scan_date, photo_url FROM absensi WHERE pin='$user_pin' AND DATE(scan_date)='$today' ORDER BY scan_date ASC");
    
    $jam_in_db = null; $jam_out_db = null;
    $photo_in  = null; $photo_out  = null;

    if ($q_absen) {
        while ($r = mysqli_fetch_assoc($q_absen)) {
            $j = date('H:i:s', strtotime($r['scan_date']));
            
            // Logika Masuk
            if (!$jam_in_db && $j >= $range_masuk_start && $j <= $range_masuk_end) { 
                $jam_in_db = $r['scan_date'];
                if(!empty($r['photo_url'])) $photo_in = $r['photo_url']; 
            }
            
            // Logika Pulang
            if ($j >= $range_pulang_start && $j <= $range_pulang_end) { 
                $jam_out_db = $r['scan_date']; 
                if(!empty($r['photo_url'])) $photo_out = $r['photo_url'];
            }
        }
    }

    $durasi_display = "Belum Absen Masuk";
    
    if ($jam_in_db) {
        $ts_in = strtotime($jam_in_db);
        $js_jam_masuk = $ts_in * 1000; // Untuk JS

        // Hitung Timestamp Istirahat Hari Ini
        $ts_break_start = strtotime(date('Y-m-d', $ts_in) . ' ' . $jam_ist_out);
        $ts_break_end   = strtotime(date('Y-m-d', $ts_in) . ' ' . $jam_ist_in);
        
        // Kirim ke JS untuk kalkulasi realtime
        $js_break_start_ts = $ts_break_start * 1000;
        $js_break_end_ts   = $ts_break_end * 1000;

        // Tentukan Waktu Akhir untuk Perhitungan PHP (Sekarang atau Jam Pulang)
        $ts_end = $jam_out_db ? strtotime($jam_out_db) : time();
        
        // HITUNG DURASI BERSIH (NET)
        $total_seconds = $ts_end - $ts_in;
        
        // Jika jam kerja melewati jam istirahat, potong durasi istirahat
        if ($ts_in < $ts_break_start && $ts_end > $ts_break_end) {
            $break_duration = $ts_break_end - $ts_break_start;
            $total_seconds -= $break_duration;
        } 
        // Jika sedang istirahat (hanya untuk tampilan realtime PHP)
        elseif ($ts_in < $ts_break_start && $ts_end >= $ts_break_start && $ts_end <= $ts_break_end) {
            $total_seconds = $ts_break_start - $ts_in; // Freeze di jam mulai istirahat
        }

        // Hindari minus
        $total_seconds = max(0, $total_seconds);

        $h = floor($total_seconds / 3600);
        $m = floor(($total_seconds % 3600) / 60);
        $durasi_display = sprintf("%02d Jam %02d Menit", $h, $m);

        if ($jam_out_db) {
            $js_status_kerja = "selesai";
        } else {
            $js_status_kerja = "kerja";
        }
    }
    
    // Fallback Foto jika kosong (pake default)
    if(empty($photo_in)) $photo_in = get_user_photo("", $fullname);
    if(empty($photo_out)) $photo_out = get_user_photo("", $fullname);
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <?php include '../layout/header.php'; ?>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root {
            --primary: #4f46e5; 
            --dark: #0f172a;
            --light: #f8fafc;
            --gray-border: #e2e8f0;
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);
        }
        body { background-color: var(--light); font-family: 'Plus Jakarta Sans', sans-serif; color: #334155; }
        .content-wrapper { padding: 30px 20px; }
        
        /* Welcome Banner */
        .welcome-card {
            background: linear-gradient(135deg, #4f46e5 0%, #3730a3 100%);
            border-radius: 24px; padding: 30px 40px; color: #fff; margin-bottom: 30px;
            display: flex; justify-content: space-between; align-items: center;
            box-shadow: 0 10px 30px -5px rgba(79, 70, 229, 0.4); position: relative; overflow: hidden;
        }
        .welcome-card::before {
            content: ''; position: absolute; top: -60px; left: -60px;
            width: 250px; height: 250px; background: radial-gradient(circle, rgba(255,255,255,0.15) 0%, rgba(255,255,255,0) 70%);
            border-radius: 50%; z-index: 0;
        }
        .welcome-profile-group { display: flex; align-items: center; gap: 20px; position: relative; z-index: 2; flex: 1; }
        .profile-frame {
            width: 75px; height: 75px; border-radius: 50%; padding: 3px;
            background: rgba(255, 255, 255, 0.3); backdrop-filter: blur(4px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.2); flex-shrink: 0;
        }
        .profile-img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; border: 2px solid #fff; background-color: #fff; }
        .welcome-text h1 { margin: 0; font-size: 26px; font-weight: 800; letter-spacing: -0.5px; text-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .welcome-text p { margin: 4px 0 0; opacity: 0.9; font-size: 14px; font-weight: 500; }
        .dashboard-logo-container { flex: 0 0 auto; margin: 0 40px; display: flex; justify-content: center; align-items: center; z-index: 2; }
        .dashboard-logo { height: 65px; width: auto; filter: drop-shadow(0 4px 6px rgba(0,0,0,0.3)); transition: transform 0.3s ease; }
        .dashboard-logo:hover { transform: scale(1.1) rotate(2deg); }
        .clock-container { text-align: right; position: relative; z-index: 2; flex: 1; }
        .live-clock { font-family: 'JetBrains Mono', monospace; font-size: 36px; font-weight: 700; letter-spacing: -1.5px; text-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .live-date { font-size: 13px; font-weight: 600; opacity: 0.8; margin-top: 2px; text-transform: uppercase; letter-spacing: 1px; }

        /* KPI Grid */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 20px; margin-bottom: 30px; }
        .stat-card {
            background: #fff; border-radius: 16px; padding: 25px; border: 1px solid var(--gray-border);
            display: flex; align-items: center; gap: 20px; transition: transform 0.2s, box-shadow 0.2s; box-shadow: var(--card-shadow);
        }
        .stat-card:hover { transform: translateY(-3px); box-shadow: 0 10px 20px -5px rgba(0,0,0,0.05); }
        .icon-box { width: 55px; height: 55px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0; }
        .bg-blue { background: #eff6ff; color: #2563eb; }
        .bg-green { background: #f0fdf4; color: #16a34a; }
        .bg-orange { background: #fff7ed; color: #ea580c; }
        .bg-teal { background: #ecfeff; color: #06b6d4; }
        .stat-val { font-size: 26px; font-weight: 800; color: var(--dark); line-height: 1.1; margin-bottom: 2px; }
        .stat-label { font-size: 12px; font-weight: 600; text-transform: uppercase; color: #64748b; letter-spacing: 0.5px; }

        /* Info Grid */
        .info-grid { display: grid; grid-template-columns: 2fr 1fr; gap: 25px; }
        .info-card { background: #fff; border-radius: 16px; border: 1px solid var(--gray-border); overflow: hidden; height: 100%; box-shadow: var(--card-shadow); }
        .card-header { padding: 20px 25px; border-bottom: 1px solid var(--gray-border); background: #fff; display: flex; align-items: center; gap: 12px; }
        .card-header h3 { margin: 0; font-size: 16px; font-weight: 700; color: var(--dark); }
        .card-body { padding: 25px; }

        /* Rules */
        .rule-item { display: flex; align-items: flex-start; gap: 15px; margin-bottom: 20px; }
        .rule-item:last-child { margin-bottom: 0; }
        .rule-icon { width: 40px; height: 40px; border-radius: 12px; background: #f1f5f9; color: #475569; display: flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0; }
        .rule-content h4 { margin: 0 0 4px; font-size: 14px; font-weight: 700; color: var(--dark); }
        .rule-content p { margin: 0; font-size: 13px; color: #64748b; line-height: 1.5; }

        /* Live Status */
        .status-box { text-align: center; padding: 15px 0; }
        .timer-display {
            font-family: 'JetBrains Mono', monospace; font-size: 32px; font-weight: 700;
            color: var(--primary); margin: 15px 0; background: #eef2ff; padding: 10px; border-radius: 12px;
            border: 1px dashed #c7d2fe;
        }
        .status-badge { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border-radius: 30px; font-size: 12px; font-weight: 700; text-transform: uppercase; }
        .badge-working { background: #dbeafe; color: #1e40af; }
        .badge-idle { background: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; }
        
        /* Avatar Small (Table & Info) */
        .avatar-sm {
            width: 35px; height: 35px; border-radius: 50%; object-fit: cover;
            border: 1px solid #e2e8f0; margin-right: 10px;
        }
        .photo-preview {
            width: 50px; height: 50px; border-radius: 8px; object-fit: cover;
            border: 2px solid #e2e8f0; cursor: pointer; transition: transform 0.2s;
        }
        .photo-preview:hover { transform: scale(2.5); z-index: 10; position: relative; border-color: #fff; box-shadow: 0 10px 20px rgba(0,0,0,0.3); }

        /* Mobile */
        @media (max-width: 768px) {
            .welcome-card { flex-direction: column; text-align: center; gap: 20px; padding: 30px 20px; }
            .welcome-profile-group { flex-direction: column; gap: 10px; }
            .dashboard-logo-container { margin: 5px 0; order: -1; }
            .dashboard-logo { height: 60px; }
            .clock-container { text-align: center; }
            .info-grid { grid-template-columns: 1fr; }
            .welcome-card::before { width: 150px; height: 150px; top: -30px; right: -30px; }
        }
    </style>
</head>
<body>
    <?php include '../layout/sidebar.php'; ?>
    
    <div class="content-wrapper">
        <div class="welcome-card">
            <div class="welcome-profile-group">
                <div class="profile-frame">
                    <img src="<?php echo $header_photo; ?>" alt="Profile" class="profile-img">
                </div>
                <div class="welcome-text">
                    <h1>Halo, <?=$fullname?>!</h1>
                    <p>Selamat datang di Dashboard Sistem Manajemen.</p>
                </div>
            </div>
            <div class="dashboard-logo-container">
                <img src="../../assets/image/logo-noric.png" alt="NORIC Racing" class="dashboard-logo">
            </div>
            <div class="clock-container">
                <div class="live-clock" id="rt-clock">00:00:00</div>
                <div class="live-date" id="rt-date">...</div>
            </div>
        </div>

        <?php if($role == 'admin'): ?>
            <div class="stats-grid">
                <?php foreach($kpi_list as $k): ?>
                <div class="stat-card">
                    <div class="icon-box bg-<?=$k['color']?>"><i class="fa <?=$k['icon']?>"></i></div>
                    <div>
                        <div class="stat-val"><?=$k['val']?></div>
                        <div class="stat-label"><?=$k['label']?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="info-card">
                <div class="card-header"><i class="fa fa-list-check text-primary"></i> <h3>Aktivitas Absensi Terbaru</h3></div>
                <div class="card-body p-0">
                    <div style="overflow-x:auto;">
                        <table class="table" style="width:100%; border-collapse:collapse; margin:0;">
                            <thead style="background:#f8fafc; border-bottom:1px solid #e2e8f0;">
                                <tr>
                                    <th style="padding:15px 25px; font-size:12px; color:#64748b; text-transform:uppercase;">Karyawan</th>
                                    <th style="padding:15px 25px; font-size:12px; color:#64748b; text-transform:uppercase;">Waktu</th>
                                    <th style="padding:15px 25px; font-size:12px; color:#64748b; text-transform:uppercase;">Status</th>
                                    <th style="padding:15px 25px; font-size:12px; color:#64748b; text-transform:uppercase;">Foto</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $res = mysqli_query($conn, $q_list_query);
                                if(mysqli_num_rows($res) > 0):
                                    while($row = mysqli_fetch_assoc($res)): 
                                        $j = date('H:i', strtotime($row['scan_date']));
                                        $s = ($j >= $range_masuk_start && $j <= $range_masuk_end) ? 'MASUK' : 'PULANG';
                                        $bg_badge = ($s=='MASUK') ? 'background:#dcfce7; color:#166534;' : 'background:#fee2e2; color:#991b1b;';
                                        
                                        // Foto Karyawan (Dari Absensi)
                                        $emp_photo = get_user_photo($row['photo_url'], $row['fullname']);
                                ?>
                                <tr style="border-bottom:1px solid #f1f5f9;">
                                    <td style="padding:15px 25px;">
                                        <div style="display:flex; align-items:center;">
                                            <img src="<?php echo $emp_photo; ?>" class="avatar-sm">
                                            <span style="font-weight:600; color:#334155;"><?=$row['fullname']?></span>
                                        </div>
                                    </td>
                                    <td style="padding:15px 25px; font-family:'JetBrains Mono', monospace; font-size:13px;"><?=$j?></td>
                                    <td style="padding:15px 25px;">
                                        <span style="padding:4px 10px; border-radius:6px; font-size:11px; font-weight:700; <?=$bg_badge?>"><?=$s?></span>
                                    </td>
                                    <td style="padding:10px 25px;">
                                        <?php if(!empty($row['photo_url'])): ?>
                                            <img src="<?php echo $row['photo_url']; ?>" class="photo-preview" title="Klik untuk memperbesar">
                                        <?php else: ?>
                                            <span style="font-size:11px; color:#cbd5e1;">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endwhile; else: ?>
                                <tr><td colspan="4" style="padding:30px; text-align:center; color:#94a3b8;">Belum ada data absensi hari ini.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <div class="info-grid">
                
                <div class="info-card">
                    <div class="card-header">
                        <i class="fa fa-circle-info text-primary"></i> <h3>Informasi & Kebijakan</h3>
                    </div>
                     <div class="card-body">
                        <div class="rule-item">
                            <div class="rule-icon"><i class="fa fa-clock"></i></div>
                            <div class="rule-content">
                                <h4>Jam Kerja & Keterlambatan</h4>
                                <p>Jam Masuk: <b><?=$jam_masuk?></b>. Toleransi terlambat <b><?=$toleransi?> menit</b>. Keterlambatan akan mengurangi durasi kerja riil.</p>
                            </div>
                        </div>
                        <div class="rule-item">
                            <div class="rule-icon"><i class="fa fa-money-bill-wave"></i></div>
                            <div class="rule-content">
                                <h4>Gaji Pokok (Karyawan Tetap)</h4>
                                <p>Target Full Day adalah <b><?=$target_full?> menit</b> (7 jam). Jika kurang, gaji pokok dihitung <b>Pro-Rata</b>. Uang makan cair jika kerja minimal <b>5 Jam</b>.</p>
                            </div>
                        </div>
                        <div class="rule-item">
                            <div class="rule-icon"><i class="fa fa-bolt"></i></div>
                            <div class="rule-content">
                                <h4>Lembur & Shift</h4>
                                <p>Lembur dihitung dari kelebihan menit kerja setelah mencapai target. Pulang di atas <b>18:30</b> dikenakan potongan istirahat Maghrib 30 menit.</p>
                            </div>
                        </div>
                        <div class="rule-item">
                            <div class="rule-icon"><i class="fa fa-cubes"></i></div>
                            <div class="rule-content">
                                <h4>Kebijakan Karyawan Borongan</h4>
                                <p>Gaji dihitung berdasarkan <b>Total Output Produksi</b> yang disetujui (Approved). Absensi tetap wajib dilakukan sebagai bukti kehadiran, namun tidak berlaku aturan pro-rata menit.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="info-card">
                    <div class="card-header">
                        <i class="fa fa-stopwatch text-danger"></i> <h3>Status Kehadiran</h3>
                    </div>
                    <div class="card-body">
                        <div class="status-box">
                            <div style="font-size:12px; color:#64748b; font-weight:600; text-transform:uppercase;">Durasi Kerja Real-Time</div>
                            <div id="live-timer" class="timer-display">
                                <?php echo ($js_status_kerja == 'kerja') ? '00:00:00' : $durasi_display; ?>
                            </div>
                            <span class="status-badge <?= ($js_status_kerja == 'kerja') ? 'badge-working pulse' : 'badge-idle' ?>">
                                <?php if($js_status_kerja == 'kerja'): ?>
                                    <i class="fa fa-circle" style="font-size:8px;"></i> SEDANG BEKERJA
                                <?php else: ?>
                                    <i class="fa fa-circle-stop" style="font-size:8px;"></i> <?= strtoupper($durasi_display) ?>
                                <?php endif; ?>
                            </span>
                            
                            <div style="margin-top:25px; border-top:1px dashed #e2e8f0; padding-top:15px;">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                                    <div style="text-align:left;">
                                        <span style="color:#64748b; font-size:11px; display:block; margin-bottom:5px;">FOTO MASUK</span>
                                        <?php if($jam_in_db && !empty($photo_in)): ?>
                                            <img src="<?=$photo_in?>" class="photo-preview" style="width:60px; height:60px;">
                                        <?php else: ?>
                                            <div style="width:60px; height:60px; background:#f1f5f9; border-radius:8px; display:flex; align-items:center; justify-content:center; color:#cbd5e1;"><i class="fa fa-user"></i></div>
                                        <?php endif; ?>
                                        <div style="font-weight:700; color:#1e293b; font-family:'JetBrains Mono'; margin-top:5px; font-size:12px;">
                                            <?= $jam_in_db ? date('H:i', strtotime($jam_in_db)) : '--:--' ?>
                                        </div>
                                    </div>

                                    <div style="text-align:right;">
                                        <span style="color:#64748b; font-size:11px; display:block; margin-bottom:5px;">FOTO PULANG</span>
                                        <?php if($jam_out_db && !empty($photo_out)): ?>
                                            <img src="<?=$photo_out?>" class="photo-preview" style="width:60px; height:60px;">
                                        <?php else: ?>
                                            <div style="width:60px; height:60px; background:#f1f5f9; border-radius:8px; display:flex; align-items:center; justify-content:center; color:#cbd5e1; margin-left:auto;"><i class="fa fa-user"></i></div>
                                        <?php endif; ?>
                                        <div style="font-weight:700; color:#1e293b; font-family:'JetBrains Mono'; margin-top:5px; font-size:12px;">
                                            <?= $jam_out_db ? date('H:i', strtotime($jam_out_db)) : '--:--' ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        <?php endif; ?>

    </div>

    <?php include '../layout/footer.php'; ?>
    <script>
        function updateClock() {
            const now = new Date();
            document.getElementById('rt-clock').textContent = now.toLocaleTimeString('id-ID', {hour12:false});
            document.getElementById('rt-date').textContent = now.toLocaleDateString('id-ID', {weekday:'long', day:'numeric', month:'long', year:'numeric'});
        }
        setInterval(updateClock, 1000); updateClock();

        <?php if($role != 'admin' && $js_status_kerja == 'kerja'): ?>
            // Data dari PHP
            const jamMasuk    = <?=$js_jam_masuk?>; 
            const breakStart  = <?=$js_break_start_ts?>;
            const breakEnd    = <?=$js_break_end_ts?>;
            const breakDur    = breakEnd - breakStart; // durasi istirahat (ms)

            function updateTimer() {
                const now = new Date().getTime();
                
                // Hitung durasi kotor
                let diff = now - jamMasuk;

                // Logika Net Duration (Sama seperti sebelumnya)
                if (jamMasuk < breakStart && now > breakEnd) {
                    diff -= breakDur;
                }
                else if (jamMasuk < breakStart && now >= breakStart && now <= breakEnd) {
                    diff = breakStart - jamMasuk;
                }

                if(diff > 0) {
                    const h = Math.floor(diff / (1000 * 60 * 60));
                    const m = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
                    const s = Math.floor((diff % (1000 * 60)) / 1000);
                    const str = [h, m, s].map(v => v < 10 ? "0" + v : v).join(":");
                    document.getElementById('live-timer').innerText = str;
                }
            }
            setInterval(updateTimer, 1000); updateTimer();
        <?php endif; ?>
    </script>
</body>
</html>