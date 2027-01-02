<?php
include '../../sessions/session.php';

header('Content-Type: application/json');

if (!in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Akses ditolak"]);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];
$orderId = isset($data['order_id']) ? (int) $data['order_id'] : 0;
$items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];

if ($orderId <= 0 || count($items) === 0 || count($items) > 100) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Data item pesanan tidak valid"]);
    exit;
}

$conn->begin_transaction();

try {
    $orderStmt = $conn->prepare("SELECT status_payment FROM orders WHERE id = ? FOR UPDATE");
    if (!$orderStmt) throw new Exception("Gagal memeriksa pesanan");
    $orderStmt->bind_param("i", $orderId);
    if (!$orderStmt->execute()) throw new Exception("Gagal memeriksa pesanan");
    $order = $orderStmt->get_result()->fetch_assoc();
    $orderStmt->close();

    if (!$order) throw new Exception("Pesanan tidak ditemukan");
    if ($order['status_payment'] !== 'waiting') throw new Exception("Hanya pesanan waiting yang dapat diubah");

    $customerStmt = $conn->prepare("
        SELECT customer_id
        FROM order_details
        WHERE order_id = ? AND customer_id IS NOT NULL
        LIMIT 1
    ");
    if (!$customerStmt) throw new Exception("Gagal membaca data customer");
    $customerStmt->bind_param("i", $orderId);
    if (!$customerStmt->execute()) throw new Exception("Gagal membaca data customer");
    $customer = $customerStmt->get_result()->fetch_assoc();
    $customerStmt->close();
    $customerId = $customer ? (int) $customer['customer_id'] : null;
    if (array_key_exists('customer_id', $data)) {
        if ($data['customer_id'] === null || $data['customer_id'] === '') {
            $customerId = null;
        } else {
            $requestedCustomerId = filter_var($data['customer_id'], FILTER_VALIDATE_INT);
            if ($requestedCustomerId === false || $requestedCustomerId <= 0) {
                throw new Exception("Customer tidak valid");
            }
            if ($requestedCustomerId !== $customerId) {
                $activeCustomerStmt = $conn->prepare("SELECT id FROM customers WHERE id = ? AND deleted_at IS NULL");
                if (!$activeCustomerStmt) throw new Exception("Gagal memeriksa customer");
                $activeCustomerStmt->bind_param("i", $requestedCustomerId);
                if (!$activeCustomerStmt->execute()) throw new Exception("Gagal memeriksa customer");
                $activeCustomer = $activeCustomerStmt->get_result()->fetch_assoc();
                $activeCustomerStmt->close();
                if (!$activeCustomer) throw new Exception("Customer tidak ditemukan atau sudah tidak aktif");
                $customerId = (int) $activeCustomer['id'];
            }
        }
    }

    $normalized = [];
    foreach ($items as $item) {
        $type = isset($item['type']) ? $item['type'] : '';
        $itemId = isset($item['id']) ? (int) $item['id'] : 0;
        $quantity = isset($item['qty']) ? (int) $item['qty'] : 0;

        if (!in_array($type, ['product', 'combo'], true) || $itemId <= 0 || $quantity < 1 || $quantity > 999) {
            throw new Exception("Item atau jumlah pesanan tidak valid");
        }

        $key = $type . ':' . $itemId;
        if (!isset($normalized[$key])) {
            $normalized[$key] = ['type' => $type, 'id' => $itemId, 'qty' => 0];
        }
        $normalized[$key]['qty'] += $quantity;
        if ($normalized[$key]['qty'] > 999) throw new Exception("Jumlah item melebihi batas");
    }

    $detailRows = [];
    $total = 0;
    foreach ($normalized as $item) {
        $quantity = $item['qty'];

        if ($item['type'] === 'product') {
            $productStmt = $conn->prepare("
                SELECT id, sell_price
                FROM products
                WHERE id = ? AND deleted_at IS NULL
                  AND (catalog = 'active' OR category = 'additional')
            ");
            if (!$productStmt) throw new Exception("Gagal memeriksa produk");
            $productStmt->bind_param("i", $item['id']);
            if (!$productStmt->execute()) throw new Exception("Gagal memeriksa produk");
            $product = $productStmt->get_result()->fetch_assoc();
            $productStmt->close();
            if (!$product) throw new Exception("Produk tidak lagi tersedia di katalog");

            $price = (int) round((float) $product['sell_price']);
            $subtotal = $price * $quantity;
            $detailRows[] = [
                'product_id' => $item['id'],
                'combo_id' => null,
                'qty' => $quantity,
                'price' => $price,
                'subtotal' => $subtotal,
            ];
            $total += $subtotal;
            continue;
        }

        $comboStmt = $conn->prepare("
            SELECT pci.product_id, pci.qty, pci.price, p.id AS available_product_id
            FROM product_combo_items pci
            JOIN product_combos pc ON pc.id = pci.combo_id AND pc.deleted_at IS NULL
            LEFT JOIN products p ON p.id = pci.product_id AND p.deleted_at IS NULL
            WHERE pci.combo_id = ?
        ");
        if (!$comboStmt) throw new Exception("Gagal membaca racikan");
        $comboStmt->bind_param("i", $item['id']);
        if (!$comboStmt->execute()) throw new Exception("Gagal membaca racikan");
        $ingredients = $comboStmt->get_result();
        $ingredientCount = 0;

        while ($ingredient = $ingredients->fetch_assoc()) {
            if ($ingredient['available_product_id'] === null) {
                throw new Exception("Produk bahan racikan tidak lagi tersedia");
            }
            $productId = (int) $ingredient['product_id'];
            $ingredientQty = max(1, (int) $ingredient['qty']) * $quantity;
            $price = (int) round((float) $ingredient['price']);
            $subtotal = $price * $ingredientQty;
            $detailRows[] = [
                'product_id' => $productId,
                'combo_id' => $item['id'],
                'qty' => $ingredientQty,
                'price' => $price,
                'subtotal' => $subtotal,
            ];
            $total += $subtotal;
            $ingredientCount++;
        }
        $comboStmt->close();
        if ($ingredientCount === 0) throw new Exception("Racikan tidak lagi tersedia");
    }
    if ($total > 2147483647) throw new Exception("Total pesanan melebihi batas");

    $deleteStmt = $conn->prepare("DELETE FROM order_details WHERE order_id = ?");
    if (!$deleteStmt) throw new Exception("Gagal memperbarui detail pesanan");
    $deleteStmt->bind_param("i", $orderId);
    if (!$deleteStmt->execute()) throw new Exception("Gagal memperbarui detail pesanan");
    $deleteStmt->close();

    $insertStmt = $conn->prepare("
        INSERT INTO order_details (order_id, product_id, product_combo_id, customer_id, qty, price, subtotal)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    if (!$insertStmt) throw new Exception("Gagal menyiapkan detail pesanan");
    foreach ($detailRows as $row) {
        $productId = $row['product_id'];
        $comboId = $row['combo_id'];
        $quantity = $row['qty'];
        $price = $row['price'];
        $subtotal = $row['subtotal'];
        $insertStmt->bind_param("iiiiiii", $orderId, $productId, $comboId, $customerId, $quantity, $price, $subtotal);
        if (!$insertStmt->execute()) throw new Exception("Gagal menyimpan detail pesanan");
    }
    $insertStmt->close();

    $updateStmt = $conn->prepare("UPDATE orders SET total = ? WHERE id = ? AND status_payment = 'waiting'");
    if (!$updateStmt) throw new Exception("Gagal memperbarui total pesanan");
    $updateStmt->bind_param("ii", $total, $orderId);
    if (!$updateStmt->execute()) throw new Exception("Gagal memperbarui total pesanan");
    $updateStmt->close();

    $conn->commit();
    echo json_encode(["status" => "success", "total" => $total]);
} catch (Exception $error) {
    $conn->rollback();
    error_log("Gagal mengubah pesanan waiting #{$orderId}: " . $error->getMessage());
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => $error->getMessage()]);
}
