<?php
include '../../sessions/session.php';

header('Content-Type: application/json');

if ($user['role'] !== 'staff kasir') {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Akses ditolak"]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "error", "message" => "Metode tidak diizinkan"]);
    exit;
}

$orderId = isset($_POST['order_id']) && is_scalar($_POST['order_id'])
    ? filter_var((string) $_POST['order_id'], FILTER_VALIDATE_INT)
    : false;
if ($orderId === false || $orderId <= 0) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "ID pesanan tidak valid"]);
    exit;
}

$conn->begin_transaction();

try {
    $orderStmt = $conn->prepare("SELECT status_payment FROM orders WHERE id = ? FOR UPDATE");
    if (!$orderStmt) {
        throw new Exception("Gagal memeriksa pesanan");
    }
    $orderStmt->bind_param("i", $orderId);
    if (!$orderStmt->execute()) {
        throw new Exception("Gagal memeriksa pesanan");
    }
    $order = $orderStmt->get_result()->fetch_assoc();
    $orderStmt->close();

    if (!$order) {
        throw new Exception("Pesanan tidak ditemukan");
    }
    if ($order['status_payment'] !== 'waiting') {
        throw new Exception("Hanya pesanan menunggu yang dapat dihapus");
    }

    $detailsStmt = $conn->prepare("DELETE FROM order_details WHERE order_id = ?");
    if (!$detailsStmt) {
        throw new Exception("Gagal menyiapkan penghapusan item pesanan");
    }
    $detailsStmt->bind_param("i", $orderId);
    if (!$detailsStmt->execute()) {
        throw new Exception("Gagal menghapus item pesanan");
    }
    $detailsStmt->close();

    $deleteStmt = $conn->prepare("DELETE FROM orders WHERE id = ? AND status_payment = 'waiting'");
    if (!$deleteStmt) {
        throw new Exception("Gagal menyiapkan penghapusan pesanan");
    }
    $deleteStmt->bind_param("i", $orderId);
    if (!$deleteStmt->execute() || $deleteStmt->affected_rows !== 1) {
        throw new Exception("Pesanan sudah berubah atau tidak dapat dihapus");
    }
    $deleteStmt->close();

    $conn->commit();
    echo json_encode(["status" => "success"]);
} catch (Exception $error) {
    $conn->rollback();
    error_log("Gagal menghapus pesanan waiting #{$orderId}: " . $error->getMessage());
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => $error->getMessage()]);
}
