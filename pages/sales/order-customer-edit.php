<?php
    include '../../sessions/session.php';

    header('Content-Type: application/json');

    if (!isset($_POST['order_id'])) {
        echo json_encode(["status" => "error", "message" => "ID pesanan tidak diterima"]);
        exit;
    }

    $order_id = (int)$_POST['order_id'];

    // customer_id kosong / "null" / "0" = HAPUS nama customer
    $raw = isset($_POST['customer_id']) ? trim((string)$_POST['customer_id']) : '';
    $customer_id = ($raw === '' || $raw === 'null' || $raw === '0') ? null : (int)$raw;

    $conn->begin_transaction();

    try {
        // Lock the order while checking its state so a paid order cannot be edited.
        $cek = $conn->prepare("SELECT id FROM orders WHERE id=? AND status_payment='waiting' FOR UPDATE");
        if (!$cek) {
            throw new Exception("Gagal memeriksa pesanan");
        }
        $cek->bind_param("i", $order_id);
        if (!$cek->execute()) {
            throw new Exception("Gagal memeriksa pesanan");
        }
        $res = $cek->get_result();
        if (!$res || $res->num_rows === 0) {
            throw new Exception("Pesanan tidak ditemukan atau sudah terbayar");
        }

        // Validasi customer masih ada & tidak soft-deleted
        if ($customer_id !== null) {
            $v = $conn->prepare("SELECT id FROM customers WHERE id=? AND deleted_at IS NULL");
            if (!$v) {
                throw new Exception("Gagal memeriksa customer");
            }
            $v->bind_param("i", $customer_id);
            if (!$v->execute()) {
                throw new Exception("Gagal memeriksa customer");
            }
            $vres = $v->get_result();
            if (!$vres || $vres->num_rows === 0) {
                throw new Exception("Customer tidak ditemukan");
            }
        }

        // Semua baris detail pesanan ikut di-update (kolomnya per item)
        $stmt = $conn->prepare("UPDATE order_details SET customer_id=? WHERE order_id=?");
        if (!$stmt) {
            throw new Exception("Gagal menyiapkan pembaruan customer");
        }
        $stmt->bind_param("ii", $customer_id, $order_id);
        if (!$stmt->execute()) {
            throw new Exception("Gagal menyimpan data customer");
        }

        $name = null;
        if ($customer_id !== null) {
            $n = $conn->prepare("SELECT name FROM customers WHERE id=?");
            if (!$n) {
                throw new Exception("Gagal membaca nama customer");
            }
            $n->bind_param("i", $customer_id);
            if (!$n->execute()) {
                throw new Exception("Gagal membaca nama customer");
            }
            $nres = $n->get_result();
            $name = ($nres && $nres->num_rows > 0) ? $nres->fetch_assoc()['name'] : null;
        }

        $conn->commit();
        echo json_encode([
            "status"        => "success",
            "customer_id"   => $customer_id,
            "customer_name" => $name,
        ]);
    } catch (Exception $error) {
        $conn->rollback();
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => $error->getMessage()]);
    }
