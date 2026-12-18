<?php
include '../../sessions/session.php';

$q = mysqli_query($conn,"
SELECT
    r.*,
    u.username AS request_by,
    COUNT(DISTINCT i.product_id) AS total_items,
    COALESCE(SUM(i.qty),0) AS total_qty
FROM stock_requests r
LEFT JOIN stock_request_items i
    ON i.request_id = r.id
LEFT JOIN users u
    ON u.id = r.created_by
WHERE r.status='pending'
GROUP BY r.id
ORDER BY r.id DESC
");

?>

<?php if(mysqli_num_rows($q)==0): ?>

<div class="empty-state">

    <span class="empty-mark">
        <i class="fas fa-inbox"></i>
    </span>

    <h6 class="empty-title">Tidak Ada Request</h6>

    <small class="empty-text">
        Saat ini tidak ada permintaan transfer stok yang menunggu persetujuan.
    </small>

</div>

<?php else: ?>

<?php while($d=mysqli_fetch_assoc($q)): ?>

<?php
    $qi = mysqli_query($conn,"
        SELECT
            i.product_id,
            SUM(i.qty) AS qty,
            p.name,
            p.code,
            p.photo,
            COALESCE(warehouse.total, 0) AS warehouse_stock
        FROM stock_request_items i
        JOIN products p ON p.id = i.product_id
        LEFT JOIN (
            SELECT product_id, SUM(remaining_qty) AS total
            FROM purchase_items
            WHERE deleted_at IS NULL
            GROUP BY product_id
        ) warehouse ON warehouse.product_id = i.product_id
        WHERE i.request_id = {$d['id']}
        GROUP BY i.product_id, p.name, p.code, p.photo, warehouse.total
        ORDER BY MIN(i.id) ASC
    ");

    $items = [];
    while($it = mysqli_fetch_assoc($qi)){
        $items[] = $it;
    }

    $reqId    = (int)$d['id'];
    $totalQty = (int)$d['total_qty'];
    $shortageCount = 0;
    foreach($items as &$item){
        $item['qty'] = (int)$item['qty'];
        $item['warehouse_stock'] = (int)$item['warehouse_stock'];
        $item['shortage'] = max(0, $item['qty'] - $item['warehouse_stock']);
        if($item['shortage'] > 0) $shortageCount++;
    }
    unset($item);
?>

<article class="request-card" data-request-id="<?= $reqId ?>">

    <!-- RAIL: penanda tipis di tepi kiri kartu -->
    <span class="request-rail" aria-hidden="true"></span>

    <!-- Kepala = satu tombol disclosure: area sentuh besar di mobile,
         tetap bisa dijangkau keyboard dan terbaca screen reader. -->
    <button type="button"
        class="request-head"
        aria-expanded="false"
        aria-controls="requestItems<?= $reqId ?>"
        onclick="toggleRequestItems(this)">

        <span class="request-mark">
            <i class="fas fa-file-invoice"></i>
        </span>

        <span class="request-head-text">

            <span class="request-code"><?= htmlspecialchars($d['code']) ?></span>

            <span class="request-by">

                <i class="far fa-user" aria-hidden="true"></i>
                <span><?= htmlspecialchars($d['request_by'] ?: 'System') ?></span>

                <span class="request-by-dot" aria-hidden="true"></span>

                <span><i class="far fa-clock" aria-hidden="true"></i> <?= date('d M Y · H:i', strtotime($d['created_at'])) ?></span>

            </span>

        </span>

        <span class="request-side">

            <span class="status-badge status-pending">
                <i class="fas fa-clock" aria-hidden="true"></i>
                Pending
            </span>

            <span class="stat-chip">
                <i class="fas fa-layer-group" aria-hidden="true"></i>
                <?= number_format($d['total_items']) ?> produk
            </span>

            <span class="stat-chip stat-chip-strong">
                <i class="fas fa-cubes" aria-hidden="true"></i>
                <?= number_format($totalQty) ?> pcs
            </span>

        </span>

        <span class="request-toggle">

            <span class="request-toggle-text">
                Detail
                <span class="request-toggle-count"><?= number_format($d['total_items']) ?></span>
            </span>

            <i class="fas fa-chevron-down" aria-hidden="true"></i>

        </span>

    </button>

    <div class="request-items" id="requestItems<?= $reqId ?>">

        <div class="request-items-inner">

            <div class="request-items-panel">

                <div class="request-items-head">
                    <span class="request-items-title">Daftar Produk</span>
                    <span class="request-items-total">
                        <?= number_format($d['total_items']) ?> produk &middot; <?= number_format($totalQty) ?> pcs
                    </span>
                </div>

                <?php if($shortageCount > 0): ?>
                <div class="request-shortage-notice" role="status">
                    <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                    <span>Stok gudang kurang untuk <?= number_format($shortageCount) ?> produk.</span>
                </div>
                <?php endif; ?>

                <div class="item-list">

                    <?php foreach($items as $itemIndex => $it): ?>

                    <div class="item-line" title="<?= htmlspecialchars($it['name'] . ' (' . $it['code'] . ')') ?>">

                        <div class="item-prod">

                            <span class="item-index" aria-label="Item <?= $itemIndex + 1 ?>">
                                <?= str_pad($itemIndex + 1, 2, '0', STR_PAD_LEFT) ?>
                            </span>

                            <?php if(!empty($it['photo'])): ?>
                            <img class="item-thumb"
                                src="<?= BASE_URL ?>/assets/img/products/<?= htmlspecialchars($it['photo']) ?>"
                                alt=""
                                loading="lazy"
                                width="40" height="40">
                            <?php else: ?>
                            <span class="item-thumb item-thumb-empty" aria-hidden="true">
                                <i class="fas fa-box-open"></i>
                            </span>
                            <?php endif; ?>

                            <div class="item-text">
                                <span class="item-name"><?= htmlspecialchars($it['name']) ?></span>
                                <span class="item-code"><?= htmlspecialchars($it['code']) ?></span>
                                <span class="item-stock-breakdown">
                                    <span>Gudang <strong><?= number_format($it['warehouse_stock']) ?></strong></span>
                                </span>
                            </div>

                        </div>

                        <span class="item-qty-group">
                            <?php if($it['shortage'] > 0): ?>
                            <span class="item-shortage-badge"
                                aria-label="Kurang <?= number_format($it['shortage']) ?>">
                                <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                                Kurang <?= number_format($it['shortage']) ?>
                            </span>
                            <?php endif; ?>

                            <span class="item-qty" aria-label="Request <?= number_format($it['qty']) ?>">
                                <i class="fas fa-cubes" aria-hidden="true"></i>
                                <?= number_format($it['qty']) ?> diminta
                            </span>
                        </span>

                    </div>

                    <?php endforeach; ?>

                </div>

            </div>

        </div>

    </div>

    <div class="request-action">

        <?php if($shortageCount > 0): ?>
        <a class="btn-restock-shortage" href="restock.php?request_id=<?= $reqId ?>">
            <i class="fas fa-boxes-stacked" aria-hidden="true"></i>
            Lengkapi qty produk yang kurang
        </a>
        <?php else: ?>
        <button type="button"
            class="btn-approve"
            onclick="approve(<?= $reqId ?>)">
            <i class="fas fa-check" aria-hidden="true"></i>
            Setujui
        </button>
        <?php endif; ?>

    </div>

</article>

<?php endwhile; ?>

<?php endif; ?>
