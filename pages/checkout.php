<?php
    include '../sessions/session.php';
    require_once __DIR__ . '/sales/order-payment-helper.php';
    header('Content-Type: application/json');

    $data = json_decode(file_get_contents("php://input"), true);

    if(!$data || !isset($data['cart']) || !is_array($data['cart']) || count($data['cart']) === 0){
        echo json_encode(["status"=>"error","message"=>"Data kosong"]);
        exit;
    }

    $isDebt = isset($data['payment_type']) && $data['payment_type'] === 'debt';

    // Customer opsional. Null / kosong = pesanan tanpa nama customer.
    $customerId = isset($data['customer_id']) && $data['customer_id'] !== '' && $data['customer_id'] !== null
        ? (int)$data['customer_id']
        : null;

    if($customerId !== null){
        $customerCheck = $conn->prepare("SELECT id FROM customers WHERE id = ? AND deleted_at IS NULL");
        if (!$customerCheck) {
            echo json_encode(["status"=>"error","message"=>"Gagal memeriksa customer"]);
            exit;
        }
        $customerCheck->bind_param("i", $customerId);
        if (!$customerCheck->execute()) {
            echo json_encode(["status"=>"error","message"=>"Gagal memeriksa customer"]);
            exit;
        }
        if ($customerCheck->get_result()->num_rows === 0) $customerId = null;
        $customerCheck->close();
    }

    // hitung total
    $total = 0;
    foreach($data['cart'] as $item){
        $total += $item['price'] * $item['qty'];
    }

    $conn->begin_transaction();

    try {
        // Generate code unik untuk pesanan.
        $dateCode = date('Ymd');
        $q = $conn->query("
            SELECT code
            FROM orders
            WHERE DATE(tanggal)=CURDATE()
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ");
        if (!$q) throw new Exception("Gagal membuat kode pesanan");

        $last = $q->fetch_assoc();
        $nextNumber = $last ? (int) substr($last['code'], -5) + 1 : 1;
        $code = $dateCode . '-' . str_pad($nextNumber, 5, '0', STR_PAD_LEFT);

        $stmt = $conn->prepare("
            INSERT INTO orders (staff_id, code, tanggal, total, status_payment)
            VALUES (?, ?, NOW(), ?, 'waiting')
        ");
        if (!$stmt) throw new Exception("Gagal membuat pesanan");
        $staffId = (int) $_SESSION['user_id'];
        $stmt->bind_param("iss", $staffId, $code, $total);
        if (!$stmt->execute()) throw new Exception("Gagal membuat pesanan");
        $order_id = $stmt->insert_id;
        $stmt->close();

        $stmt_detail = $conn->prepare("
            INSERT INTO order_details (order_id, product_id, product_combo_id, customer_id, qty, price, subtotal)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        if (!$stmt_detail) throw new Exception("Gagal menyimpan detail pesanan");

        foreach($data['cart'] as $item){
            $isCombo = !empty($item['type']) && $item['type'] === 'combo';

            if($isCombo){
                $comboId  = (int)ltrim((string)$item['id'], 'c');
                $comboQty = (int)$item['qty'];
                $ingredientStmt = $conn->prepare("
                    SELECT product_id, qty, price
                    FROM product_combo_items
                    WHERE combo_id = ?
                ");
                if (!$ingredientStmt) throw new Exception("Gagal membaca komposisi racikan");
                $ingredientStmt->bind_param("i", $comboId);
                if (!$ingredientStmt->execute()) throw new Exception("Gagal membaca komposisi racikan");
                $ingredients = $ingredientStmt->get_result();

                while($ing = $ingredients->fetch_assoc()){
                    $prodId   = (int)$ing['product_id'];
                    $qty      = max(1, (int)$ing['qty']) * $comboQty;
                    $price    = (int)$ing['price'];
                    $subtotal = $price * $qty;
                    $stmt_detail->bind_param("iiiiiii", $order_id, $prodId, $comboId, $customerId, $qty, $price, $subtotal);
                    if (!$stmt_detail->execute()) throw new Exception("Gagal menyimpan detail pesanan");
                }

                $ingredientStmt->close();
                continue;
            }

            $prodId   = (int)$item['id'];
            $qty      = (int)$item['qty'];
            $price    = (int)$item['price'];
            $subtotal = $price * $qty;
            $comboId = null;
            $stmt_detail->bind_param("iiiiiii", $order_id, $prodId, $comboId, $customerId, $qty, $price, $subtotal);
            if (!$stmt_detail->execute()) throw new Exception("Gagal menyimpan detail pesanan");
        }
        $stmt_detail->close();

        if (!$isDebt) {
            order_payment_deduct_stock($conn, $order_id);

            $paid = $conn->prepare("UPDATE orders SET status_payment='paid' WHERE id=?");
            if (!$paid) throw new Exception("Gagal memperbarui status pembayaran");
            $paid->bind_param("i", $order_id);
            if (!$paid->execute()) throw new Exception("Gagal memperbarui status pembayaran");
            $paid->close();
        }

        $conn->commit();
        $_SESSION['success_message'] = $isDebt ? "Pesanan berhasil dibuat dengan status menunggu pembayaran" : "Pesanan berhasil dibuat dan terbayar";
        echo json_encode([
            "status" => "success",
            "order_id" => $order_id,
            "order_code" => $code,
            "total" => (int) $total,
            "payment_status" => $isDebt ? "waiting" : "paid"
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        error_log("Checkout gagal: " . $e->getMessage());
        echo json_encode(["status"=>"error", "message"=>"Gagal membuat pesanan. Silakan coba lagi."]);
    }
    