<?php
require_once '../../config/database.php';

if(isset($_GET['id'])) {
    $oid = mysqli_real_escape_string($conn, $_GET['id']);
    $q = mysqli_query($conn, "SELECT * FROM order_items WHERE order_id='$oid'");
    
    // --- CSS INLINE AGAR TERMUAT SAAT AJAX ---
    echo '<style>
        .ship-list-container {
            font-family: "Inter", sans-serif;
            display: flex;
            flex-direction: column;
            gap: 0;
        }
        .ship-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 15px;
            border-bottom: 1px solid #f1f5f9;
            transition: background 0.2s;
        }
        .ship-item:last-child { border-bottom: none; }
        .ship-item:hover { background-color: #f8fafc; }
        
        .ship-item.completed { background-color: #f0fdf4; }
        
        .item-info {
            flex: 1;
            padding-right: 15px;
        }
        .item-name {
            font-size: 14px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 6px;
            display: block;
            line-height: 1.4;
        }
        .item-meta {
            display: flex;
            gap: 8px;
            font-size: 11px;
            color: #64748b;
            flex-wrap: wrap;
        }
        .meta-badge {
            background: #f1f5f9;
            padding: 3px 8px;
            border-radius: 6px;
            font-weight: 500;
            border: 1px solid #e2e8f0;
        }
        .meta-badge strong { color: #334155; }
        
        .item-action {
            width: 100px;
            text-align: right;
            flex-shrink: 0;
        }
        .input-qty {
            width: 100%;
            padding: 8px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 700;
            color: #1e293b;
            text-align: center;
            outline: none;
            transition: all 0.2s;
        }
        .input-qty:focus {
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
        }
        .badge-lunas {
            background: #dcfce7;
            color: #15803d;
            font-size: 11px;
            font-weight: 700;
            padding: 6px 12px;
            border-radius: 20px;
            display: inline-block;
            border: 1px solid #bbf7d0;
        }
        
        /* Mobile Adjustment */
        @media (max-width: 480px) {
            .ship-item { padding: 12px; }
            .item-name { font-size: 13px; }
            .item-action { width: 80px; }
        }
    </style>';

    echo '<div class="ship-list-container">';
    
    $count = 0;
    while($d = mysqli_fetch_assoc($q)) {
        $sisa = $d['qty'] - $d['qty_sent'];
        $is_full = ($sisa <= 0);
        $item_class = $is_full ? 'completed' : '';
        $val_input = $is_full ? 0 : $sisa;

        echo '<div class="ship-item '.$item_class.'">';
        
        // KOLOM KIRI: INFO BARANG
        echo '<div class="item-info">';
        echo '  <span class="item-name">'.htmlspecialchars($d['nama_barang']).'</span>';
        echo '  <div class="item-meta">';
        echo '      <span class="meta-badge">Order: <strong>'.$d['qty'].'</strong></span>';
        echo '      <span class="meta-badge">Terkirim: <strong>'.$d['qty_sent'].'</strong></span>';
        if(!$is_full) {
            echo '  <span class="meta-badge" style="background:#fff7ed; color:#c2410c; border-color:#ffedd5;">Sisa: <strong>'.$sisa.'</strong></span>';
        }
        echo '  </div>';
        echo '  <input type="hidden" name="item_id[]" value="'.$d['id'].'">';
        echo '</div>';

        // KOLOM KANAN: INPUT / STATUS
        echo '<div class="item-action">';
        if(!$is_full) {
            echo '<input type="number" class="input-qty" name="qty_kirim_sekarang[]" 
                         value="'.$val_input.'" max="'.$sisa.'" min="0" placeholder="0" required>';
        } else {
            echo '<span class="badge-lunas"><i class="fa fa-check"></i> Lunas</span>';
            echo '<input type="hidden" name="qty_kirim_sekarang[]" value="0">';
        }
        echo '</div>';

        echo '</div>'; // End ship-item
        $count++;
    }
    
    if($count == 0) {
        echo '<div style="padding:40px; text-align:center; color:#94a3b8; font-size:13px;">
                <i class="fa fa-box-open" style="font-size:30px; margin-bottom:10px; opacity:0.5;"></i><br>
                Tidak ada item dalam pesanan ini.
              </div>';
    }
    
    echo '</div>'; // End container
}
?>