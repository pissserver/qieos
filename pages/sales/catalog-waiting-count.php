<?php
include '../../sessions/session.php';

header('Content-Type: application/json');

if (!in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Akses ditolak"]);
    exit;
}

$query = $conn->query("SELECT COUNT(*) AS total FROM orders WHERE status_payment = 'waiting'");
if (!$query) {
    http_response_code(500);
    error_log("Gagal menghitung pesanan waiting katalog: " . $conn->error);
    echo json_encode(["status" => "error", "message" => "Jumlah pesanan tidak dapat dimuat"]);
    exit;
}

$result = $query->fetch_assoc();
echo json_encode(["status" => "success", "total_waiting" => (int) $result['total']]);
