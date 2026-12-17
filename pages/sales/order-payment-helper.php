<?php

function order_payment_deduct_product_stock($conn, $productId, $quantity)
{
    $productId = (int) $productId;
    $quantity = (int) $quantity;
    if ($productId <= 0 || $quantity <= 0) return;

    $lock = $conn->prepare("SELECT id FROM products WHERE id = ? FOR UPDATE");
    if (!$lock) throw new Exception("Gagal mengunci produk");
    $lock->bind_param("i", $productId);
    if (!$lock->execute()) throw new Exception("Gagal mengunci produk");
    $product = $lock->get_result()->fetch_assoc();
    $lock->close();
    if (!$product) throw new Exception("Produk pesanan tidak ditemukan");

    $balance = $conn->prepare("
        SELECT COALESCE(SUM(qty), 0) AS available
        FROM sales_stock
        WHERE product_id = ?
    ");
    if (!$balance) throw new Exception("Gagal memeriksa stok produk");
    $balance->bind_param("i", $productId);
    if (!$balance->execute()) throw new Exception("Gagal memeriksa stok produk");
    $available = $balance->get_result()->fetch_assoc();
    $balance->close();

    $deduct = min($quantity, max(0, (int) ($available['available'] ?? 0)));
    if ($deduct <= 0) return;

    $sale = $conn->prepare("
        INSERT INTO sales_stock (product_id, qty, type)
        VALUES (?, ?, 'sale')
    ");
    if (!$sale) throw new Exception("Gagal mencatat pengurangan stok");
    $saleQty = -$deduct;
    $sale->bind_param("ii", $productId, $saleQty);
    if (!$sale->execute()) throw new Exception("Gagal mencatat pengurangan stok");
    $sale->close();
}

function order_payment_deduct_stock($conn, $orderId)
{
    $details = $conn->prepare("
        SELECT product_id, product_combo_id, qty
        FROM order_details
        WHERE order_id = ?
    ");
    if (!$details) throw new Exception("Gagal membaca detail pesanan");
    $details->bind_param("i", $orderId);
    if (!$details->execute()) throw new Exception("Gagal membaca detail pesanan");
    $result = $details->get_result();

    while ($row = $result->fetch_assoc()) {
        if ($row['product_id'] !== null) {
            order_payment_deduct_product_stock($conn, $row['product_id'], $row['qty']);
            continue;
        }

        $comboId = (int) $row['product_combo_id'];
        $comboQty = (int) $row['qty'];
        if ($comboId <= 0 || $comboQty <= 0) continue;

        $ingredients = $conn->prepare("
            SELECT product_id, COALESCE(qty, 1) AS qty
            FROM product_combo_items
            WHERE combo_id = ?
        ");
        if (!$ingredients) throw new Exception("Gagal membaca komposisi racikan");
        $ingredients->bind_param("i", $comboId);
        if (!$ingredients->execute()) throw new Exception("Gagal membaca komposisi racikan");
        $ingredientRows = $ingredients->get_result();

        while ($ingredient = $ingredientRows->fetch_assoc()) {
            $needed = max(1, (int) $ingredient['qty']) * $comboQty;
            order_payment_deduct_product_stock($conn, $ingredient['product_id'], $needed);
        }

        $ingredients->close();
    }

    $details->close();
}
