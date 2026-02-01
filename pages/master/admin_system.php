<?php 
// 1. CONFIG & SECURITY
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once '../../config/database.php';
require_once '../../config/fingerspot_api.php'; // Pastikan path benar

session_start();
// Cek Login Manual jika fungsi tidak tersedia
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    echo "<script>window.location='../../login.php';</script>";
    exit;
}

$my_user_id = $_SESSION['user_id'];
$swal_script = "";

// --- 2. LOGIKA UBAH ROLE (PROMOTE/DEMOTE) ---
if (isset($_GET['action']) && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $action = $_GET['action'];
    
    if ($id == $my_user_id) {
        $swal_script = "Swal.fire('Gagal', 'Tidak bisa mengubah hak akses akun sendiri!', 'error');";
    } else {
        // Tentukan Role & Privilege Baru
        // Asumsi DB: privilege ENUM('1','2','3'). 1=User, 2=Admin/Sup
        if ($action === 'make_admin') {
            $new_role = 'admin';
            $new_privilege = '2'; 
            $msg_title = "Promosi Sukses";
            $msg_text = "User berhasil dinaikkan menjadi ADMIN System.";
        } elseif ($action === 'make_user') {
            $new_role = 'user';
            $new_privilege = '1'; 
            $msg_title = "Demosi Sukses";
            $msg_text = "User dikembalikan menjadi USER biasa.";
        }

        if (isset($new_role)) {
            // Ambil Data User untuk Sync Mesin
            $stmt = mysqli_prepare($conn, "SELECT pin, fullname FROM users WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "i", $id);
            mysqli_stmt_execute($stmt);
            $user_data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

            if ($user_data) {
                // Update Database
                $stmt_upd = mysqli_prepare($conn, "UPDATE users SET role = ?, privilege = ? WHERE id = ?");
                mysqli_stmt_bind_param($stmt_upd, "ssi", $new_role, $new_privilege, $id);
                
                if(mysqli_stmt_execute($stmt_upd)) {
                    // Sync ke Mesin Finger (Opsional, jika mesin support update privilege via API)
                    if(function_exists('fingerspot_sync_user')) {
                        fingerspot_sync_user($user_data['pin'], $user_data['fullname'], $new_privilege);
                    }
                    
                    $swal_script = "Swal.fire({
                        title: '$msg_title',
                        text: '$msg_text',
                        icon: 'success',
                        timer: 1500,
                        showConfirmButton: false
                    }).then(() => { window.location='admin_system.php'; });";
                }
            }
        }
    }
}

