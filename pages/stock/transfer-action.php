<?php
    include '../../sessions/session.php';

    header('Content-Type: application/json');

    $action = isset($_GET['action']) ? $_GET['action'] : '';

    if($action === 'approve'){
        try {

            $id = (int)$_POST['id'];

            if($id <= 0){
                throw new Exception("ID tidak valid");
            }

            if(!mysqli_begin_transaction($conn)){
                throw new Exception("Gagal memulai transaksi");
            }

            /* 🔥 1. AMBIL REQUEST + LOCK */
            $req = mysqli_query($conn,"
                SELECT * FROM stock_requests
                WHERE id = $id
                AND status = 'pending'
                LIMIT 1
                FOR UPDATE
            ");

            if(!$req){
                throw new Exception(mysqli_error($conn));
            }
            if(mysqli_num_rows($req) == 0){
                throw new Exception("Request tidak ditemukan / sudah diproses");
            }

            $approvalTimeResult = mysqli_query($conn, "SELECT NOW() AS approval_time");
            if(!$approvalTimeResult){
                throw new Exception(mysqli_error($conn));
            }
            $approvalTimeRow = mysqli_fetch_assoc($approvalTimeResult);
            if(!$approvalTimeRow || empty($approvalTimeRow['approval_time'])){
                throw new Exception("Waktu approval tidak dapat ditentukan");
            }
            $approvalTime = mysqli_real_escape_string($conn, $approvalTimeRow['approval_time']);

            /* 🔥 2. AMBIL SEMUA ITEM */
            $items = mysqli_query($conn,"
                SELECT product_id, qty
                FROM stock_request_items
                WHERE request_id = $id
                ORDER BY product_id ASC, id ASC
                FOR UPDATE
            ");

            if(!$items){
                throw new Exception(mysqli_error($conn));
            }
            if(mysqli_num_rows($items) == 0){
                throw new Exception("Request tidak memiliki item");
            }

            $requestedByProduct = [];
            while($it = mysqli_fetch_assoc($items)){
                $productId = (int)$it['product_id'];
                $qty = (int)$it['qty'];
                if($productId <= 0 || $qty <= 0){
                    throw new Exception("Produk atau qty request tidak valid");
                }
                $requestedByProduct[$productId][] = [
                    'qty' => $qty
                ];
            }
            ksort($requestedByProduct, SORT_NUMERIC);

            /* 🔥 3. PROSES SETIAP ITEM (FIFO) */
            foreach($requestedByProduct as $product_id => $requestItems){
                $qty = array_sum(array_column($requestItems, 'qty'));

                /* Lock stok sebelum menghitung jumlah yang dapat dipindahkan. */
                $fifo = mysqli_query($conn,"
                    SELECT pi.id, pi.remaining_qty, p.date
                    FROM purchase_items pi
                    JOIN purchases p ON p.id = pi.purchase_id
                    WHERE pi.product_id = $product_id
                    AND pi.remaining_qty > 0
                    AND pi.deleted_at IS NULL
                    ORDER BY p.date ASC, pi.id ASC
                    FOR UPDATE
                ");

                if(!$fifo){
                    throw new Exception(mysqli_error($conn));
                }

                $fifoRows = [];
                $stok = 0;
                while($row = mysqli_fetch_assoc($fifo)){
                    $row['remaining_qty'] = (int)$row['remaining_qty'];
                    $stok += $row['remaining_qty'];
                    $fifoRows[] = $row;
                }

                if($stok < $qty){
                    $product = mysqli_query($conn, "SELECT name FROM products WHERE id = $product_id LIMIT 1");
                    if(!$product){
                        throw new Exception(mysqli_error($conn));
                    }
                    $p = mysqli_fetch_assoc($product);
                    $name = !empty($p['name']) ? $p['name'] : 'Produk';
                    $shortage = $qty - $stok;
                    throw new Exception("$name: stok gudang " . number_format($stok) . ", request " . number_format($qty) . ", kurang " . number_format($shortage));
                }

                foreach($requestItems as $requestItem){
                    $remaining = $requestItem['qty'];

                    for($fifoIndex = 0; $fifoIndex < count($fifoRows) && $remaining > 0; $fifoIndex++){
                        $row = $fifoRows[$fifoIndex];
                        if($row['remaining_qty'] <= 0) continue;

                        $take = min($remaining, $row['remaining_qty']);

                        $update = mysqli_query($conn,"
                            UPDATE purchase_items
                            SET remaining_qty = remaining_qty - $take
                            WHERE id = {$row['id']}
                        ");

                        if(!$update){
                            throw new Exception(mysqli_error($conn));
                        }

                        $remaining -= $take;
                        $fifoRows[$fifoIndex]['remaining_qty'] -= $take;
                    }

                    if($remaining > 0){
                        throw new Exception("Stok berubah saat transfer diproses. Muat ulang request dan coba lagi.");
                    }

                    /* CATAT MOVEMENT KE SALES STOCK (ledger) */
                    $log = mysqli_query($conn,"
                        INSERT INTO sales_stock (product_id, qty, type, created_at)
                        VALUES ($product_id, {$requestItem['qty']}, 'transfer', '$approvalTime')
                    ");

                    if(!$log){
                        throw new Exception(mysqli_error($conn));
                    }
                }
            }

            /* 🔥 4. UPDATE STATUS REQUEST */
            $statusUpdated = mysqli_query($conn,"
                UPDATE stock_requests
                SET status = 'approved',
                    approved_by = ".(int)$_SESSION['user_id'].",
                    approved_at = '$approvalTime'
                WHERE id = $id
            ");
            if(!$statusUpdated || mysqli_affected_rows($conn) !== 1){
                throw new Exception(mysqli_error($conn) ?: "Status request gagal diperbarui");
            }

            mysqli_commit($conn);

            echo json_encode([
                "status" => "success",
                "msg" => "Request berhasil di-ACC & stok dipindahkan"
            ]);
            exit;

        } catch (Exception $e){

            mysqli_rollback($conn);

            echo json_encode([
                "status" => "error",
                "msg" => $e->getMessage()
            ]);
            exit;
        }
    }

    if($action === 'reject'){

        try {

            $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

            if($id <= 0){
                echo json_encode([
                    "status"=>"error",
                    "msg"=>"ID tidak valid"
                ]);
                exit;
            }

            /* 🔥 cek dulu datanya */
            $cek = mysqli_query($conn,"
                SELECT id FROM stock_requests
                WHERE id=$id AND status='pending'
            ");

            if(mysqli_num_rows($cek) == 0){
                echo json_encode([
                    "status"=>"error",
                    "msg"=>"Data tidak ditemukan / sudah diproses"
                ]);
                exit;
            }

            /* 🔥 update */
            $update = mysqli_query($conn,"
                UPDATE stock_requests
                SET status = 'rejected',
                    approved_by = ".(int)$_SESSION['user_id'].",
                    approved_at = NOW()
                WHERE id=$id
            ");

            if(!$update){
                throw new Exception(mysqli_error($conn));
            }

            echo json_encode([
                "status"=>"success",
                "msg"=>"Request berhasil ditolak"
            ]);
            exit;

        } catch (Exception $e){

            echo json_encode([
                "status" => "error",
                "msg" => $e->getMessage()
            ]);
            exit;
        }
    }