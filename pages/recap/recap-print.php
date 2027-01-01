<?php

include '../../sessions/session.php';
include __DIR__ . '/recap-data-helper.php';

if (!in_array(($user['role'] ?? ''), ['developer', 'staff kasir'], true)) {
    http_response_code(403);
    echo 'Rekap penjualan tidak tersedia untuk role ini.';
    exit;
}

$firstDate = isset($_GET['first_date']) ? (string) $_GET['first_date'] : '';
$lastDate = isset($_GET['last_date']) ? (string) $_GET['last_date'] : '';

if (!recap_valid_date($firstDate) || !recap_valid_date($lastDate) || $firstDate > $lastDate) {
    http_response_code(422);
    echo 'Rentang tanggal tidak valid.';
    exit;
}

try {
    $data = recap_sales_data($conn, $firstDate, $lastDate);
} catch (Exception $e) {
    error_log('[QIEOS RECAP PRINT] ' . $e->getMessage());
    http_response_code(500);
    echo 'Data rekap gagal dimuat.';
    exit;
}

function recap_print_date($date)
{
    if (!$date) return '-';
    $timestamp = strtotime($date);
    return $timestamp ? date('d M Y', $timestamp) : '-';
}

function recap_print_rp($value)
{
    return 'Rp ' . number_format((float) $value, 0, ',', '.');
}

function recap_print_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

?>

<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Rekap Penjualan - Qieos</title>
    <link rel="icon" sizes="120x120" href="../../assets/img/brand/qieos2.png">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/recap-print.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/recap-print.css'); ?>">
</head>
<body>
<main class="print-recap">
    <header class="print-header">
        <div class="print-brand">QIEOS</div>
        <div class="print-title">REKAP PENJUALAN</div>
        <div class="print-period"><?= recap_print_escape(recap_print_date($firstDate)) ?> — <?= recap_print_escape(recap_print_date($lastDate)) ?></div>
    </header>

    <section class="print-summary">
        <div>
            <span>Total Nominal</span>
            <strong><?= recap_print_escape(recap_print_rp($data['summary']['nominal'])) ?></strong>
        </div>
        <div>
            <span>Total Qty</span>
            <strong><?= number_format($data['summary']['qty'], 0, ',', '.') ?></strong>
        </div>
    </section>

    <section class="print-meta">
        <span>Produk / Racikan: <?= number_format($data['summary']['item_count'], 0, ',', '.') ?></span>
        <span>Pesanan: <?= number_format($data['summary']['order_count'], 0, ',', '.') ?></span>
    </section>

    <table class="print-table">
        <thead>
            <tr>
                <th>Produk</th>
                <th class="c">Qty</th>
                <th class="r">Harga</th>
                <th class="r">Nominal</th>
            </tr>
        </thead>
        <tbody>
        <?php if(empty($data['rows'])): ?>
            <tr>
                <td colspan="4" class="print-empty">Tidak ada penjualan pada periode ini.</td>
            </tr>
        <?php else: ?>
            <?php foreach($data['rows'] as $row): ?>
            <tr>
                <td>
                    <strong><?= recap_print_escape($row['item_name']) ?></strong>
                    <small>
                        <?= $row['is_combo'] ? 'Racikan' : recap_print_escape($row['item_code'] ?: 'Produk') ?>
                        · Kasir: <?= recap_print_escape($row['cashier_names'] ?: '-') ?>
                    </small>
                </td>
                <td class="c"><?= number_format($row['qty'], 0, ',', '.') ?></td>
                <td class="r"><?= recap_print_escape(recap_print_rp($row['price'])) ?></td>
                <td class="r"><strong><?= recap_print_escape(recap_print_rp($row['nominal'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <footer class="print-footer">
        <span>Dicetak <?= recap_print_escape(date('d M Y · H:i')) ?></span>
        <strong>QIEOS POS Management System</strong>
    </footer>
</main>

<script>
window.addEventListener('load', function(){
    window.setTimeout(function(){ window.print(); }, 350);
});
</script>
</body>
</html>
