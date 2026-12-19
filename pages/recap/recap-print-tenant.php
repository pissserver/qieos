<?php

include '../../sessions/session.php';
include __DIR__ . '/recap-data-helper.php';

$firstDate = isset($_GET['first_date']) ? (string) $_GET['first_date'] : '';
$lastDate = isset($_GET['last_date']) ? (string) $_GET['last_date'] : '';
$type = isset($_GET['type']) ? strtolower((string) $_GET['type']) : 'all';

if (!recap_valid_date($firstDate) || !recap_valid_date($lastDate) || $firstDate > $lastDate ||
    !in_array($type, ['tenant', 'utility', 'all'], true)) {
    http_response_code(422);
    echo 'Parameter rekap tidak valid.';
    exit;
}

try {
    $data = recap_tenant_data($conn, $firstDate, $lastDate, $type);
} catch (Exception $e) {
    error_log('[QIEOS RECAP TENANT PRINT] ' . $e->getMessage());
    http_response_code(500);
    echo 'Data rekap gagal dimuat.';
    exit;
}

function recap_tenant_print_date($date)
{
    if (!$date) return '-';
    $timestamp = strtotime($date);
    return $timestamp ? date('d M Y', $timestamp) : '-';
}

function recap_tenant_print_rp($value)
{
    return 'Rp ' . number_format((float) $value, 0, ',', '.');
}

function recap_tenant_print_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$title = $type === 'tenant' ? 'TENANT' : ($type === 'utility' ? 'AIR & LISTRIK' : 'TENANT & UTILITAS');

?>

<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Rekap Pembayaran - Qieos</title>
    <link rel="icon" sizes="120x120" href="../../assets/img/brand/qieos2.png">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/recap-print-tenant.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/recap-print-tenant.css'); ?>">
</head>
<body>
<main class="print-recap">
    <header class="print-header">
        <div class="print-brand">QIEOS</div>
        <div class="print-title">REKAP PEMBAYARAN <?= recap_tenant_print_escape($title) ?></div>
        <div class="print-period"><?= recap_tenant_print_escape(recap_tenant_print_date($firstDate)) ?> — <?= recap_tenant_print_escape(recap_tenant_print_date($lastDate)) ?></div>
    </header>

    <section class="print-summary">
        <div>
            <span>Total Nominal</span>
            <strong><?= recap_tenant_print_escape(recap_tenant_print_rp($data['summary']['nominal'])) ?></strong>
        </div>
        <div>
            <span>Total Pembayaran</span>
            <strong><?= number_format($data['summary']['payment_count'], 0, ',', '.') ?></strong>
        </div>
    </section>

    <section class="print-meta">
        <span>Rata-rata: <?= recap_tenant_print_escape(recap_tenant_print_rp($data['summary']['average'])) ?></span>
    </section>

    <table class="print-table">
        <thead>
            <tr>
                <th>Tenant</th>
                <th>Jenis</th>
                <th class="r">Nominal</th>
            </tr>
        </thead>
        <tbody>
        <?php if(empty($data['rows'])): ?>
            <tr>
                <td colspan="3" class="print-empty">Tidak ada pembayaran pada periode ini.</td>
            </tr>
        <?php else: ?>
            <?php foreach($data['rows'] as $row): ?>
            <tr>
                <td>
                    <strong><?= recap_tenant_print_escape($row['tenant_name']) ?></strong>
                    <small><?= recap_tenant_print_escape(recap_tenant_print_date($row['payment_date'])) ?> · <?= recap_tenant_print_escape($row['cashier_name']) ?></small>
                </td>
                <td><?= recap_tenant_print_escape($row['payment_type_label']) ?></td>
                <td class="r"><strong><?= recap_tenant_print_escape(recap_tenant_print_rp($row['nominal'])) ?></strong></td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <footer class="print-footer">
        <span>Dicetak <?= recap_tenant_print_escape(date('d M Y · H:i')) ?></span>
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
