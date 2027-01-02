<?php
include '../../sessions/session.php';

header('Content-Type: application/json');

if (!in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Akses ditolak"]);
    exit;
}

$query = $conn->query("
    SELECT o.id, o.code, o.tanggal, o.total,
        (
            SELECT c.name
            FROM order_details od
            JOIN customers c ON c.id = od.customer_id
            WHERE od.order_id = o.id AND od.customer_id IS NOT NULL
            LIMIT 1
        ) AS customer_name
    FROM orders o
    WHERE o.status_payment = 'waiting'
    ORDER BY o.id DESC
");

if (!$query) {
    http_response_code(500);
    error_log("Gagal memuat pesanan waiting katalog: " . $conn->error);
    echo json_encode(["status" => "error", "message" => "Pesanan tidak dapat dimuat"]);
    exit;
}

$orders = [];
while ($row = $query->fetch_assoc()) {
    $row['id'] = (int) $row['id'];
    $row['total'] = (int) $row['total'];
    $row['tanggal'] = date('d M Y', strtotime($row['tanggal']));
    $orders[] = $row;
}

echo json_encode([
    "status" => "success",
    "total_waiting" => count($orders),
    "orders" => $orders
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