// --- 3. LOGIKA HAPUS USER ---
if (isset($_GET['hapus'])) {
    $id = (int)$_GET['hapus'];
    
    if ($id == $my_user_id) {
        $swal_script = "Swal.fire('Error', 'Tidak bisa menghapus akun yang sedang login!', 'error');";
    } else {
        // Ambil Data Sebelum Hapus
        $stmt = mysqli_prepare($conn, "SELECT pin FROM users WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if ($user) {
            // Hapus data di mesin (Jika fungsi ada)
            if (!empty($user['pin']) && function_exists('fingerspot_delete_user')) {
                fingerspot_delete_user($user['pin']);
            }
            
            // Hapus dari DB (Relasi FK ON DELETE SET NULL/CASCADE akan bekerja)
            if(mysqli_query($conn, "DELETE FROM users WHERE id = $id")) {
                $swal_script = "Swal.fire({
                    title: 'Terhapus!',
                    text: 'Data pengguna berhasil dihapus permanen.',
                    icon: 'success',
                    timer: 1500,
                    showConfirmButton: false
                }).then(() => { window.location='admin_system.php'; });";
            } else {
                $swal_script = "Swal.fire('Gagal', 'Terjadi kesalahan database.', 'error');";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <?php include '../../layout/header.php'; ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <style>
        :root { 
            --primary: #4f46e5; 
            --bg-body: #f1f5f9; 
            --text-main: #334155;
            /* Lebar Sidebar, sesuaikan dengan layout.php Anda */
            --sidebar-width: 250px; 
        }

        body { background-color: var(--bg-body); font-family: 'Inter', sans-serif; color: var(--text-main); margin: 0; }

        /* --- LAYOUT FIX (PENTING AGAR SIDEBAR JALAN) --- */
        .content-wrapper { 
            padding: 30px; 
            margin-left: var(--sidebar-width); 
            transition: margin-left 0.3s ease; 
            min-height: 100vh;
        }
        
        /* Mobile Responsive */
        @media (max-width: 768px) {
            .content-wrapper { margin-left: 0; padding: 20px 15px; padding-bottom: 80px; }
        }

        /* HEADER */
        .page-header { margin-bottom: 25px; }
        .page-title h3 { font-weight: 800; color: #1e293b; font-size: 24px; margin: 0; }
        .page-title p { color: #64748b; margin: 5px 0 0; font-size: 14px; }

        /* CARD STYLE */
        .modern-card { 
            background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; 
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); overflow: hidden; 
        }
        .card-header-gradient { 
            background: linear-gradient(135deg, #1e293b 0%, #334155 100%); 
            padding: 20px 25px; color: #fff; 
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px;
        }
        .card-header-gradient h4 { margin: 0; font-size: 16px; font-weight: 600; display: flex; align-items: center; gap: 10px; }
        
        /* SEARCH BOX */
        .search-box { position: relative; width: 300px; max-width: 100%; }
        .search-box input { 
            padding: 10px 15px 10px 40px; border-radius: 50px; border: 1px solid rgba(255,255,255,0.2); 
            background: rgba(255,255,255,0.1); color: #fff; width: 100%; font-size: 13px; transition: 0.2s;
        }
        .search-box input::placeholder { color: rgba(255,255,255,0.6); }
        .search-box i { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.6); }
        .search-box input:focus { background: #fff; color: #333; outline: none; border-color: #fff; }
        .search-box input:focus + i { color: #333; }
        
        /* TABLE */
        .table-responsive { overflow-x: auto; }
        .table-custom { width: 100%; border-collapse: separate; border-spacing: 0; min-width: 800px; }
        .table-custom th { 
            background: #f8fafc; color: #475569; font-size: 12px; text-transform: uppercase; font-weight: 700; 
            padding: 15px 20px; border-bottom: 1px solid #e2e8f0; letter-spacing: 0.5px;
        }
        .table-custom td { padding: 15px 20px; border-bottom: 1px solid #f1f5f9; font-size: 13px; vertical-align: middle; }
        .table-custom tr:hover td { background: #f8fafc; }
        
        /* BADGES & AVATAR */
        .badge-role { padding: 5px 12px; border-radius: 30px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; display: inline-block; }
        .bg-admin { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; }
        .bg-user { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
        
        .user-info-box { display: flex; align-items: center; gap: 12px; }
        .user-avatar { 
            width: 40px; height: 40px; background: linear-gradient(135deg, #e2e8f0, #cbd5e1); 
            border-radius: 10px; display: flex; align-items: center; justify-content: center; 
            color: #475569; font-weight: 800; font-size: 16px; border: 1px solid #cbd5e1;
        }
        
        /* BUTTONS */
        .btn-action { 
            padding: 8px 14px; border-radius: 8px; font-size: 12px; font-weight: 600; border: none; 
            transition: 0.2s; display: inline-flex; align-items: center; gap: 6px; cursor: pointer; text-decoration: none;
        }
        .btn-promote { background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; }
        .btn-promote:hover { background: #2563eb; color: #fff; transform: translateY(-1px); }
        
        .btn-demote { background: #fff7ed; color: #c2410c; border: 1px solid #fed7aa; }
        .btn-demote:hover { background: #ea580c; color: #fff; transform: translateY(-1px); }
        
        .btn-delete { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
        .btn-delete:hover { background: #dc2626; color: #fff; transform: translateY(-1px); }
    </style>
</head>
<body>
    <?php include '../../layout/sidebar.php'; ?>

    <div class="content-wrapper">
        <div class="page-header">
            <h3>Manajemen Sistem</h3>
            <p>Kelola hak akses pengguna dan sinkronisasi sistem.</p>
        </div>

        <div class="modern-card">
            <div class="card-header-gradient">
                <h4><i class="fa fa-users-cog"></i> Data Pengguna System</h4>
                <div class="search-box">
                    <input type="text" id="searchInput" placeholder="Cari nama atau username...">
                    <i class="fa fa-search"></i>
                </div>
            </div>
            
            <div class="card-body p-0" style="padding:0;">
                <div class="table-responsive">
                    <table class="table-custom" id="userTable">
                        <thead>
                            <tr>
                                <th width="5%">No</th>
                                <th width="30%">Profil Pengguna</th>
                                <th width="20%">Jabatan / Status</th>
                                <th width="15%">Role System</th>
                                <th width="20%" class="text-center">Aksi Role</th>
                                <th width="10%" class="text-center">Hapus</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            // JOIN ke master_jabatan untuk info lebih detail
                            $q = mysqli_query($conn, "
                                SELECT u.id, u.fullname, u.username, u.pin, u.role, u.status_karyawan, mj.nama_jabatan 
                                FROM users u 
                                LEFT JOIN master_jabatan mj ON u.jabatan_id = mj.id
                                ORDER BY u.role ASC, u.fullname ASC
                            ");
                            
                            $no = 1;
                            while ($u = mysqli_fetch_assoc($q)) {
                                $is_me = ($u['id'] == $my_user_id);
                                $badge_cls = ($u['role'] === 'admin') ? 'bg-admin' : 'bg-user';
                                $initial = strtoupper(substr($u['fullname'], 0, 1));
                                $jabatan = !empty($u['nama_jabatan']) ? $u['nama_jabatan'] : '-';
                            ?>
                            <tr>
                                <td class="text-center"><?php echo $no++; ?></td>
                                <td>
                                    <div class="user-info-box">
                                        <div class="user-avatar"><?php echo $initial; ?></div>
                                        <div>
                                            <div style="font-weight:700; color:#1e293b; font-size:14px;"><?php echo htmlspecialchars($u['fullname']); ?></div>
                                            <div style="font-size:11px; color:#64748b;">
                                                @<?php echo $u['username']; ?> &bull; PIN: <b><?php echo $u['pin']; ?></b>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div style="font-weight:600; color:#334155; font-size:13px;"><?= $jabatan ?></div>
                                    <div style="font-size:11px; color:#94a3b8;"><?= $u['status_karyawan'] ?></div>
                                </td>
                                <td>
                                    <span class="badge-role <?php echo $badge_cls; ?>"><?php echo strtoupper($u['role']); ?></span>
                                </td>
                                <td class="text-center">
                                    <?php if (!$is_me): ?>
                                        <?php if ($u['role'] === 'user'): ?>
                                            <a href="admin_system.php?action=make_admin&id=<?php echo $u['id']; ?>" class="btn-action btn-promote" onclick="return confirm('Jadikan Admin? User ini akan memiliki akses penuh.')">
                                                <i class="fa fa-arrow-up"></i> Admin
                                            </a>
                                        <?php else: ?>
                                            <a href="admin_system.php?action=make_user&id=<?php echo $u['id']; ?>" class="btn-action btn-demote" onclick="return confirm('Turunkan jadi User biasa?')">
                                                <i class="fa fa-arrow-down"></i> User
                                            </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:11px; color:#cbd5e1; font-style:italic;">(Akun Anda)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if (!$is_me): ?>
                                        <button onclick="confirmDelete(<?php echo $u['id']; ?>, '<?php echo htmlspecialchars($u['fullname']); ?>')" class="btn-action btn-delete">
                                            <i class="fa fa-trash"></i>
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    
    <?php include '../../layout/footer.php'; ?>
    
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        // 1. Alert PHP
        <?php if(!empty($swal_script)) echo $swal_script; ?>

        // 2. Search Realtime
        document.getElementById('searchInput').addEventListener('keyup', function() {
            let filter = this.value.toLowerCase();
            let rows = document.querySelectorAll('#userTable tbody tr');

            rows.forEach(row => {
                let name = row.querySelector('.user-info-box div:nth-child(2) div:first-child').innerText.toLowerCase();
                let username = row.querySelector('.user-info-box div:nth-child(2) div:last-child').innerText.toLowerCase();
                
                if (name.includes(filter) || username.includes(filter)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });

        // 3. Delete Confirmation
        function confirmDelete(id, nama) {
            Swal.fire({
                title: 'Hapus User?',
                html: "Anda akan menghapus: <b>" + nama + "</b>.<br>Data absensi & produksi terkait mungkin ikut terhapus atau menjadi anonim.",
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Hapus!',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    window.location.href = `admin_system.php?hapus=${id}`;
                }
            })
        }
    </script>
</body>
</html>