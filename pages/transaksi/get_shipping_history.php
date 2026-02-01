<?php
require_once '../../config/database.php';

if(isset($_GET['id'])) {
    $oid = mysqli_real_escape_string($conn, $_GET['id']);
    
    // --- CSS INLINE (Agar termuat saat AJAX) ---
    echo '<style>
        .history-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
            font-family: "Inter", sans-serif;
        }
        .history-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 15px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: all 0.2s ease;
            box-shadow: 0 1px 2px rgba(0,0,0,0.02);
        }
        .history-card:hover {
            border-color: #cbd5e1;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
            transform: translateY(-1px);
        }
        
        .history-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        .icon-box {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: #eff6ff;
            color: #3b82f6;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            flex-shrink: 0;
        }
        
        .date-text {
            font-size: 14px;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 2px;
        }
        .qty-text {
            font-size: 12px;
            color: #64748b;
        }
        .qty-highlight {
            color: #f97316;
            font-weight: 700;
            background: #fff7ed;
            padding: 2px 6px;
            border-radius: 4px;
            border: 1px solid #ffedd5;
        }
        
        .btn-print-sj {
            text-decoration: none;
            background: #fff;
            border: 1px solid #cbd5e1;
            color: #475569;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
            white-space: nowrap;
        }
        .btn-print-sj:hover {
            border-color: #3b82f6;
            color: #3b82f6;
            background: #eff6ff;
        }
        
        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #94a3b8;
        }
        .empty-icon {
            font-size: 32px;
            margin-bottom: 10px;
            opacity: 0.5;
        }
        
        /* Mobile */
        @media (max-width: 480px) {
            .history-card { padding: 12px; }
            .icon-box { width: 35px; height: 35px; font-size: 14px; }
            .date-text { font-size: 13px; }
            .btn-print-sj { padding: 6px 10px; font-size: 11px; }
            .btn-print-sj span { display: none; } /* Hide text on very small screens */
        }
    </style>';

    $q = mysqli_query($conn, "SELECT * FROM pengiriman WHERE order_id='$oid' ORDER BY tanggal DESC, created_at DESC");
    
    if(mysqli_num_rows($q) > 0) {
        echo '<div class="history-list">';
        while($d = mysqli_fetch_assoc($q)) {
            $pid = $d['id'];
            $tgl = date('d F Y', strtotime($d['tanggal']));
            
            // Hitung total item per pengiriman
            $q_count = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(qty_kirim) as total FROM pengiriman_items WHERE pengiriman_id='$pid'"));
            $total = $q_count['total'] ?? 0;

            echo '
            <div class="history-card">
                <div class="history-info">
                    <div class="icon-box">
                        <i class="fa fa-truck"></i>
                    </div>
                    <div>
                        <div class="date-text">'.$tgl.'</div>
                        <div class="qty-text">Total Dikirim: <span class="qty-highlight">'.$total.' Pcs</span></div>
                    </div>
                </div>
                <a href="cetak_surat_jalan.php?id='.$pid.'" target="_blank" class="btn-print-sj" title="Cetak Surat Jalan">
                    <i class="fa fa-print"></i> <span>Cetak SJ</span>
                </a>
            </div>';
        }
        echo '</div>';
    } else {
        echo '
        <div class="empty-state">
            <i class="fa fa-clipboard-list empty-icon"></i><br>
            <span style="font-size:13px;">Belum ada riwayat pengiriman.</span>
        </div>';
    }
}
?>