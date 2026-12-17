<?php
    include '../../sessions/session.php';
    require_once __DIR__ . '/order-payment-helper.php';
    header('Content-Type: application/json');

    if(!isset($_POST['order_id'])){
        echo json_encode(["status"=>"error","message"=>"ID pesanan tidak diterima"]);
        exit;
    }

    $order_id = (int)$_POST['order_id'];

    $conn->begin_transaction();

    try {

        // Kunci baris order supaya aman dari klik "Bayar" ganda
        $cek = mysqli_query($conn, "
            SELECT status_payment
            FROM orders
            WHERE id = $order_id
            LIMIT 1
            FOR UPDATE
        ");

        if(!$cek){
            throw new Exception("Gagal memeriksa status pesanan");
        }

        $order = $cek ? mysqli_fetch_assoc($cek) : null;

        if(!$order){
            throw new Exception("Order tidak ditemukan");
        }

        // Order yang sudah dibatalkan tidak boleh dibayar
        if($order['status_payment'] === 'cancelled'){
            throw new Exception("Order sudah dibatalkan");
        }

        // Sudah terbayar -> idempotent: jangan potong stok dua kali
        if($order['status_payment'] === 'paid'){
            $conn->commit();
            echo json_encode(["status"=>"success"]);
            exit;
        }

        order_payment_deduct_stock($conn, $order_id);

        // Update status_payment
        $stmt = $conn->prepare("UPDATE orders SET status_payment='paid' WHERE id=?");
        if(!$stmt){
            throw new Exception("Gagal menyiapkan pembaruan status pesanan");
        }
        $stmt->bind_param("i", $order_id);
        if(!$stmt->execute()){
            throw new Exception("Gagal memperbarui status pesanan");
        }
        $stmt->close();

        $conn->commit();

        echo json_encode(["status"=>"success"]);

    } catch(Exception $e){
        $conn->rollback();
        echo json_encode(["status"=>"error","message"=>$e->getMessage()]);
    }
