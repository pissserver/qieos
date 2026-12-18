<?php

function recap_valid_date($value)
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

function recap_sales_data($conn, $firstDate, $lastDate)
{
    $first = mysqli_real_escape_string($conn, $firstDate);
    $last = mysqli_real_escape_string($conn, $lastDate);

    $rows = [];
    $normalQuery = mysqli_query($conn, "
        SELECT
            p.id AS item_id,
            p.name AS item_name,
            COALESCE(p.code, '') AS item_code,
            0 AS is_combo,
            COALESCE(SUM(od.qty), 0) AS qty,
            COALESCE(SUM(od.subtotal), 0) AS nominal,
            GROUP_CONCAT(DISTINCT COALESCE(NULLIF(u.fullname, ''), u.username, '-')
                ORDER BY COALESCE(NULLIF(u.fullname, ''), u.username, '-')
                SEPARATOR ', ') AS cashier_names
        FROM order_details od
        JOIN orders o ON o.id = od.order_id
        JOIN products p ON p.id = od.product_id
        LEFT JOIN users u ON u.id = o.staff_id
        WHERE o.status_payment = 'paid'
          AND DATE(o.tanggal) BETWEEN '$first' AND '$last'
          AND od.product_combo_id IS NULL
        GROUP BY p.id, p.name, p.code
    ");

    if (!$normalQuery) {
        throw new Exception('Gagal memuat data produk: ' . mysqli_error($conn));
    }

    while ($row = mysqli_fetch_assoc($normalQuery)) {
        $rows[] = [
            'item_id' => (int) $row['item_id'],
            'item_name' => $row['item_name'],
            'item_code' => $row['item_code'],
            'is_combo' => false,
            'qty' => (int) $row['qty'],
            'nominal' => (float) $row['nominal'],
            'cashier_names' => $row['cashier_names'] ?: '-'
        ];
    }

    $comboQuery = mysqli_query($conn, "
        SELECT
            combo_id AS item_id,
            combo_name AS item_name,
            0 AS is_combo,
            COALESCE(SUM(combo_qty), 0) AS qty,
            COALESCE(SUM(combo_nominal), 0) AS nominal,
            GROUP_CONCAT(DISTINCT cashier_name
                ORDER BY cashier_name
                SEPARATOR ', ') AS cashier_names
        FROM (
            SELECT
                o.id AS order_id,
                pc.id AS combo_id,
                pc.name AS combo_name,
                MIN(FLOOR(od.qty / COALESCE(NULLIF(pci.qty, 0), 1))) AS combo_qty,
                SUM(od.subtotal) AS combo_nominal,
                COALESCE(NULLIF(u.fullname, ''), u.username, '-') AS cashier_name
            FROM order_details od
            JOIN orders o ON o.id = od.order_id
            JOIN product_combos pc ON pc.id = od.product_combo_id
            LEFT JOIN product_combo_items pci
                ON pci.combo_id = od.product_combo_id
               AND pci.product_id = od.product_id
            LEFT JOIN users u ON u.id = o.staff_id
            WHERE o.status_payment = 'paid'
              AND DATE(o.tanggal) BETWEEN '$first' AND '$last'
              AND od.product_combo_id IS NOT NULL
            GROUP BY o.id, pc.id, pc.name,
                     COALESCE(NULLIF(u.fullname, ''), u.username, '-')
        ) combo_orders
        GROUP BY combo_id, combo_name
    ");

    if (!$comboQuery) {
        throw new Exception('Gagal memuat data racikan: ' . mysqli_error($conn));
    }

    while ($row = mysqli_fetch_assoc($comboQuery)) {
        $rows[] = [
            'item_id' => (int) $row['item_id'],
            'item_name' => $row['item_name'],
            'item_code' => '',
            'is_combo' => true,
            'qty' => (int) $row['qty'],
            'nominal' => (float) $row['nominal'],
            'cashier_names' => $row['cashier_names'] ?: '-'
        ];
    }

    usort($rows, function ($a, $b) {
        if ($a['nominal'] === $b['nominal']) {
            return strcasecmp($a['item_name'], $b['item_name']);
        }
        return $a['nominal'] > $b['nominal'] ? -1 : 1;
    });

    $totalQty = 0;
    $totalNominal = 0;
    foreach ($rows as &$row) {
        $row['price'] = $row['qty'] > 0 ? $row['nominal'] / $row['qty'] : 0;
        $totalQty += $row['qty'];
        $totalNominal += $row['nominal'];
    }
    unset($row);

    $orderQuery = mysqli_query($conn, "
        SELECT COUNT(*) AS total
        FROM orders
        WHERE status_payment = 'paid'
          AND DATE(tanggal) BETWEEN '$first' AND '$last'
    ");
    if (!$orderQuery) {
        throw new Exception('Gagal memuat jumlah pesanan: ' . mysqli_error($conn));
    }
    $orderCount = (int) mysqli_fetch_assoc($orderQuery)['total'];

    return [
        'rows' => $rows,
        'summary' => [
            'nominal' => $totalNominal,
            'qty' => $totalQty,
            'item_count' => count($rows),
            'order_count' => $orderCount
        ]
    ];
}

function recap_tenant_data($conn, $firstDate, $lastDate, $type)
{
    $first = mysqli_real_escape_string($conn, $firstDate);
    $last = mysqli_real_escape_string($conn, $lastDate);
    $tables = [];

    if ($type === 'tenant' || $type === 'all') {
        $tables[] = [
            'name' => 'tenant_payments',
            'label' => 'Tenant',
            'key' => 'tenant'
        ];
    }
    if ($type === 'utility' || $type === 'all') {
        $tables[] = [
            'name' => 'utility_payments',
            'label' => 'Air & Listrik',
            'key' => 'utility'
        ];
    }

    $rows = [];
    foreach ($tables as $table) {
        $query = mysqli_query($conn, "
            SELECT
                p.id,
                p.cost_payment,
                p.payment_date,
                p.status,
                COALESCE(t.tenant_name, '-') AS tenant_name,
                COALESCE(NULLIF(u.fullname, ''), u.username, '-') AS cashier_name
            FROM {$table['name']} p
            LEFT JOIN tenants t ON t.id = p.tenant_id
            LEFT JOIN users u ON u.id = p.staff_id
            WHERE p.status = 'paid'
              AND DATE(p.payment_date) BETWEEN '$first' AND '$last'
            ORDER BY p.payment_date DESC, p.id DESC
        ");

        if (!$query) {
            throw new Exception('Gagal memuat pembayaran ' . strtolower($table['label']) . ': ' . mysqli_error($conn));
        }

        while ($row = mysqli_fetch_assoc($query)) {
            $rows[] = [
                'id' => (int) $row['id'],
                'tenant_name' => $row['tenant_name'],
                'cashier_name' => $row['cashier_name'],
                'payment_date' => $row['payment_date'],
                'nominal' => (float) $row['cost_payment'],
                'payment_type' => $table['key'],
                'payment_type_label' => $table['label']
            ];
        }
    }

    usort($rows, function ($a, $b) {
        $dateCompare = strcmp($b['payment_date'], $a['payment_date']);
        return $dateCompare !== 0 ? $dateCompare : $b['id'] <=> $a['id'];
    });

    $totalNominal = 0;
    foreach ($rows as $row) {
        $totalNominal += $row['nominal'];
    }

    return [
        'rows' => $rows,
        'summary' => [
            'nominal' => $totalNominal,
            'payment_count' => count($rows),
            'average' => count($rows) > 0 ? $totalNominal / count($rows) : 0
        ]
    ];
}
