<?php
include '../../sessions/session.php';

header('Content-Type: application/json');

if (!in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Akses ditolak"]);
    exit;
}

$excludeOrderId = isset($_GET['exclude_order_id']) ? filter_var($_GET['exclude_order_id'], FILTER_VALIDATE_INT) : 0;
if ($excludeOrderId === false || $excludeOrderId < 0) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "ID pesanan tidak valid"]);
    exit;
}

$sql = "
    SELECT od.product_id, SUM(od.qty) AS reserved
    FROM order_details od
    JOIN orders o ON o.id = od.order_id
    JOIN products p ON p.id = od.product_id
    WHERE o.status_payment = 'waiting'
      AND od.product_id IS NOT NULL
      AND COALESCE(LOWER(p.category), '') <> 'additional'
";

if ($excludeOrderId > 0) {
    $sql .= " AND o.id <> ?";
}
$sql .= " GROUP BY od.product_id";

$query = $conn->prepare($sql);
if (!$query) {
    http_response_code(500);
    error_log("Gagal menyiapkan stok tertahan katalog: " . $conn->error);
    echo json_encode(["status" => "error", "message" => "Stok pesanan menunggu tidak dapat dimuat"]);
    exit;
}

if ($excludeOrderId > 0) {
    $query->bind_param("i", $excludeOrderId);
}
if (!$query->execute()) {
    http_response_code(500);
    error_log("Gagal memuat stok tertahan katalog: " . $query->error);
    echo json_encode(["status" => "error", "message" => "Stok pesanan menunggu tidak dapat dimuat"]);
    exit;
}

$result = $query->get_result();
$reservedStock = [];
while ($row = $result->fetch_assoc()) {
    $reservedStock[(string) (int) $row['product_id']] = (int) $row['reserved'];
}
$query->close();

echo json_encode([
    "status" => "success",
    "reserved_stock" => $reservedStock
]);
