<?php

include '../../../sessions/session.php';
include 'report-helper.php';

$purchaseId = isset($_GET['purchase_id']) ? (int) $_GET['purchase_id'] : 0;
$detail = isset($_GET['detail']) && (int) $_GET['detail'] === 1;
$columnCount = $detail ? 12 : 7;

if ($purchaseId <= 0) {
    report_empty($columnCount, 'Pilih form belanja untuk menampilkan laporan pembelian.');
    exit;
}

$qPurchase = mysqli_query($conn, "
    SELECT p.id, p.date, p.form, p.receipt
    FROM purchases p
    WHERE p.id = $purchaseId
      AND p.deleted_at IS NULL
    LIMIT 1
");

if (!$qPurchase || mysqli_num_rows($qPurchase) === 0) {
    report_empty($columnCount, 'Form belanja tidak ditemukan.');
    exit;
}

$purchase = mysqli_fetch_assoc($qPurchase);

$total = 0;
$no = 1;

if ($detail) {
    $query = mysqli_query($conn, "
        SELECT
            pi.id,
            pi.product_id,
            pi.qty_buy,
            pi.price_unit,
            pi.price_buy,
            pi.invoice_no,
            pi.unit_buy,
            s.name AS supplier_name,
            p.code AS product_code,
            p.name AS product_name,
            p.unit AS product_unit
        FROM purchase_items pi
        JOIN products p ON pi.product_id = p.id
        LEFT JOIN suppliers s ON s.id = pi.supplier_id
        WHERE pi.purchase_id = $purchaseId
          AND pi.deleted_at IS NULL
          AND pi.qty_buy IS NOT NULL
        ORDER BY pi.id ASC
    ");

    if ($query) {
        while ($row = mysqli_fetch_assoc($query)) {
            $total += (float) $row['price_buy'];
            $receiptNo = !empty($purchase['receipt']) ? $purchase['receipt'] : '-';
            $unitShow = !empty($row['unit_buy']) ? $row['unit_buy'] : $row['product_unit'];
            ?>
            <tr>
                <td class="text-center"><?= $no++ ?></td>
                <td class="text-center"><?= report_date_id($purchase['date']) ?></td>
                <td class="text-center"><?= htmlspecialchars($receiptNo) ?></td>
                <td class="text-center"><?= htmlspecialchars($purchase['form']) ?></td>
                <td class="text-center"><?= htmlspecialchars((string) $row['invoice_no']) ?></td>
                <td class="text-center"><?= htmlspecialchars($row['supplier_name'] ? $row['supplier_name'] : '-') ?></td>
                <td class="text-center"><?= htmlspecialchars($row['product_code']) ?></td>
                <td class="text-center"><?= htmlspecialchars($row['product_name']) ?></td>
                <td class="text-center"><?= htmlspecialchars(strtoupper($unitShow)) ?></td>
                <td class="text-center"><?= (int) $row['qty_buy'] ?></td>
                <td class="text-center fw-semibold"><?= report_rp($row['price_buy']) ?></td>
                <td class="text-center"><?= report_rp($row['price_unit']) ?></td>
            </tr>
            <?php
        }
    }

    if (!$query || mysqli_num_rows($query) === 0) {
        report_empty($columnCount, 'Tidak ada item pada form belanja ini.');
    }
} else {
    $query = mysqli_query($conn, "
        SELECT
            COUNT(*) AS item_count,
            COALESCE(MAX(pi.invoice_no), '') AS invoice_no,
            COALESCE(MAX(s.name), '') AS supplier_name,
            COALESCE(SUM(pi.qty_stock), 0) AS total_stock,
            COALESCE(SUM(pi.price_buy), 0) AS total_payment
        FROM purchase_items pi
        LEFT JOIN suppliers s ON s.id = pi.supplier_id
        WHERE pi.purchase_id = $purchaseId
          AND pi.deleted_at IS NULL
          AND pi.qty_buy IS NOT NULL
    ");

    $summary = $query ? mysqli_fetch_assoc($query) : null;
    if ($summary && (int) $summary['item_count'] > 0) {
        $total = (float) $summary['total_payment'];
        ?>
        <tr>
            <td class="text-center"><?= report_date_id($purchase['date']) ?></td>
            <td class="text-center"><?= htmlspecialchars($purchase['receipt'] ?: '-') ?></td>
            <td class="text-center"><?= htmlspecialchars($purchase['form']) ?></td>
            <td class="text-center"><?= htmlspecialchars($summary['invoice_no'] ?: '-') ?></td>
            <td class="text-center"><?= htmlspecialchars($summary['supplier_name'] ?: '-') ?></td>
            <td class="text-center"><?= number_format((float) $summary['total_stock'], 0, ',', '.') ?></td>
            <td class="text-center fw-semibold"><?= report_rp($summary['total_payment']) ?></td>
        </tr>
        <?php
    } else {
        report_empty($columnCount, 'Tidak ada item pada form belanja ini.');
    }
}

report_foot($total);
