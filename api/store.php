<?php
// --- CONFIGURATION ---
header("Content-Type: text/plain"); 
date_default_timezone_set('Asia/Jakarta'); 

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once '../config/database.php';

function writeLog($message, $type = 'INFO') {
    $logFile = 'api_log_' . date('Y-m-d') . '.txt';
    $timestamp = date('H:i:s');
    $formattedMsg = "[$timestamp][$type] $message" . PHP_EOL;
    file_put_contents($logFile, $formattedMsg, FILE_APPEND);
}

// --- MAIN LOGIC ---
try {
    // 1. Ambil Raw Data
    $body = file_get_contents('php://input');
    
    if (empty($body)) {
        throw new Exception("Body request kosong.");
    }

    // 2. Decode JSON
    $json = json_decode($body, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        writeLog("JSON Error: " . json_last_error_msg(), 'ERROR');
        echo "OK"; 
        exit;
    }

    // 3. Validasi Tipe Data
    if (!isset($json['type']) || $json['type'] !== 'attlog' || !isset($json['data'])) {
        echo "OK"; 
        exit;
    }

    $data = $json['data'];
    $cloud_id = $json['cloud_id'] ?? 'UNKNOWN';

    // 4. Sanitasi & Persiapan Variabel
    $pin = trim($data['pin']);
    $scan_date = date('Y-m-d H:i:s', strtotime($data['scan']));
    $verify = isset($data['verify']) ? (int)$data['verify'] : 0;
    $status_scan = isset($data['status_scan']) ? (int)$data['status_scan'] : 0;
    
    // --- [BARU] Ambil Photo URL ---
    // Menggunakan null coalescing operator (??) jika data tidak ada
    $photo_url = $data['photo_url'] ?? null; 

    // 5. Simpan Log Mentah
    $stmtLog = mysqli_prepare($conn, "INSERT INTO t_log (cloud_id, type, original_data, created_at) VALUES (?, 'attlog', ?, NOW())");
    mysqli_stmt_bind_param($stmtLog, "ss", $cloud_id, $body);
    mysqli_stmt_execute($stmtLog);
    mysqli_stmt_close($stmtLog);

    // 6. Cek Validitas User
    $stmtUser = mysqli_prepare($conn, "SELECT id FROM users WHERE pin = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtUser, "s", $pin);
    mysqli_stmt_execute($stmtUser);
    mysqli_stmt_store_result($stmtUser);
    $userExists = mysqli_stmt_num_rows($stmtUser) > 0;
    mysqli_stmt_close($stmtUser);

    if ($userExists) {
        // 7. Insert ke Tabel Absensi (UPDATE: Tambah photo_url)
        
        $sql = "INSERT IGNORE INTO absensi (pin, scan_date, status_scan, verify_mode, photo_url) VALUES (?, ?, ?, ?, ?)";
        
        $stmtInsert = mysqli_prepare($conn, $sql);
        
        // "ssiis" artinya: String, String, Integer, Integer, String
        mysqli_stmt_bind_param($stmtInsert, "ssiis", $pin, $scan_date, $status_scan, $verify, $photo_url);
        
        if (mysqli_stmt_execute($stmtInsert)) {
            // Berhasil disimpan
        } else {
            throw new Exception("MySQL Error: " . mysqli_error($conn));
        }
        mysqli_stmt_close($stmtInsert);
        
    } else {
        writeLog("Unknown PIN: $pin", 'WARNING');
    }

} catch (Exception $e) {
    writeLog($e->getMessage(), 'ERROR');
}

echo "OK";
?>