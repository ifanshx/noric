<?php 
require_once '../../config/database.php';
date_default_timezone_set('Asia/Jakarta');
cek_login(); 

// PROTEKSI: Hanya Admin
if($_SESSION['role'] != 'admin') { 
    echo "<script>window.location='../dashboard.php';</script>";
    exit; 
}

$swal_script = "";

// --- 1. SIMPAN ORDER ---
if(isset($_POST['simpan_order'])) {
    $tgl   = $_POST['tanggal'];
    $nama  = mysqli_real_escape_string($conn, $_POST['nama_pelanggan']);
    $ket   = mysqli_real_escape_string($conn, $_POST['keterangan']); 
    $stat  = 'Pending'; 
    
    $items = $_POST['item_nama']; 
    $qtys  = $_POST['item_qty'];    
    $total_qty = array_sum($qtys);

    mysqli_query($conn, "INSERT INTO orderan (tanggal, nama_pelanggan, keterangan, total_qty, status) VALUES ('$tgl', '$nama', '$ket', '$total_qty', '$stat')");
    $id_order = mysqli_insert_id($conn);

    if($id_order && !empty($items)) {
        foreach($items as $index => $nama_barang) {
            $qty_barang = (int)$qtys[$index];
            if(!empty($nama_barang) && $qty_barang > 0) {
                $nama_fix = mysqli_real_escape_string($conn, $nama_barang);
                mysqli_query($conn, "INSERT INTO order_items (order_id, nama_barang, qty, qty_sent) VALUES ('$id_order', '$nama_fix', '$qty_barang', 0)");
            }
        }
    }
    $swal_script = "Swal.fire({icon: 'success', title: 'Order Berhasil', text: 'Data tersimpan. Menunggu verifikasi.', timer: 2000, showConfirmButton: false});";
}

// --- 2. VERIFIKASI ---
if(isset($_GET['verifikasi_id'])) {
    $oid = $_GET['verifikasi_id'];
    mysqli_query($conn, "UPDATE orderan SET status='Proses' WHERE id='$oid'");
    echo "<script>window.location='orderan.php';</script>";
}

