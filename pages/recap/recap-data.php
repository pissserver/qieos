<?php

include '../../sessions/session.php';
include __DIR__ . '/recap-data-helper.php';

header('Content-Type: application/json');

try {
    $tab = isset($_GET['tab']) ? strtolower(trim((string) $_GET['tab'])) : '';
    $firstDate = isset($_GET['first_date']) ? (string) $_GET['first_date'] : '';
    $lastDate = isset($_GET['last_date']) ? (string) $_GET['last_date'] : '';

    if (!in_array($tab, ['sales', 'tenant'], true)) {
        throw new InvalidArgumentException('Tab rekap tidak valid.');
    }
    if (!recap_valid_date($firstDate) || !recap_valid_date($lastDate)) {
        throw new InvalidArgumentException('Rentang tanggal tidak valid.');
    }
    if ($firstDate > $lastDate) {
        throw new InvalidArgumentException('Tanggal awal tidak boleh lebih besar dari tanggal akhir.');
    }

    if ($tab === 'sales') {
        if (!in_array(($user['role'] ?? ''), ['developer', 'administrator', 'staff kasir'], true)) {
            throw new RuntimeException('Rekap penjualan tidak tersedia untuk role ini.');
        }
        $data = recap_sales_data($conn, $firstDate, $lastDate);
    } else {
        $type = isset($_GET['type']) ? strtolower(trim((string) $_GET['type'])) : 'all';
        if (!in_array($type, ['tenant', 'utility', 'all'], true)) {
            throw new InvalidArgumentException('Jenis pembayaran tidak valid.');
        }
        $data = recap_tenant_data($conn, $firstDate, $lastDate, $type);
    }

    echo json_encode([
        'status' => 'success',
        'tab' => $tab,
        'first_date' => $firstDate,
        'last_date' => $lastDate,
        'summary' => $data['summary'],
        'rows' => $data['rows']
    ], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'msg' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'msg' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    error_log('[QIEOS RECAP DATA] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'msg' => 'Data rekap gagal dimuat.'
    ], JSON_UNESCAPED_UNICODE);
}