// --- 3. HAPUS ---
if(isset($_GET['hapus'])) {
    $id = $_GET['hapus'];
    mysqli_query($conn, "DELETE FROM order_items WHERE order_id='$id'"); 
    mysqli_query($conn, "DELETE FROM orderan WHERE id='$id'"); 
    echo "<script>window.location='orderan.php';</script>";
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <?php include '../../layout/header.php'; ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Courier+Prime:wght@400;700&family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
    <style>
        :root { --accent: #4f46e5; --bg-body: #f8fafc; --text-main: #1e293b; --card-border: #e2e8f0; }
        body { background-color: var(--bg-body); font-family: 'Inter', sans-serif; color: var(--text-main); }
        .content-wrapper { padding: 30px; }
        
        /* HEADER */
        .page-header { margin-bottom: 30px; }
        .page-title h3 { margin: 0; font-weight: 800; color: #1e293b; font-size: 24px; letter-spacing: -0.5px; }
        .page-title p { margin: 5px 0 0; color: #64748b; font-size: 14px; }

        /* CARDS */
        .modern-card { background: #fff; border-radius: 16px; border: 1px solid var(--card-border); box-shadow: 0 4px 6px -1px rgba(0,0,0,0.02); overflow: hidden; margin-bottom: 25px; transition: transform 0.2s; }
        .card-header-gradient { background: linear-gradient(135deg, #4f46e5 0%, #4338ca 100%); padding: 20px 25px; color: #fff; display: flex; align-items: center; justify-content: space-between; }
        .card-body { padding: 25px; }

        /* FORM */
        .form-label { font-size: 11px; font-weight: 700; color: #6b7280; text-transform: uppercase; margin-bottom: 6px; display: block; letter-spacing: 0.5px; }
        .form-control-lg { height: 45px; border-radius: 10px; border: 1px solid #cbd5e1; width: 100%; padding: 0 15px; font-size: 14px; color: #334155; transition: border 0.2s; }
        .form-control-lg:focus { border-color: var(--accent); outline: none; box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1); }

        /* DYNAMIC ITEM */
        .item-row { display: flex; gap: 10px; margin-bottom: 10px; align-items: center; }
        .btn-add-item { background: #eff6ff; color: var(--accent); border: 1px dashed var(--accent); width: 100%; padding: 12px; border-radius: 10px; font-weight: 600; font-size: 13px; cursor: pointer; transition: 0.2s; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .btn-add-item:hover { background: #e0e7ff; }
        .remove-icon { color: #ef4444; font-size: 18px; padding: 5px; cursor: pointer; transition: 0.2s; }
        .remove-icon:hover { color: #b91c1c; transform: scale(1.1); }

        /* TABLE */
        .table-responsive { width: 100%; overflow-x: auto; }
        .table-custom { width: 100%; border-collapse: collapse; min-width: 800px; }
        .table-custom th { background: #f8fafc; font-size: 11px; text-transform: uppercase; padding: 15px 20px; color: #64748b; text-align: left; border-bottom: 2px solid #e2e8f0; font-weight: 700; }
        .table-custom td { padding: 15px 20px; border-bottom: 1px solid #f1f5f9; font-size: 13px; vertical-align: middle; color: #334155; }
        
        .badge-status { padding: 4px 10px; border-radius: 20px; font-size: 10px; font-weight: 700; text-transform: uppercase; display: inline-block; letter-spacing: 0.5px; }
        .bg-Pending { background: #fff7ed; color: #c2410c; border: 1px solid #ffedd5; }
        .bg-Proses { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
        .bg-Selesai { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }

        /* BUTTONS */
        .btn-action { padding: 8px 12px; border-radius: 8px; font-size: 11px; font-weight: 700; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; transition: all 0.2s; }
        .btn-action:hover { transform: translateY(-2px); box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        
        .btn-verif { background: #f59e0b; color: white; }
        .btn-print { background: #0ea5e9; color: white; }
        .btn-history { background: #fff; border: 1px solid #cbd5e1; color: #475569; }
        .btn-del { background: #fee2e2; color: #ef4444; border: 1px solid #fecaca; }

        /* MODAL */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); }
        .modal-content { background-color: #fff; margin: 10% auto; padding: 0; border-radius: 16px; width: 500px; max-width: 95%; animation: slideDown 0.3s ease-out; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); overflow: hidden; }
        @keyframes slideDown { from {transform: translateY(-20px); opacity: 0;} to {transform: translateY(0); opacity: 1;} }

        @media(max-width:768px){ 
            .content-wrapper { padding: 20px 15px; }
            .row { flex-direction: column; } 
            .col-md-5, .col-md-7 { width: 100%; padding: 0; }
            .item-row { flex-wrap: wrap; }
            .item-row input:first-child { width: 100%; flex: auto; }
            .item-row input:nth-child(2) { width: 70%; flex: none; }
        }
    </style>
</head>
<body>
    <?php include '../../layout/sidebar.php'; ?>
    
    <div class="content-wrapper">
        <div class="page-header">
            <div class="page-title">
                <h3>Kelola Orderan</h3>
                <p>Input pesanan baru dan verifikasi status produksi.</p>
            </div>
        </div>

        <div class="row">
            <div class="col-md-5">
                <div class="modern-card">
                    <div class="card-header-gradient">
                        <div>
                            <h4 style="margin:0; font-weight:800; font-size:16px;">Order Baru</h4>
                            <p style="margin:2px 0 0; opacity:0.8; font-size:12px;">Input pesanan (Auto Pending).</p>
                        </div>
                        <i class="fa fa-plus-circle" style="font-size:20px; opacity:0.5;"></i>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <div class="row">
                                <div class="col-md-6" style="padding-right:5px;">
                                    <div class="form-group" style="margin-bottom:15px;">
                                        <label class="form-label">Tanggal</label>
                                        <input type="date" name="tanggal" class="form-control-lg" value="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                </div>
                                <div class="col-md-6" style="padding-left:5px;">
                                    <div class="form-group" style="margin-bottom:15px;">
                                        <label class="form-label">Pelanggan</label>
                                        <input type="text" name="nama_pelanggan" class="form-control-lg" placeholder="Contoh: TOKO BERKAH" required>
                                    </div>
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:20px;">
                                <label class="form-label">Catatan Order</label>
                                <input type="text" name="keterangan" class="form-control-lg" placeholder="Opsional (Packing kayu, dll)...">
                            </div>

                            <div style="background:#f9fafb; padding:15px; border-radius:12px; border:1px solid #e5e7eb; margin-bottom:20px;">
                                <label class="form-label" style="color:var(--accent); margin-bottom:10px;">Rincian Barang</label>
                                <div id="items_container">
                                    <div class="item-row">
                                        <input type="text" name="item_nama[]" class="form-control-lg" placeholder="Nama Barang" style="flex:3;" required>
                                        <input type="number" name="item_qty[]" class="form-control-lg" placeholder="Qty" style="flex:1; text-align:center;" required>
                                        <i class="fa fa-times-circle remove-icon" onclick="this.parentNode.remove()"></i>
                                    </div>
                                </div>
                                <button type="button" class="btn-add-item" onclick="addItem()" style="margin-top:10px;">
                                    <i class="fa fa-plus"></i> Tambah Item
                                </button>
                            </div>

                            <button type="submit" name="simpan_order" class="btn btn-primary" style="width:100%; padding:14px; font-weight:bold; border-radius:10px; background:var(--accent); border:none; box-shadow: 0 4px 6px rgba(79, 70, 229, 0.3); color:#fff; cursor:pointer;">
                                <i class="fa fa-save"></i> SIMPAN ORDER
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-7">
                <div class="modern-card">
                    <div style="padding:20px 25px; border-bottom:1px solid #f1f5f9; background:#fff; display:flex; align-items:center; gap:10px;">
                        <i class="fa fa-list-alt" style="color:var(--accent);"></i>
                        <h5 style="margin:0; font-weight:800; color:#1f2937; font-size:15px;">Monitoring Order</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-custom mb-0">
                            <thead>
                                <tr>
                                    <th>Info Order</th>
                                    <th width="15%" class="text-center">Total Qty</th>
                                    <th width="15%" class="text-center">Status</th>
                                    <th width="20%" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $q = mysqli_query($conn, "SELECT * FROM orderan ORDER BY CASE WHEN status='Pending' THEN 1 ELSE 2 END, tanggal DESC LIMIT 10");
                                while($d = mysqli_fetch_assoc($q)):
                                ?>
                                <tr>
                                    <td>
                                        <div style="font-weight:700; color:#1f2937; font-size:14px;"><?php echo htmlspecialchars($d['nama_pelanggan']); ?></div>
                                        <div style="font-size:11px; color:#64748b; font-family:'Courier Prime'; margin-top:2px;">
                                            <i class="fa fa-calendar"></i> <?php echo date('d M Y', strtotime($d['tanggal'])); ?>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <div style="font-weight:800; color:var(--accent); font-size:15px;"><?php echo $d['total_qty']; ?></div>
                                        <small style="color:#9ca3af; font-size:10px;">Pcs</small>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge-status bg-<?php echo $d['status']; ?>"><?php echo $d['status']; ?></span>
                                    </td>
                                    <td class="text-center">
                                        <div style="display:flex; gap:5px; justify-content:center; flex-wrap:wrap;">
                                            <?php if($d['status'] == 'Pending'): ?>
                                                <button onclick="verif(<?php echo $d['id']; ?>)" class="btn-action btn-verif" title="Verifikasi">
                                                    <i class="fa fa-check"></i> Verif
                                                </button>
                                                <button onclick="hapus(<?php echo $d['id']; ?>)" class="btn-action btn-del" title="Hapus">
                                                    <i class="fa fa-trash"></i>
                                                </button>
                                            <?php else: ?>
                                                <button onclick="printSPK(<?php echo $d['id']; ?>)" class="btn-action btn-print" title="Cetak SPK">
                                                    <i class="fa fa-print"></i> SPK
                                                </button>
                                                 <button onclick="lihatHistory(<?php echo $d['id']; ?>)" class="btn-action btn-history" title="Riwayat Kirim">
                                                    <i class="fa fa-history"></i> Log
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="modalHistory" class="modal">
        <div class="modal-content">
            <div style="padding:20px 25px; border-bottom:1px solid #f3f4f6; display:flex; justify-content:space-between; align-items:center; background:#f8fafc;">
                <h4 style="margin:0; font-size:16px; font-weight:700; color:#1f2937;">Riwayat Pengiriman</h4>
                <span onclick="closeModal()" style="cursor:pointer; font-size:24px; color:#94a3b8; line-height:1;">&times;</span>
            </div>
            <div id="konten_history" style="padding:25px; max-height:450px; overflow-y:auto; background:#fff;"></div>
        </div>
    </div>
    
    <?php include '../../layout/footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        <?php if(!empty($swal_script)) echo $swal_script; ?>
        
        function addItem() {
            var div = document.createElement("div");
            div.className = "item-row";
            div.innerHTML = `<input type="text" name="item_nama[]" class="form-control-lg" placeholder="Nama Barang" style="flex:3;" required>
                             <input type="number" name="item_qty[]" class="form-control-lg" placeholder="Qty" style="flex:1; text-align:center;" required>
                             <i class="fa fa-times-circle remove-icon" onclick="this.parentNode.remove()"></i>`;
            document.getElementById("items_container").appendChild(div);
        }

        function verif(id) {
            Swal.fire({title: 'Verifikasi Order?', text: "Status akan berubah menjadi Proses.", icon: 'question', showCancelButton: true, confirmButtonText: 'Ya, Proses', confirmButtonColor: '#4f46e5'}).then((result) => {
                if (result.isConfirmed) window.location.href = `orderan.php?verifikasi_id=${id}`;
            })
        }
        function hapus(id) {
            Swal.fire({title: 'Hapus Order?', text: "Data tidak bisa dikembalikan!", icon: 'warning', showCancelButton: true, confirmButtonText: 'Hapus', confirmButtonColor: '#ef4444'}).then((result) => {
                if (result.isConfirmed) window.location.href = `orderan.php?hapus=${id}`;
            })
        }
        function printSPK(id) { window.open(`cetak_spk.php?id=${id}`, '_blank'); }
        
        function lihatHistory(id) {
            document.getElementById('modalHistory').style.display = 'block';
            document.getElementById('konten_history').innerHTML = '<div style="text-align:center; padding:30px; color:#9ca3af;"><i class="fa fa-circle-notch fa-spin fa-2x"></i><br>Sedang memuat data...</div>';
            fetch(`get_shipping_history.php?id=${id}`).then(r => r.text()).then(html => { document.getElementById('konten_history').innerHTML = html; });
        }
        function closeModal() { document.getElementById('modalHistory').style.display = 'none'; }
        
        // Close modal on click outside
        window.onclick = function(event) {
            if (event.target == document.getElementById('modalHistory')) {
                closeModal();
            }
        }
    </script>
</body>
</html>