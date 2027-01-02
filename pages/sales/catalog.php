<?php
include '../../sessions/session.php';
$escapeCatalogHtml = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$productQuery = $conn->query("
    SELECT p.*,
           COALESCE(stock_totals.stock, 0) AS stock,
           COALESCE(waiting_stock.reserved, 0) AS waiting_reserved
    FROM products p
    LEFT JOIN (
        SELECT product_id, SUM(qty) AS stock
        FROM sales_stock
        GROUP BY product_id
    ) stock_totals ON stock_totals.product_id = p.id
    LEFT JOIN (
        SELECT od.product_id, SUM(od.qty) AS reserved
        FROM order_details od
        JOIN orders o ON o.id = od.order_id
        JOIN products reserved_product ON reserved_product.id = od.product_id
        WHERE o.status_payment = 'waiting'
          AND COALESCE(LOWER(reserved_product.category), '') <> 'additional'
        GROUP BY od.product_id
    ) waiting_stock ON waiting_stock.product_id = p.id
    WHERE (p.catalog = 'active' OR p.category = 'additional')
      AND p.deleted_at IS NULL
    ORDER BY p.starred DESC, p.name ASC
");

$items = [];
$catalogLoadFailed = false;
if ($productQuery) {
    while ($row = $productQuery->fetch_assoc()) {
        $items[] = $row;
    }
    $productQuery->free();
} else {
    error_log("Gagal memuat produk katalog: " . $conn->error);
    $catalogLoadFailed = true;
}

// Gabungkan Racikan / Combine ke katalog (bukan produk fisik: tanpa foto & tanpa stok)
$comboQuery = $conn->query("
    SELECT c.id, c.name, COALESCE(SUM(ci.price * ci.qty), 0) AS total,
           CASE
               WHEN COUNT(ci.combo_id) > 0 AND SUM(
                   CASE
                       WHEN p.id IS NULL OR p.deleted_at IS NOT NULL THEN 1
                       WHEN COALESCE(LOWER(p.category), '') <> 'additional'
                            AND COALESCE(ingredient_stock.stock, 0) < GREATEST(COALESCE(ci.qty, 1), 1) THEN 1
                       ELSE 0
                   END
               ) = 0 THEN 1
               ELSE 0
           END AS editor_available
    FROM product_combos c
    LEFT JOIN product_combo_items ci ON ci.combo_id = c.id
    LEFT JOIN products p ON p.id = ci.product_id
    LEFT JOIN (
        SELECT product_id, SUM(qty) AS stock
        FROM sales_stock
        GROUP BY product_id
    ) ingredient_stock ON ingredient_stock.product_id = ci.product_id
    WHERE c.deleted_at IS NULL
    GROUP BY c.id, c.name
    ORDER BY c.id DESC
");
if ($comboQuery) {
    while ($row = $comboQuery->fetch_assoc()) {
        $items[] = [
            'id'         => 'c' . $row['id'],
            'name'       => $row['name'],
            'sell_price' => $row['total'],
            'category'   => 'racikan',
            'photo'      => '',
            'starred'    => 0,
            'stock'      => 0,
            'is_combo'   => true,
            'editor_available' => (int) $row['editor_available'],
        ];
    }
    $comboQuery->free();
} else {
    error_log("Gagal memuat racikan katalog: " . $conn->error);
    $catalogLoadFailed = true;
}

$catalogOrderProducts = [];
foreach ($items as $item) {
    $itemId = (string) $item['id'];
    $isCombo = !empty($item['is_combo']);
    if ($isCombo && empty($item['editor_available'])) {
        continue;
    }
    if (!$isCombo && strtolower((string) $item['category']) !== 'additional' && (int) $item['stock'] <= 0) {
        continue;
    }

    $catalogOrderProducts[] = [
        'id' => $isCombo ? (int) substr($itemId, 1) : (int) $itemId,
        'type' => $isCombo ? 'combo' : 'product',
        'name' => $item['name'],
        'price' => (int) round((float) $item['sell_price']),
        'category' => $item['category'],
    ];
}

$catalogCustomers = [];
$catalogCustomerLoadFailed = false;
if (in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) {
    $customerQuery = $conn->query("
        SELECT id, name
        FROM customers
        WHERE deleted_at IS NULL
        ORDER BY name ASC
    ");
    if ($customerQuery) {
        while ($customer = $customerQuery->fetch_assoc()) {
            $catalogCustomers[] = $customer;
        }
        $customerQuery->free();
    } else {
        error_log("Gagal memuat customer untuk editor katalog: " . $conn->error);
        $catalogCustomerLoadFailed = true;
    }
}
?>

<!doctype html>
<html lang="en">

<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Katalog Produk - Qieos</title>

    <?php include '../../script/headscript.php'; ?>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/catalog.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/catalog.css'); ?>">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/components/payment-success.css?v=<?php echo filemtime(__DIR__ . '/../../css/components/payment-success.css'); ?>">
</head>

<body class="catalog-keyboard-viewport">
    <?php include '../components/sidebar.php'; ?>

    <main class="content catalog-page">
        <?php $catalogCartEnabled = true; ?>
        <?php include '../components/navbar.php'; ?>

        <?php if (in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) { ?>
        <div class="modal fade" id="cartModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    <div class="modal-header cart-modal-header">
                        <span class="cart-sheet-handle" aria-hidden="true"></span>
                        <div class="cart-modal-header-main">
                            <h5 class="mb-0 cart-modal-title"><i class="fas fa-shopping-cart"></i> <span id="cartModalTitleText">Keranjang</span></h5>
                            <div class="cart-search-wrap" id="cartSearchWrap" role="search" hidden>
                                <i class="fas fa-search" aria-hidden="true"></i>
                                <label class="visually-hidden" for="cartSearchInput">Cari barang di keranjang</label>
                                <input type="search" id="cartSearchInput" placeholder="Cari barang..." autocomplete="off">
                                <button type="button" class="cart-search-clear" id="cartSearchClear" data-cart-search-clear aria-label="Hapus pencarian keranjang" hidden>
                                    <i class="fas fa-xmark" aria-hidden="true"></i>
                                </button>
                            </div>
                            <span class="visually-hidden" id="cartSearchStatus" role="status" aria-live="polite"></span>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>

                    <div class="modal-body">
                        <div class="cart-order-edit-context" id="cartOrderEditContext" hidden>
                            <div class="cart-order-edit-context-heading">
                                <span><i class="fas fa-file-invoice" aria-hidden="true"></i> Edit pesanan</span>
                                <strong id="cartOrderEditCode"></strong>
                                <button type="button" class="cart-order-edit-cancel" onclick="cancelCatalogOrderEdit()">
                                    <i class="fas fa-xmark" aria-hidden="true"></i> Batal
                                </button>
                            </div>
                            <div class="cart-order-edit-context-meta">
                                <span id="cartOrderEditCustomer"></span>
                                <span><i class="fas fa-boxes-stacked" aria-hidden="true"></i> Total qty: <strong id="cartOrderEditQuantity">0</strong></span>
                            </div>
                        </div>
                        <div class="cart-customer" id="cartCustomerBox">
                            <div class="cc-glow"></div>
                            <div class="cc-head">
                                <span class="cc-icon"><i class="fas fa-user"></i></span>
                                <div class="cc-head-text">
                                    <div class="cc-title">Nama Customer</div>
                                    <div class="cc-sub">Opsional &mdash; kosongkan untuk pesanan tanpa nama</div>
                                    <button type="button" class="catalog-product-recipe-button" id="catalogProductRecipeButton" hidden onclick="showCatalogProductRecipe()">
                                        <i class="fas fa-layer-group" aria-hidden="true"></i>
                                        Lihat bahan racikan
                                    </button>
                                </div>
                            </div>
                            <div class="cc-body">
                                <select id="cartCustomerSelect" class="cc-select" aria-label="Pilih customer">
                                    <option value=""></option>
                                </select>
                            </div>
                            <div class="cc-selected" id="cartCustomerSelected" style="display:none;">
                                <span class="cc-sel-avatar"><i class="fas fa-user-check"></i></span>
                                <div class="cc-sel-text">
                                    <div class="cc-sel-name" id="cartCustomerName">&mdash;</div>
                                    <div class="cc-sel-phone" id="cartCustomerPhone"></div>
                                </div>
                            </div>
                            <div class="cc-hint" id="cartCustomerEmpty">
                                <i class="fas fa-circle-info" aria-hidden="true"></i>
                                <span class="cc-hint-copy">Jika belum ada nama customer, tambahkan lewat menu Master.</span>
                                <a class="cc-master-link" href="<?php echo BASE_URL; ?>/pages/master/master-customer.php" aria-label="Buka Master Customer">
                                    <i class="fas fa-arrow-right" aria-hidden="true"></i>
                                    <span>Master</span>
                                </a>
                            </div>
                        </div>

                        <div id="cart-items" class="cart-container"></div>
                    </div>

                    <div class="modal-footer cart-footer">
                        <div class="cart-total-box">
                            <div class="total-label">
                                <i class="fas fa-receipt me-1"></i> <span id="cartTotalLabel">Total keseluruhan:</span>
                            </div>
                            <div class="total-value">
                                <i class="fas fa-money-bill-wave"></i>&nbsp;
                                Rp <span id="cart-total">0</span>
                            </div>
                        </div>
                        <div class="cart-checkout-actions">
                            <button type="button" class="btn btn-checkout" id="cartCheckoutButton" onclick="checkout('paid')">
                                <span id="cartCheckoutLabel">Pesan</span> <i class="fas fa-shopping-bag ms-1"></i>
                            </button>
                            <button type="button" class="btn btn-debt" id="cartDebtButton" onclick="checkout('debt')">
                                <i class="fas fa-hourglass-half me-1" aria-hidden="true"></i> <span id="cartDebtLabel">Debt</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <nav class="catalog-cart-nav" aria-label="Navigasi keranjang">
            <button type="button" class="catalog-cart-nav-button" data-bs-toggle="modal" data-bs-target="#cartModal">
                <span class="catalog-cart-nav-icon">
                    <i class="fas fa-shopping-cart" aria-hidden="true"></i>
                    <span id="cart-count" class="cart-badge d-none" aria-live="polite">0</span>
                </span>
                <span class="catalog-cart-nav-label">
                    <strong id="catalogCartNavTitle">Keranjang</strong>
                    <small>Rp <span id="catalog-cart-total">0</span></small>
                </span>
                <span class="catalog-cart-nav-action"><span id="catalogCartNavActionText">Lihat keranjang</span> <i class="fas fa-chevron-right" aria-hidden="true"></i></span>
            </button>
        </nav>

        <div class="modal fade" id="catalogWaitingModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable catalog-waiting-dialog">
                <div class="modal-content catalog-waiting-content">
                    <div class="catalog-waiting-header">
                        <span class="catalog-waiting-handle" aria-hidden="true"></span>
                        <div class="catalog-waiting-heading">
                            <button type="button" class="catalog-waiting-back" id="catalogWaitingBack" onclick="showCatalogWaitingList()" aria-label="Kembali ke daftar pesanan" hidden>
                                <i class="fas fa-arrow-left"></i>
                            </button>
                            <span class="catalog-waiting-icon"><i class="fas fa-hourglass-half" aria-hidden="true"></i></span>
                            <div>
                                <h5 id="catalogWaitingTitle">Pesanan Menunggu</h5>
                                <p id="catalogWaitingSubtitle">Pesanan yang belum dibayar</p>
                            </div>
                            <span class="catalog-waiting-count" id="catalogWaitingCount" aria-label="Jumlah pesanan menunggu">0</span>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body catalog-waiting-body">
                        <div class="catalog-waiting-list" id="catalogWaitingList">
                            <div class="catalog-waiting-state"><i class="fas fa-spinner fa-spin"></i> Memuat pesanan...</div>
                        </div>
                        <section class="catalog-order-editor" id="catalogOrderEditor" hidden>
                            <div class="catalog-editor-summary" id="catalogEditorSummary"></div>
                            <div class="catalog-editor-customer">
                                <label for="catalogOrderCustomerSelect">Nama customer</label>
                                <select id="catalogOrderCustomerSelect" aria-label="Ubah customer pesanan">
                                    <option value="">Tanpa customer</option>
                                    <?php foreach ($catalogCustomers as $customer): ?>
                                    <option value="<?= (int) $customer['id']; ?>">
                                        <?= htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if ($catalogCustomerLoadFailed): ?>
                                <small class="catalog-editor-customer-error">Daftar customer gagal dimuat. Customer pesanan lama tetap dipertahankan.</small>
                                <?php endif; ?>
                            </div>
                            <div class="catalog-editor-add">
                                <label for="catalogOrderProductSelect">Tambah produk atau racikan</label>
                                <div class="catalog-editor-add-row">
                                    <select id="catalogOrderProductSelect" aria-label="Pilih produk untuk ditambahkan">
                                        <option value=""></option>
                                        <?php foreach ($catalogOrderProducts as $product): ?>
                                        <option value="<?= htmlspecialchars($product['type'] . ':' . $product['id'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8'); ?> — Rp <?= number_format($product['price'], 0, ',', '.'); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="button" id="catalogOrderAddProduct" class="catalog-editor-add-button">
                                        <i class="fas fa-plus" aria-hidden="true"></i><span>Tambah</span>
                                    </button>
                                </div>
                            </div>
                            <div class="catalog-editor-items" id="catalogEditorItems"></div>
                        </section>
                    </div>
                    <div class="catalog-waiting-footer" id="catalogWaitingFooter">
                        <a href="<?php echo BASE_URL; ?>/pages/sales/order.php">Kelola semua pesanan <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                    </div>
                    <div class="catalog-editor-footer" id="catalogEditorFooter" hidden>
                        <div class="catalog-editor-total">
                            <span>Total pesanan</span>
                            <strong id="catalogEditorTotal">Rp 0</strong>
                        </div>
                        <div class="catalog-editor-actions">
                            <button type="button" class="catalog-editor-save" id="catalogEditorSave">
                                <i class="fas fa-floppy-disk" aria-hidden="true"></i> Simpan
                            </button>
                            <button type="button" class="catalog-editor-pay" id="catalogEditorPay">
                                <i class="fas fa-check" aria-hidden="true"></i> Bayar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php } ?>

        <?php $catDefs = [
            ['all',        '📦', 'Semua Kategori'],
            ['makanan',    '🍜', 'Makanan'],
            ['minuman',    '🧋', 'Minuman'],
            ['jajanan',    '🍪', 'Jajanan'],
            ['pelengkap',  '🥄', 'Pelengkap'],
            ['racikan',    '🍱', 'Racikan'],
            ['additional', '➕', 'Additional'],
        ]; ?>

        <div class="container-fluid px-0 mt-5 mb-4" id="catalogContent">

            <!-- ===== HERO: TITLE + SEARCH + SORT (satu panel premium) ===== -->
            <div class="catalog-hero mb-4">
                <div class="ch-glow"></div>
                <div class="ch-glow ch-glow-2"></div>

                <div class="ch-main">
                    <div class="ch-icon">
                        <i class="fas fa-book-open"></i>
                    </div>
                    <div class="ch-text">
                        <div class="ch-title">Katalog Produk</div>
                        <div class="ch-sub">
                            <span class="ch-sub-count"><?= count($items); ?></span>
                            <span>produk tersedia</span>
                        </div>
                    </div>
                    <?php if (in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) { ?>
                    <div class="catalog-hero-actions">
                        <button type="button" class="catalog-selection-mode-toggle is-auto" id="catalogSelectionModeToggle" onclick="toggleCatalogProductSelectionMode()" aria-label="Mode otomatis. Beralih ke manual" aria-pressed="true" title="Mode otomatis">
                            <i class="fas fa-cart-plus" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="catalog-waiting-trigger" data-bs-toggle="modal" data-bs-target="#catalogWaitingModal" onclick="loadCatalogWaitingOrders()" aria-label="Tampilkan pesanan debt" title="Pesanan debt">
                            <i class="fas fa-hourglass-half" aria-hidden="true"></i>
                            <span class="catalog-waiting-badge" id="catalogWaitingBadge" hidden>0</span>
                        </button>
                    </div>
                    <span class="visually-hidden" id="catalogWaitingStatus" role="status" aria-live="polite" aria-atomic="true"></span>
                    <?php } ?>
                </div>

                <div class="ch-tools">
                    <div class="ch-search">
                        <i class="fas fa-search" aria-hidden="true"></i>
                        <label class="visually-hidden" for="search">Cari produk</label>
                        <input
                            type="text"
                            id="search"
                            placeholder="Cari produk..."
                            autocomplete="off"
                            oninput="scheduleCatalogFilters()">
                        <button type="button" class="ch-search-clear" id="catalogSearchClear" aria-label="Hapus pencarian produk" title="Hapus pencarian" hidden>
                            <i class="fas fa-xmark" aria-hidden="true"></i>
                        </button>
                    </div>

                    <div class="ch-sort">
                        <div class="ch-sort-heading">
                            <span class="ch-sort-lbl"><i class="fas fa-arrow-up-wide-short"></i> Urutkan</span>
                            <div class="catalog-grid-mode" role="group" aria-label="Jumlah kolom katalog">
                                <button type="button" class="catalog-grid-mode-button active" onclick="setCatalogGridColumns(2,this)" aria-label="Tampilkan 2 kolom" aria-pressed="true" title="2 kolom">
                                    <i class="fas fa-table-cells-large" aria-hidden="true"></i>
                                    <span>2</span>
                                </button>
                                <button type="button" class="catalog-grid-mode-button" onclick="setCatalogGridColumns(3,this)" aria-label="Tampilkan 3 kolom" aria-pressed="false" title="3 kolom">
                                    <i class="fas fa-table-cells" aria-hidden="true"></i>
                                    <span>3</span>
                                </button>
                            </div>
                        </div>
                        <div class="ch-seg">
                            <button class="ch-seg-btn active" data-sort="name" onclick="sortProduct('name',this)">
                                <i class="fas fa-text-width"></i><span>Nama</span>
                            </button>
                            <button class="ch-seg-btn" data-sort="latest" onclick="sortProduct('latest',this)">
                                <i class="fas fa-clock"></i><span>Terbaru</span>
                            </button>
                            <button class="ch-seg-btn" data-sort="low" onclick="sortProduct('low',this)">
                                <i class="fas fa-arrow-down"></i><span>Terendah</span>
                            </button>
                            <button class="ch-seg-btn" data-sort="high" onclick="sortProduct('high',this)">
                                <i class="fas fa-arrow-up"></i><span>Tertinggi</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== CATEGORY BADGES (premium pills) ===== -->
            <div class="cat-bar mb-3">
                <?php foreach($catDefs as $cd): ?>
                <button
                    class="cat-badge<?= $cd[0] === 'all' ? ' active' : '' ?>"
                    data-cat="<?= $cd[0] ?>"
                    onclick="setCategory('<?= $cd[0] ?>',this)">
                    <span class="cb-ico"><?= $cd[1] ?></span>
                    <span class="cb-lbl"><?= $cd[2] ?></span>
                </button>
                <?php endforeach; ?>
            </div>

            <?php if ($catalogLoadFailed): ?>
                <div class="alert alert-warning" role="alert">
                    Sebagian data katalog gagal dimuat. Muat ulang halaman untuk mencoba kembali.
                </div>
            <?php endif; ?>

            <div id="product-list" class="product-grid">

                <?php
                $index = 0;
                foreach ($items as $row):
                    $isCombo = !empty($row['is_combo']);
                    $catName = strtolower((string) $row['category']);
                    $tracksStock = !$isCombo && $catName !== 'additional';
                    $reservedStock = $tracksStock ? (int) ($row['waiting_reserved'] ?? 0) : 0;
                    $availableStock = $tracksStock ? max(0, (int) $row['stock'] - $reservedStock) : 9999;
                    $outOfStock = $tracksStock && $availableStock <= 0;
                    $physicallyOutOfStock = $tracksStock && (int) $row['stock'] <= 0;
                    $stockReserved = $outOfStock && $reservedStock > 0;
                    $photoFile = basename(str_replace('\\', '/', (string) $row['photo']));
                    $productName = trim((string) $row['name']);
                    $emptyImageInitial = strtoupper(substr($productName, 0, 2));
                    $isClubEmptyImage = preg_match('/^club\s*(\d+)/i', $productName, $clubMatch) === 1;
                    if ($isClubEmptyImage) {
                        $emptyImageInitial = 'C' . $clubMatch[1];
                    }
                ?>

                <div class="product-item<?= $stockReserved ? ' stock-reserved' : ($outOfStock ? ' out-of-stock' : ''); ?>"
                    data-index="<?php echo $index++; ?>"
                    data-name="<?= $escapeCatalogHtml(strtolower((string) $row['name'])); ?>"
                    data-id="<?= $escapeCatalogHtml($row['id']); ?>"
                    data-category="<?= $escapeCatalogHtml($row['category']); ?>"
                    data-price="<?= $escapeCatalogHtml($row['sell_price']); ?>"
                    data-stock="<?php echo $tracksStock ? (int)$row['stock'] : 9999; ?>"
                    data-reserved-stock="<?php echo $reservedStock; ?>"
                    data-available-stock="<?php echo $availableStock; ?>"
                    data-stock-tracked="<?php echo $tracksStock ? 'true' : 'false'; ?>"
                    data-star="<?php echo isset($row['starred']) ? $row['starred'] : 0; ?>">

                    <div class="product-card">

                        <div class="product-image-wrap">

                            <?php if(!empty($row['photo'])): ?>
                                <img src="../../assets/img/products/<?= $escapeCatalogHtml($photoFile); ?>"
                                    class="product-img" alt="<?= $escapeCatalogHtml($row['name']); ?>" loading="lazy" decoding="async">
                            <?php else: ?>
                                <div class="product-img product-img-empty<?= $isClubEmptyImage ? ' product-img-empty-club' : '' ?>" aria-hidden="true"><?= $escapeCatalogHtml($emptyImageInitial); ?></div>
                            <?php endif; ?>

                            <?php if(!$isCombo): ?>
                            <div class="stock-badge" id="stock-<?= $escapeCatalogHtml($row['id']); ?>">
                                <i class="fas fa-cube"></i>
                                <?php echo $catName !== 'additional' ? $availableStock : 'Tanpa' ; ?> Stok
                            </div>
                            <?php else: ?>
                            <div class="stock-badge">
                                <i class="fas fa-cube"></i>
                                Tanpa Stok
                            </div>
                            <?php endif; ?>

                            <div class="price-floating">
                                Rp <?php echo number_format($row['sell_price'],0,',','.'); ?>
                            </div>

                            <?php if(!$isCombo): ?>
                            <!-- DESKTOP: star on image -->
                            <button
                                type="button"
                                class="star-btn <?= $row['starred'] ? 'active' : '' ?>"
                                aria-label="<?= $row['starred'] ? 'Hapus dari favorit' : 'Tambahkan ke favorit'; ?>"
                                onclick="toggleStar(<?= $row['id'] ?>,this)">
                                <i class="<?= $row['starred'] ? 'fas' : 'far' ?> fa-star"></i>
                            </button>
                            <?php endif; ?>

                        </div>

                        <div class="card-name-wrap">
                            <div class="card-name-glass">
                                <div class="card-name-info">
                                    <span class="card-name-text"><?= $escapeCatalogHtml(ucwords(strtolower((string) $row['name']))); ?></span>
                                    <span class="mobile-cat-pill" title="<?= $escapeCatalogHtml(ucfirst((string) $row['category'])); ?>">
                                        <i class="fas fa-tag" aria-hidden="true"></i>
                                        <?= $escapeCatalogHtml(ucfirst((string) $row['category'])); ?>
                                    </span>
                                </div>
                                <?php if(!$isCombo): ?>
                                <button
                                    type="button"
                                    class="card-name-star <?= $row['starred'] ? 'active' : '' ?>"
                                    aria-label="<?= $row['starred'] ? 'Hapus dari favorit' : 'Tambahkan ke favorit'; ?>"
                                    onclick="event.stopPropagation();toggleStar(<?= $row['id'] ?>,this)">
                                    <i class="<?= $row['starred'] ? 'fas' : 'far' ?> fa-star"></i>
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="product-content">

                            <div class="product-meta">
                                <div class="category-pill">
                                    <i class="fas fa-tag"></i>
                                    <?= $escapeCatalogHtml(ucfirst((string) $row['category'])); ?>
                                </div>

                                <?php if($isCombo): ?>
                                <button
                                    type="button"
                                    class="combo-eye"
                                    onclick="event.stopPropagation();showComboDetail('<?= $escapeCatalogHtml($row['id']); ?>', catalogComboQty('<?= $escapeCatalogHtml($row['id']); ?>'))"
                                    title="Lihat detail racikan"
                                    aria-label="Lihat detail racikan">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <?php endif; ?>
                            </div>

                            <h4 class="product-title">
                                <?= $escapeCatalogHtml(ucwords(strtolower((string) $row['name']))); ?>
                            </h4>

                            <p class="product-desc">
                                <?php if($isCombo || $catName === 'additional'): ?>
                                    <i class="fas fa-circle text-secondary"></i>
                                    Tersedia
                                <?php elseif($availableStock > 0): ?>
                                    <i class="fas fa-circle text-success"></i>
                                    Stok tersedia
                                <?php elseif($reservedStock > 0): ?>
                                    <i class="fas fa-circle text-warning"></i>
                                    Menunggu pembayaran
                                <?php else: ?>
                                    <i class="fas fa-circle text-danger"></i>
                                    Stok habis
                                <?php endif; ?>
                            </p>

                            <!-- ACTION ROW: QTY + BUTTON -->
                            <div class="action-row">

                                    <div class="qty-mini<?= $outOfStock ? ' is-disabled' : ''; ?>" data-stock-control="<?= $tracksStock ? 'true' : 'false'; ?>">
                                        <button type="button" class="qty-mini-btn"
                                            <?= $outOfStock ? 'disabled' : ''; ?>
                                            aria-label="Kurangi jumlah <?= $escapeCatalogHtml($row['name']); ?>"
                                            onclick="decreaseQty('<?php echo $row['id']; ?>')">
                                            <i class="fas fa-minus"></i>
                                        </button>

                                        <input
                                            type="text"
                                            id="qty-<?php echo $row['id']; ?>"
                                            value="1"
                                            class="qty-mini-input"
                                            data-stock="<?php echo $availableStock; ?>"
                                            inputmode="numeric"
                                            pattern="[0-9]*"
                                            autocomplete="off"
                                            <?= $outOfStock ? 'disabled' : ''; ?>
                                            aria-label="Jumlah <?= $escapeCatalogHtml($row['name']); ?>"
                                            onfocus="this.select()"
                                            oninput="syncQty('<?php echo $row['id']; ?>', this)"
                                            onblur="normalizeQty('<?php echo $row['id']; ?>', this)">

                                        <button type="button" class="qty-mini-btn qty-mini-plus"
                                            <?= $outOfStock ? 'disabled' : ''; ?>
                                            aria-label="Tambah jumlah <?= $escapeCatalogHtml($row['name']); ?>"
                                            onclick="increaseQty('<?php echo $row['id']; ?>')">
                                            <i class="fas fa-plus"></i>
                                        </button>
                                    </div>

                                    <button type="button"
                                        class="btn-add<?= $outOfStock ? ' btn-disabled' : ''; ?><?= $stockReserved ? ' btn-stock-reserved' : ''; ?>"
                                        <?= $tracksStock ? 'data-stock-add="true"' : ''; ?>
                                        <?= $physicallyOutOfStock ? 'disabled' : ''; ?>
                                        data-cart-add
                                        data-cart-id="<?= $escapeCatalogHtml($row['id']); ?>"
                                        data-cart-name="<?= $escapeCatalogHtml($row['name']); ?>"
                                        data-cart-price="<?= $escapeCatalogHtml($row['sell_price']); ?>"
                                        data-cart-category="<?= $escapeCatalogHtml($row['category']); ?>">
                                        <i class="fas <?= $outOfStock ? 'fa-ban' : 'fa-cart-plus'; ?>"></i>
                                        <span><?= $physicallyOutOfStock ? 'Habis' : ($stockReserved ? 'Tertahan' : 'Tambah'); ?></span>
                                    </button>

                            </div>

                        </div>

                        <!-- MOBILE: Action bar below card -->
                        <div class="mobile-action">
                            <div class="mobile-act-row">
                                    <div class="mobile-qty<?= $outOfStock ? ' is-disabled' : ''; ?>" data-stock-control="<?= $tracksStock ? 'true' : 'false'; ?>">
                                        <button type="button" class="mobile-qty-btn" <?= $outOfStock ? 'disabled' : ''; ?> aria-label="Kurangi jumlah <?= $escapeCatalogHtml($row['name']); ?>" onclick="decreaseQty('<?php echo $row['id']; ?>')">
                                            <i class="fas fa-minus"></i>
                                        </button>
                                        <input type="text" id="mqty-<?php echo $row['id']; ?>" value="1"
                                            class="mobile-qty-val" data-stock="<?php echo $availableStock; ?>"
                                            inputmode="numeric" pattern="[0-9]*" autocomplete="off"
                                            <?= $outOfStock ? 'disabled' : ''; ?>
                                            aria-label="Jumlah <?= $escapeCatalogHtml($row['name']); ?>"
                                            onfocus="this.select()"
                                            oninput="syncQty('<?php echo $row['id']; ?>', this)"
                                            onblur="normalizeQty('<?php echo $row['id']; ?>', this)">
                                        <button type="button" class="mobile-qty-btn mobile-qty-plus" <?= $outOfStock ? 'disabled' : ''; ?> aria-label="Tambah jumlah <?= $escapeCatalogHtml($row['name']); ?>" onclick="increaseQtyMobile('<?php echo $row['id']; ?>')">
                                            <i class="fas fa-plus"></i>
                                        </button>
                                    </div>

                                    <button type="button" class="mobile-add-btn<?= $outOfStock ? ' mobile-add-disabled' : ''; ?><?= $stockReserved ? ' btn-stock-reserved' : ''; ?>"
                                        <?= $tracksStock ? 'data-stock-add="true"' : ''; ?>
                                        <?= $physicallyOutOfStock ? 'disabled' : ''; ?>
                                        data-cart-add
                                        data-cart-id="<?= $escapeCatalogHtml($row['id']); ?>"
                                        data-cart-name="<?= $escapeCatalogHtml($row['name']); ?>"
                                        data-cart-price="<?= $escapeCatalogHtml($row['sell_price']); ?>"
                                        data-cart-category="<?= $escapeCatalogHtml($row['category']); ?>">
                                        <i class="fas <?= $outOfStock ? 'fa-ban' : 'fa-cart-plus'; ?>"></i>
                                        <span><?= $physicallyOutOfStock ? 'Habis' : ($stockReserved ? 'Tertahan' : 'Tambah'); ?></span>
                                    </button>

                            </div>
                        </div>

                        <button
                            type="button"
                            class="catalog-product-trigger"
                            aria-label="Tambahkan <?= $escapeCatalogHtml($row['name']); ?> ke keranjang"
                            onclick="handleCatalogProductSelection(this.closest('.product-item'))">
                        </button>

                    </div>

                </div>

                <?php endforeach; ?>

                <div id="empty-search" class="empty-search" style="display:none;">
                    <div class="empty-icon">
                        <i class="fas fa-search"></i>
                    </div>

                    <h5>Produk Tidak Ditemukan</h5>

                    <p>
                        Tidak ada produk yang cocok dengan pencarian Anda.
                        Coba gunakan kata kunci lain atau ubah filter.
                    </p>
                </div>
            </div>
        </div>
    </main>

    <div class="catalog-mobile-search<?= in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true) ? ' has-waiting' : '' ?>" id="catalogMobileSearch" role="search" aria-label="Pencarian katalog" aria-hidden="true">
        <span class="catalog-mobile-search-icon" aria-hidden="true"><i class="fas fa-search"></i></span>
        <label class="visually-hidden" for="catalogMobileSearchInput">Cari produk</label>
        <input
            type="text"
            id="catalogMobileSearchInput"
            placeholder="Cari produk..."
            inputmode="search"
            autocomplete="off"
            tabindex="-1">
        <button type="button" class="catalog-mobile-search-clear" id="catalogMobileSearchClear" aria-label="Hapus pencarian produk" title="Hapus pencarian" hidden>
            <i class="fas fa-xmark" aria-hidden="true"></i>
        </button>
    </div>
    <?php if (in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) { ?>
    <button
        type="button"
        class="catalog-waiting-trigger catalog-mobile-waiting-trigger"
        id="catalogMobileWaitingTrigger"
        data-bs-toggle="modal"
        data-bs-target="#catalogWaitingModal"
        onclick="loadCatalogWaitingOrders()"
        aria-label="Tampilkan pesanan debt"
        aria-hidden="true"
        tabindex="-1"
        title="Pesanan debt">
        <i class="fas fa-hourglass-half" aria-hidden="true"></i>
        <span class="catalog-waiting-badge" id="catalogMobileWaitingBadge" hidden>0</span>
    </button>
    <?php } ?>

    <div class="modal fade catalog-product-modal" id="catalogProductDetailModal" tabindex="-1" aria-hidden="true" aria-labelledby="catalogProductDetailTitle">
        <div class="modal-dialog catalog-product-dialog">
            <div class="modal-content catalog-product-content">
                <div class="catalog-product-hero">
                    <span class="catalog-product-handle" aria-hidden="true"></span>
                    <img id="catalogProductDetailImage" class="catalog-product-image" alt="" hidden>
                    <div id="catalogProductDetailPlaceholder" class="catalog-product-placeholder" aria-hidden="true" hidden></div>
                    <button type="button" class="catalog-product-close" data-bs-dismiss="modal" aria-label="Tutup detail produk">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i>
                    </button>
                    <button type="button" id="catalogProductDetailFavorite" class="catalog-product-favorite" aria-label="Tambahkan ke favorit" onclick="toggleCatalogProductDetailFavorite()" hidden>
                        <i class="far fa-star" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="catalog-product-body">
                    <div class="catalog-product-heading">
                        <div class="catalog-product-title-group">
                            <h2 id="catalogProductDetailTitle"></h2>
                            <span class="catalog-product-category">
                                <i class="fas fa-tag" aria-hidden="true"></i>
                                <span id="catalogProductDetailCategory"></span>
                            </span>
                        </div>
                        <span id="catalogProductDetailStock" class="catalog-product-stock" role="status"></span>
                    </div>
                </div>
                <div class="catalog-product-footer">
                    <div class="catalog-product-purchase-row">
                        <div class="catalog-product-price">
                            <span>Harga</span>
                            <strong id="catalogProductDetailPrice"></strong>
                        </div>
                        <div class="catalog-product-quantity" id="catalogProductQuantity">
                            <button type="button" id="catalogProductQtyDecrease" aria-label="Kurangi jumlah produk" onclick="adjustCatalogProductDetailQty(-1)">
                                <i class="fas fa-minus" aria-hidden="true"></i>
                            </button>
                            <input type="text" id="catalogProductDetailQty" value="1" inputmode="numeric" pattern="[0-9]*" autocomplete="off" aria-label="Jumlah produk" oninput="syncCatalogProductDetailQty(this)" onblur="normalizeCatalogProductDetailQty(this)">
                            <button type="button" id="catalogProductQtyIncrease" aria-label="Tambah jumlah produk" onclick="adjustCatalogProductDetailQty(1)">
                                <i class="fas fa-plus" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <button type="button" id="catalogProductDetailAdd" class="catalog-product-add" onclick="addCatalogProductDetailToCart()">
                        <i class="fas fa-cart-plus" aria-hidden="true"></i>
                        <span>Tambah ke Keranjang</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div id="catalogPaymentSuccessSheet" class="catalog-payment-success" aria-hidden="true" hidden>
        <div class="catalog-payment-success-backdrop"></div>
        <section class="catalog-payment-success-panel" role="dialog" aria-modal="true" aria-labelledby="catalogPaymentSuccessTitle">
            <div class="catalog-payment-success-banner">
                <span class="catalog-payment-success-confetti" aria-hidden="true">
                    <span class="catalog-payment-success-sparkle sparkle-one"></span>
                    <span class="catalog-payment-success-sparkle sparkle-two"></span>
                    <span class="catalog-payment-success-sparkle sparkle-three"></span>
                    <span class="catalog-payment-success-sparkle sparkle-four"></span>
                </span>
                <span class="catalog-payment-success-icon" aria-hidden="true">
                    <i class="fas fa-check"></i>
                </span>
            </div>
            <div class="catalog-payment-success-content">
                <h2 id="catalogPaymentSuccessTitle">Transaksi Berhasil</h2>
                <p>Pesanan berhasil dibayar</p>
                <div class="catalog-payment-success-details">
                    <div>
                        <span>Tanggal</span>
                        <strong id="catalogPaymentSuccessDate"></strong>
                    </div>
                    <div>
                        <span>Nomor Order</span>
                        <strong id="catalogPaymentSuccessReference"></strong>
                    </div>
                    <div>
                        <span>Status Pembayaran</span>
                        <strong class="catalog-payment-success-paid">LUNAS</strong>
                    </div>
                </div>
                <div class="catalog-payment-success-total">
                    <span>Total</span>
                    <strong id="catalogPaymentSuccessTotal"></strong>
                </div>
                <div class="catalog-payment-success-actions">
                    <button type="button" id="catalogPaymentSuccessPrint" class="catalog-payment-success-action catalog-payment-success-print">
                        <i class="fas fa-print" aria-hidden="true"></i>
                        <span>Print</span>
                    </button>
                    <button type="button" id="catalogPaymentSuccessContinue" class="catalog-payment-success-action catalog-payment-success-continue">
                        <i class="fas fa-store" aria-hidden="true"></i>
                        <span>Lanjut</span>
                    </button>
                </div>
            </div>
        </section>
    </div>

    <?php include '../../script/footscript.php'; ?>

    <script>
        let activeCatalogProductCard = null;
        let catalogProductSelectionMode = 'auto';
        const catalogPaymentSuccessSheet = document.getElementById('catalogPaymentSuccessSheet');
        const catalogPaymentSuccessPrint = document.getElementById('catalogPaymentSuccessPrint');
        const catalogPaymentSuccessContinue = document.getElementById('catalogPaymentSuccessContinue');
        let catalogPaymentSuccessReceiptUrl = '';

        function showCatalogPaymentSuccess(details) {
            if (!catalogPaymentSuccessSheet) return false;

            const transactionDate = new Intl.DateTimeFormat('id-ID', {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            }).format(new Date());
            const total = Number(details.total);

            document.getElementById('catalogPaymentSuccessDate').textContent = transactionDate;
            document.getElementById('catalogPaymentSuccessReference').textContent = String(details.code || '-');
            document.getElementById('catalogPaymentSuccessTotal').textContent =
                'Rp ' + (Number.isFinite(total) ? total : 0).toLocaleString('id-ID');
            catalogPaymentSuccessReceiptUrl = String(details.receiptUrl || '');
            catalogPaymentSuccessSheet.hidden = false;
            catalogPaymentSuccessSheet.setAttribute('aria-hidden', 'false');
            document.body.classList.add('catalog-payment-success-open');
            requestAnimationFrame(function() {
                catalogPaymentSuccessSheet.classList.add('is-open');
                catalogPaymentSuccessPrint.focus();
            });
            return true;
        }

        window.showCatalogPaymentSuccess = showCatalogPaymentSuccess;

        function closeCatalogPaymentSuccessSheet(immediate) {
            catalogPaymentSuccessSheet.classList.remove('is-open');
            catalogPaymentSuccessSheet.setAttribute('aria-hidden', 'true');
            if (immediate) {
                document.body.classList.remove('catalog-payment-success-open');
                catalogPaymentSuccessSheet.hidden = true;
                return;
            }

            const closeDelay = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 460;
            window.setTimeout(function() {
                document.body.classList.remove('catalog-payment-success-open');
                catalogPaymentSuccessSheet.hidden = true;
            }, closeDelay);
        }

        catalogPaymentSuccessPrint.addEventListener('click', function() {
            closeCatalogPaymentSuccessSheet(true);

            if (!catalogPaymentSuccessReceiptUrl) {
                QToast('Gagal!', 'Struk transaksi tidak tersedia.', 'error');
                return;
            }

            const receiptUrl = new URL(catalogPaymentSuccessReceiptUrl, window.location.href);
            receiptUrl.searchParams.set('close_after_print', '1');
            const receiptWindow = window.open(receiptUrl.href, '_blank');
            if (!receiptWindow) {
                QToast('Gagal!', 'Izinkan pop-up untuk membuka struk.', 'error');
                return;
            }

            receiptWindow.focus();
        });

        catalogPaymentSuccessContinue.addEventListener('click', closeCatalogPaymentSuccessSheet);

        function toggleStar(id,btn){

            fetch(
                'catalog-star.php',
                {
                    method:'POST',
                    headers:{
                        'Content-Type':'application/x-www-form-urlencoded'
                    },
                    body:'id='+id
                }
            )
            .then(res => {
                if (!res.ok) throw new Error('Favorit tidak dapat diperbarui.');
                return res.json();
            })
            .then(data=>{
                let card = btn.closest('.product-item');
                let isStarred = Number(data.starred) === 1;

                card.dataset.star = isStarred ? '1' : '0';
                card.querySelectorAll('.card-name-star, .star-btn').forEach(starButton => {
                    starButton.classList.toggle('active', isStarred);
                    starButton.setAttribute('aria-label', isStarred ? 'Hapus dari favorit' : 'Tambahkan ke favorit');

                    let icon = starButton.querySelector('i');
                    if (icon) {
                        icon.classList.toggle('fas', isStarred);
                        icon.classList.toggle('far', !isStarred);
                    }
                });
                syncCatalogProductDetailFavorite(card, isStarred);

                // LANGSUNG PINDAH KE POSISI BARU
                reorderProducts();

            })
            .catch(error => QToast('Gagal!', error.message || 'Favorit tidak dapat diperbarui.', 'error'));

        }

        function increaseQty(id) {
            let input = document.getElementById('qty-' + id);
            if (!input) return;
            let stock = parseInt(input.dataset.stock || '0', 10);
            let currentVal = parseInt(input.value || '0', 10) || 0;

            if (currentVal < stock) {
                input.value = currentVal + 1;
            }
            let mInput = document.getElementById('mqty-' + id);
            if (mInput) mInput.value = input.value;
        }

        function decreaseQty(id) {
            let input = document.getElementById('qty-' + id);
            if (!input) return;
            let val = parseInt(input.value || '0', 10) || 0;
            if (val > 0) input.value = val - 1;

            // sync mobile qty
            let mInput = document.getElementById('mqty-' + id);
            if (mInput) mInput.value = input.value;
        }

        function syncQty(id, source) {
            let stock = Math.max(0, parseInt(source.dataset.stock || '0', 10) || 0);
            let digits = source.value.replace(/\D/g, '');
            let value = digits === '' ? '' : String(Math.min(parseInt(digits, 10) || 0, stock));
            let dInput = document.getElementById('qty-' + id);
            let mInput = document.getElementById('mqty-' + id);

            if (source.value !== value) source.value = value;
            if (dInput && dInput !== source) dInput.value = value;
            if (mInput && mInput !== source) mInput.value = value;
        }

        function normalizeQty(id, source) {
            syncQty(id, source);
            if (source.value === '') {
                source.value = '1';
                let dInput = document.getElementById('qty-' + id);
                let mInput = document.getElementById('mqty-' + id);
                if (dInput) dInput.value = '1';
                if (mInput) mInput.value = '1';
            }
        }

        function toggleCatalogProductSelectionMode() {
            catalogProductSelectionMode = catalogProductSelectionMode === 'manual' ? 'auto' : 'manual';
            const isAuto = catalogProductSelectionMode === 'auto';
            const toggle = document.getElementById('catalogSelectionModeToggle');
            if (!toggle) return;

            toggle.classList.toggle('is-auto', isAuto);
            toggle.setAttribute('aria-pressed', String(isAuto));
            toggle.setAttribute('aria-label', isAuto
                ? 'Mode otomatis. Beralih ke manual'
                : 'Mode manual. Beralih ke otomatis');
            toggle.title = isAuto ? 'Mode otomatis' : 'Mode manual';
            const icon = toggle.querySelector('i');
            if (icon) icon.className = 'fas ' + (isAuto ? 'fa-cart-plus' : 'fa-hand-pointer');

            document.querySelectorAll('.catalog-product-trigger').forEach(function(trigger) {
                const card = trigger.closest('.product-item');
                const title = card ? card.querySelector('.product-title') : null;
                const name = title ? title.textContent.trim() : 'produk';
                trigger.setAttribute('aria-label', isAuto
                    ? 'Tambahkan ' + name + ' ke keranjang'
                    : 'Lihat detail ' + name);
            });
        }

        function catalogAvailableStock(card) {
            return Math.max(0, parseInt(card.dataset.availableStock || card.dataset.stock || '0', 10) || 0);
        }

        function catalogCartQuantity(productId) {
            const activeCart = typeof cart !== 'undefined' && Array.isArray(cart) ? cart : [];
            const item = activeCart.find(entry => String(entry.id) === String(productId));
            return item ? Math.max(0, Number(item.qty) || 0) : 0;
        }

        function showCatalogStockUnavailable(card, requestedQuantity) {
            const rawStock = Math.max(0, parseInt(card.dataset.stock || '0', 10) || 0);
            const reservedStock = Math.max(0, parseInt(card.dataset.reservedStock || '0', 10) || 0);
            const available = catalogAvailableStock(card);
            const nameElement = card.querySelector('.product-title');
            const name = nameElement ? nameElement.textContent.trim() : 'Produk';

            if (rawStock <= 0) {
                QToast('Stok habis', 'Produk ini tidak dapat ditambahkan.', 'warning');
            } else if (reservedStock > 0 && catalogCartQuantity(card.dataset.id) + requestedQuantity > available) {
                QToast('Stok tertahan', 'Sisa stok masuk tagihan menunggu pembayaran.', 'warning');
            } else {
                QToast('Stok tidak cukup', 'Stok ' + name + ' sudah masuk semua ke keranjang.', 'warning');
            }
        }

        window.validateCatalogProductCartAddition = function(productId, requestedQuantity) {
            const card = Array.from(document.querySelectorAll('.product-item'))
                .find(item => String(item.dataset.id) === String(productId));
            if (!card || card.dataset.stockTracked !== 'true') return { allowed: true };

            const quantity = Math.max(0, Number(requestedQuantity) || 0);
            const totalQuantity = catalogCartQuantity(productId) + quantity;
            if (totalQuantity <= catalogAvailableStock(card)) return { allowed: true };

            const rawStock = Math.max(0, parseInt(card.dataset.stock || '0', 10) || 0);
            const reservedStock = Math.max(0, parseInt(card.dataset.reservedStock || '0', 10) || 0);
            if (rawStock <= 0) {
                return { allowed: false, title: 'Stok habis', message: 'Produk ini tidak dapat ditambahkan.' };
            }
            if (reservedStock > 0) {
                return { allowed: false, title: 'Stok tertahan', message: 'Sisa stok masuk tagihan menunggu pembayaran.' };
            }
            return { allowed: false, title: 'Stok tidak cukup', message: 'Jumlah produk melebihi stok yang tersedia.' };
        };

        function handleCatalogProductSelection(card) {
            if (catalogProductSelectionMode !== 'auto') {
                if (card && card.dataset.stockTracked === 'true' &&
                    catalogAvailableStock(card) - catalogCartQuantity(card.dataset.id) <= 0) {
                    showCatalogStockUnavailable(card, 1);
                    return;
                }
                openCatalogProductDetail(card);
                return;
            }
            if (!card) return;

            const id = card.dataset.id;
            const category = card.dataset.category || '';
            const stockTracked = card.dataset.stockTracked === 'true';
            const stock = catalogAvailableStock(card);
            const itemsInCart = typeof cart !== 'undefined' && Array.isArray(cart) ? cart : [];
            const existing = itemsInCart.find(function(item) {
                return String(item.id) === String(id);
            });
            const currentQuantity = existing ? Number(existing.qty) || 0 : 0;

            if (stockTracked && stock <= 0) {
                showCatalogStockUnavailable(card, 1);
                return;
            }
            if (stockTracked && currentQuantity >= stock) {
                showCatalogStockUnavailable(card, 1);
                return;
            }

            const addButton = card.querySelector('.mobile-add-btn, .btn-add');
            if (!addButton) {
                QToast('Gagal menambahkan produk', 'Tombol keranjang tidak ditemukan.', 'error');
                return;
            }

            const title = card.querySelector('.product-title');
            const name = title ? title.textContent.trim() : card.dataset.name;
            const desktopQuantity = document.getElementById('qty-' + id);
            const mobileQuantity = document.getElementById('mqty-' + id);
            if (desktopQuantity) desktopQuantity.value = '1';
            if (mobileQuantity) mobileQuantity.value = '1';

            addToCart(addButton, id, name, card.dataset.price, category);
        }

        function openCatalogProductDetail(card) {
            if (!card || !window.matchMedia('(max-width: 1199.98px)').matches) return;

            const modalElement = document.getElementById('catalogProductDetailModal');
            if (!modalElement) {
                console.error('Modal detail produk tidak ditemukan.');
                return;
            }
            if (typeof bootstrap === 'undefined') {
                console.error('Bootstrap Modal belum tersedia untuk detail produk.');
                return;
            }

            const id = card.dataset.id;
            const category = card.dataset.category || '';
            const stockTracked = card.dataset.stockTracked === 'true';
            const availableStock = catalogAvailableStock(card);
            const stock = Math.max(0, availableStock - catalogCartQuantity(id));
            if (stockTracked && stock <= 0) {
                showCatalogStockUnavailable(card, 1);
                return;
            }
            activeCatalogProductCard = card;
            const nameElement = card.querySelector('.product-title');
            const name = nameElement ? nameElement.textContent.trim() : card.dataset.name;
            const price = Number(card.dataset.price) || 0;
            const imageElement = card.querySelector('.product-img');
            const detailImage = document.getElementById('catalogProductDetailImage');
            const detailPlaceholder = document.getElementById('catalogProductDetailPlaceholder');
            const detailQuantity = document.getElementById('catalogProductDetailQty');
            const savedQuantity = document.getElementById('mqty-' + id) || document.getElementById('qty-' + id);

            document.getElementById('catalogProductDetailTitle').textContent = name;
            document.getElementById('catalogProductDetailCategory').textContent = category.charAt(0).toUpperCase() + category.slice(1);
            document.getElementById('catalogProductDetailPrice').textContent = 'Rp ' + price.toLocaleString('id-ID');
            syncCatalogProductDetailFavorite(card, card.dataset.star === '1');

            if (imageElement && imageElement.tagName === 'IMG') {
                detailImage.src = imageElement.src;
                detailImage.alt = name;
                detailImage.hidden = false;
                detailPlaceholder.hidden = true;
            } else {
                detailImage.removeAttribute('src');
                detailImage.alt = '';
                detailImage.hidden = true;
                detailPlaceholder.textContent = imageElement ? imageElement.textContent.trim() : '';
                detailPlaceholder.hidden = false;
            }

            document.getElementById('catalogProductQuantity').hidden = false;
            document.getElementById('catalogProductRecipeButton').hidden = category.toLowerCase() !== 'racikan';
            detailQuantity.dataset.stock = String(stockTracked ? stock : 9999);
            detailQuantity.value = savedQuantity
                ? String(Math.min(Math.max(1, parseInt(savedQuantity.value || '1', 10) || 1), stockTracked ? stock : 9999))
                : '1';
            syncCatalogProductDetailStock(card);

            bootstrap.Modal.getOrCreateInstance(modalElement).show();
        }

        function syncCatalogProductDetailFavorite(card, isStarred) {
            if (activeCatalogProductCard !== card) return;
            const sheetButton = document.getElementById('catalogProductDetailFavorite');
            const productButton = card.querySelector('.card-name-star, .star-btn');
            if (!sheetButton) return;
            if (!productButton) {
                sheetButton.hidden = true;
                return;
            }

            sheetButton.hidden = false;
            sheetButton.classList.toggle('active', isStarred);
            sheetButton.setAttribute('aria-label', isStarred ? 'Hapus dari favorit' : 'Tambahkan ke favorit');

            const icon = sheetButton.querySelector('i');
            icon.classList.toggle('fas', isStarred);
            icon.classList.toggle('far', !isStarred);
        }

        function toggleCatalogProductDetailFavorite() {
            if (!activeCatalogProductCard) return;
            const productButton = activeCatalogProductCard.querySelector('.card-name-star, .star-btn');
            if (productButton) {
                toggleStar(activeCatalogProductCard.dataset.id, productButton);
            }
        }

        function syncCatalogProductDetailQty(input) {
            if (activeCatalogProductCard) {
                syncQty(activeCatalogProductCard.dataset.id, input);
            }
        }

        function normalizeCatalogProductDetailQty(input) {
            if (activeCatalogProductCard) {
                normalizeQty(activeCatalogProductCard.dataset.id, input);
            }
        }

        function adjustCatalogProductDetailQty(change) {
            if (!activeCatalogProductCard) return;
            const input = document.getElementById('catalogProductDetailQty');
            const stock = Math.max(0, parseInt(input.dataset.stock || '0', 10) || 0);
            const current = parseInt(input.value || '0', 10) || 0;
            input.value = Math.max(0, Math.min(stock, current + change));
            syncQty(activeCatalogProductCard.dataset.id, input);
        }

        function addCatalogProductDetailToCart() {
            if (!activeCatalogProductCard) return;
            const card = activeCatalogProductCard;
            const id = card.dataset.id;
            const category = card.dataset.category || '';
            const nameElement = card.querySelector('.product-title');
            const name = nameElement ? nameElement.textContent.trim() : card.dataset.name;
            const quantity = document.getElementById('catalogProductDetailQty');
            const addButton = card.querySelector('.btn-add');

            if (card.dataset.stockTracked === 'true' &&
                catalogAvailableStock(card) - catalogCartQuantity(id) <= 0) {
                showCatalogStockUnavailable(card, 1);
                return;
            }

            if (!addButton) {
                QToast('Gagal menambahkan produk', 'Tombol keranjang tidak ditemukan.', 'error');
                return;
            }

            syncQty(id, quantity);
            if ((parseInt(quantity.value || '0', 10) || 0) <= 0) {
                QToast('Tambahkan qty produk terlebih dahulu!', '', 'warning');
                return;
            }

            const added = addToCart(addButton, id, name, card.dataset.price, category);
            if (added === false) return;

            quantity.value = '1';
            syncQty(id, quantity);
        }

        function showCatalogProductRecipe() {
            if (!activeCatalogProductCard) return;
            const id = activeCatalogProductCard.dataset.id;
            showComboDetail(id, catalogComboQty(id));
        }

        function syncCatalogProductDetailStock(card) {
            if (activeCatalogProductCard !== card) return;

            const stockTracked = card.dataset.stockTracked === 'true';
            const availableStock = catalogAvailableStock(card);
            const currentQuantity = catalogCartQuantity(card.dataset.id);
            const remainingStock = Math.max(0, availableStock - currentQuantity);
            const rawStock = Math.max(0, parseInt(card.dataset.stock || '0', 10) || 0);
            const reservedStock = Math.max(0, parseInt(card.dataset.reservedStock || '0', 10) || 0);
            const outOfStock = stockTracked && remainingStock <= 0;
            const detailStock = document.getElementById('catalogProductDetailStock');
            const detailQuantity = document.getElementById('catalogProductDetailQty');
            const addButton = document.getElementById('catalogProductDetailAdd');
            const label = addButton.querySelector('span');

            detailStock.textContent = !stockTracked
                ? 'Tanpa Stok'
                : (remainingStock > 0
                    ? (remainingStock + ' Stok tersisa')
                    : (rawStock > 0 && reservedStock > 0 ? 'Menunggu pembayaran' : (currentQuantity > 0 ? 'Sudah di keranjang' : 'Stok habis')));
            detailStock.classList.toggle('is-out-of-stock', outOfStock);
            detailQuantity.dataset.stock = stockTracked ? String(remainingStock) : '9999';
            if (stockTracked && (parseInt(detailQuantity.value || '0', 10) || 0) > remainingStock) {
                detailQuantity.value = String(remainingStock);
                syncQty(card.dataset.id, detailQuantity);
            }

            detailQuantity.disabled = outOfStock;
            document.getElementById('catalogProductQtyDecrease').disabled = outOfStock;
            document.getElementById('catalogProductQtyIncrease').disabled = outOfStock;
            addButton.disabled = stockTracked && rawStock <= 0;
            addButton.classList.toggle('is-disabled', outOfStock);
            label.textContent = stockTracked && rawStock <= 0
                ? 'Stok Habis'
                : (outOfStock && reservedStock > 0
                    ? 'Menunggu Pembayaran'
                    : (outOfStock ? 'Sudah di Keranjang' : 'Tambah ke Keranjang'));
        }

        document.getElementById('catalogProductDetailModal').addEventListener('hidden.bs.modal', function() {
            activeCatalogProductCard = null;
        });

        function increaseQtyMobile(id) {
            let mInput = document.getElementById('mqty-' + id);
            let dInput = document.getElementById('qty-' + id);
            if (!mInput) return;
            let stock = parseInt(mInput.dataset.stock || '0', 10);
            let currentVal = parseInt(mInput.value || '0', 10) || 0;

            if (currentVal < stock) {
                mInput.value = currentVal + 1;
                if (dInput) dInput.value = mInput.value;
            }
        }

        function addToCartMobile(btn, id, name, price, category) {
            let mInput = document.getElementById('mqty-' + id);
            let dInput = document.getElementById('qty-' + id);

            // sync qty from mobile to desktop
            if (dInput && mInput) {
                dInput.value = mInput.value;
            }

            // call original addToCart
            const added = addToCart(btn, id, name, price, category);
            if (added === false) return;

            // reset mobile qty after add
            if (mInput) mInput.value = '1';
        }

        document.addEventListener('click', function(event) {
            const button = event.target.closest('[data-cart-add]');
            if (!button) return;

            const card = button.closest('.product-item');
            if (card && card.dataset.stockTracked === 'true' &&
                catalogAvailableStock(card) - catalogCartQuantity(card.dataset.id) <= 0) {
                showCatalogStockUnavailable(card, 1);
                return;
            }

            const { cartId, cartName, cartPrice, cartCategory } = button.dataset;
            if (button.classList.contains('mobile-add-btn')) {
                addToCartMobile(button, cartId, cartName, cartPrice, cartCategory);
            } else {
                addToCart(button, cartId, cartName, cartPrice, cartCategory);
            }
        });

        let activeCategory = 'all';
        let catalogFilterTimer = null;
        function scheduleCatalogFilters() {
            window.clearTimeout(catalogFilterTimer);
            catalogFilterTimer = window.setTimeout(applyFilters, 120);
        }

        function setCategory(cat, btn){
            activeCategory = cat;
            document.querySelectorAll('.cat-badge').forEach(b => b.classList.toggle('active', b === btn));
            window.clearTimeout(catalogFilterTimer);
            applyFilters();
        }

        function applyFilters() {
            let keyword = document.getElementById('search').value.trim().toLowerCase();
            let category = activeCategory;
            let items = document.querySelectorAll('.product-item');
            let found = false;

            items.forEach(item => {

                let name = item.dataset.name.toLowerCase();
                let itemCategory = item.dataset.category.toLowerCase();

                let matchKeyword = name.includes(keyword);

                let matchCategory =
                    category === 'all' ||
                    itemCategory === category;

                if (matchKeyword && matchCategory) {

                    item.style.display = 'block';
                    found = true;

                } else {

                    item.style.display = 'none';

                }

            });

            let empty = document.getElementById('empty-search');
            let productList = document.getElementById('product-list');

            if (found) {

                empty.style.display = 'none';
                productList.classList.remove('empty-mode');

            } else {

                empty.style.display = 'flex';
                productList.classList.add('empty-mode');

            }

        }

        function reorderProducts(){

            let container = document.getElementById('product-list');
            let items = Array.from(document.querySelectorAll('.product-item'));

            items.sort((a,b)=>{

                let starA = parseInt(a.dataset.star || 0);
                let starB = parseInt(b.dataset.star || 0);

                // STAR always on top
                if(starA !== starB){
                    return starB - starA;
                }

                // fallback ke urutan asli
                return parseInt(a.dataset.index) - parseInt(b.dataset.index);
            });

            items.forEach(item=>{
                container.appendChild(item);
            });
        }

        function setInitialIndex() {
            document.querySelectorAll('.product-item').forEach((item, index) => {
                item.dataset.index = index;
            });
        }

        setInitialIndex();

        // Ambil qty yang sedang dipilih di kartu racikan (desktop/mobile).
        // Dipakai untuk mengali jumlah bahan saat lihat detail racikan.
        function catalogComboQty(id) {
            let d = document.getElementById('qty-' + id);
            let m = document.getElementById('mqty-' + id);
            let v = (d && parseInt(d.value || 0)) || (m && parseInt(m.value || 0)) || 0;
            return v > 0 ? v : 1;
        }

        function setCatalogGridColumns(columns, btn) {
            const selectedColumns = Number(columns);
            if (selectedColumns !== 2 && selectedColumns !== 3) return;

            const productGrid = document.getElementById('product-list');
            if (!productGrid) return;

            productGrid.classList.toggle('is-three-columns', selectedColumns === 3);
            document.querySelectorAll('.catalog-grid-mode-button').forEach(button => {
                const isActive = button === btn;
                button.classList.toggle('active', isActive);
                button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
        }

        function sortProduct(type, btn) {

            if(btn){
                document.querySelectorAll('.ch-seg-btn').forEach(b => b.classList.toggle('active', b === btn));
            }

            let container = document.getElementById('product-list');
            let items = Array.from(document.querySelectorAll('.product-item'));

            items.sort((a, b) => {

                let starA = parseInt(a.dataset.star || 0);
                let starB = parseInt(b.dataset.star || 0);

                if (starA !== starB) {
                    return starB - starA;
                }

                if (type === 'name') {
                    return a.dataset.name.localeCompare(b.dataset.name);
                }

                if (type === 'latest') {
                    return parseInt(b.dataset.index) - parseInt(a.dataset.index);
                }

                if (type === 'low') {
                    return parseInt(a.dataset.price) - parseInt(b.dataset.price);
                }

                if (type === 'high') {
                    return parseInt(b.dataset.price) - parseInt(a.dataset.price);
                }

                return a.dataset.name.localeCompare(b.dataset.name);
            });

            items.forEach(item => container.appendChild(item));
        }

        const productCardMap = new Map();
        document.querySelectorAll('.product-item').forEach(card => {
            productCardMap.set(card.dataset.id, card);
        });

        function updateCatalogStockCard(card) {
            if (!card || card.dataset.stockTracked !== 'true') return;

            const rawStock = Math.max(0, parseInt(card.dataset.stock || '0', 10) || 0);
            const reservedStock = Math.max(0, parseInt(card.dataset.reservedStock || '0', 10) || 0);
            const availableStock = Math.max(0, rawStock - reservedStock);
            const remainingStock = Math.max(0, availableStock - catalogCartQuantity(card.dataset.id));
            const isReserved = availableStock <= 0 && reservedStock > 0 && rawStock > 0;
            const isUnavailable = availableStock <= 0;
            const physicallyOut = rawStock <= 0;

            card.dataset.availableStock = String(availableStock);
            card.classList.toggle('out-of-stock', isUnavailable);
            card.classList.toggle('stock-reserved', isReserved);

            const badge = document.getElementById('stock-' + card.dataset.id);
            const badgeState = rawStock + ':' + reservedStock + ':' + availableStock;
            if (badge && badge.dataset.v !== badgeState) {
                badge.dataset.v = badgeState;
                badge.innerHTML = '<i class="fas fa-cube"></i> ' + availableStock + ' Stok';
            }

            card.querySelectorAll('[data-stock-add="true"]').forEach(button => {
                const isMobileButton = button.classList.contains('mobile-add-btn');
                button.disabled = physicallyOut;
                button.classList.toggle(isMobileButton ? 'mobile-add-disabled' : 'btn-disabled', isUnavailable);
                button.classList.toggle('btn-stock-reserved', isReserved);
                const icon = button.querySelector('i');
                const label = button.querySelector('span');
                if (icon) icon.className = 'fas ' + (isUnavailable ? 'fa-ban' : 'fa-cart-plus');
                if (label) label.textContent = physicallyOut ? 'Habis' : (isReserved ? 'Tertahan' : 'Tambah');
            });

            card.querySelectorAll('[data-stock-control="true"]').forEach(control => {
                control.classList.toggle('is-disabled', remainingStock <= 0);
                control.querySelectorAll('button, input').forEach(element => {
                    element.disabled = remainingStock <= 0;
                });
            });

            ['qty-' + card.dataset.id, 'mqty-' + card.dataset.id].forEach(inputId => {
                const input = document.getElementById(inputId);
                if (!input) return;
                input.dataset.stock = String(remainingStock);
                const value = Math.max(0, parseInt(input.value || '0', 10) || 0);
                if (value > remainingStock) input.value = String(remainingStock);
            });

            const description = card.querySelector('.product-desc');
            const descriptionState = isReserved ? 'waiting' : (isUnavailable ? 'out' : 'available');
            if (description && description.dataset.v !== descriptionState) {
                description.dataset.v = descriptionState;
                if (isReserved) {
                    description.innerHTML = '<i class="fas fa-circle text-warning"></i> Menunggu pembayaran';
                } else if (isUnavailable) {
                    description.innerHTML = '<i class="fas fa-circle text-danger"></i> Stok habis';
                } else {
                    description.innerHTML = '<i class="fas fa-circle text-success"></i> Stok tersedia';
                }
            }

            syncCatalogProductDetailStock(card);
        }

        function updateCatalogStockControls() {
            productCardMap.forEach(updateCatalogStockCard);
            if (typeof window.updateCartStockControls === 'function') window.updateCartStockControls();
        }
        window.updateCatalogStockControls = updateCatalogStockControls;
        window.catalogProductStockLimit = function(productId) {
            const card = productCardMap.get(String(productId));
            if (!card || card.dataset.stockTracked !== 'true') return null;
            return catalogAvailableStock(card);
        };
        window.reserveCatalogProductsInWaitingOrder = function(items) {
            items.forEach(item => {
                const card = productCardMap.get(String(item.id));
                if (!card || card.dataset.stockTracked !== 'true') return;
                const reserved = Math.max(0, Number(card.dataset.reservedStock) || 0);
                card.dataset.reservedStock = String(reserved + Math.max(0, Number(item.qty) || 0));
                updateCatalogStockCard(card);
            });
            if (typeof window.updateCartStockControls === 'function') window.updateCartStockControls();
        };

        let stockSyncInFlight = false;

        function syncStock() {
            // skip polling saat tab tidak terlihat (hemat baterai & GPU di mobile)
            if (document.hidden || stockSyncInFlight) return;

            stockSyncInFlight = true;
            fetch('../components/data/get-stock.php', { cache: 'no-store' })
                .then(response => {
                    if (!response.ok) throw new Error('Stok katalog tidak dapat dimuat.');
                    return response.json();
                })
                .then(data => {
                    if (!data || typeof data !== 'object') {
                        throw new Error('Respons stok katalog tidak valid.');
                    }

                    Object.keys(data).forEach(id => {
                        const card = productCardMap.get(id);
                        if (!card) return;
                        card.dataset.stock = String(Math.max(0, parseInt(data[id], 10) || 0));
                        updateCatalogStockCard(card);
                    });
                    if (typeof window.updateCartStockControls === 'function') window.updateCartStockControls();
                })
                .catch(error => console.error('Gagal memperbarui stok katalog.', error))
                .finally(() => {
                    stockSyncInFlight = false;
                });

        }

        let stockAvailabilityRequest = 0;

        function refreshCatalogStockAvailability(excludeOrderId) {
            if (document.hidden) return Promise.resolve();

            const requestId = ++stockAvailabilityRequest;
            const activeEdit = window.catalogOrderEditState;
            const orderId = excludeOrderId !== undefined
                ? Number(excludeOrderId) || 0
                : (activeEdit && activeEdit.active ? Number(activeEdit.order.id) || 0 : 0);
            const query = orderId > 0 ? '?exclude_order_id=' + encodeURIComponent(orderId) : '';

            return fetch('catalog-stock-availability.php' + query, { cache: 'no-store' })
                .then(response => {
                    if (!response.ok) throw new Error('Stok tagihan menunggu tidak dapat dimuat.');
                    return response.json();
                })
                .then(data => {
                    if (requestId !== stockAvailabilityRequest) return;
                    if (!data || data.status !== 'success' || !data.reserved_stock || typeof data.reserved_stock !== 'object') {
                        throw new Error(data && data.message ? data.message : 'Data stok tagihan menunggu tidak valid.');
                    }

                    productCardMap.forEach(card => {
                        card.dataset.reservedStock = String(Math.max(0, Number(data.reserved_stock[card.dataset.id]) || 0));
                        updateCatalogStockCard(card);
                    });
                    if (typeof window.updateCartStockControls === 'function') window.updateCartStockControls();
                })
                .catch(error => console.error('Gagal memperbarui stok tagihan menunggu.', error));
        }

        // pertama kali load
        syncStock();
        refreshCatalogStockAvailability();

        // refresh lebih jarang + skip saat tab disembunyikan
        setInterval(syncStock, 5000);
        window.addEventListener('storage', function(event) {
            if (event.key === 'qieos_order_ping') syncStock();
        });

        // === HIGHLIGHT FROM GLOBAL SEARCH ===
        (function(){
            var params = new URLSearchParams(window.location.search);
            var highlightId = params.get('highlight');
            if(!highlightId) return;

            var target = productCardMap.get(highlightId);
            if(!target) return;

            setTimeout(function(){
                target.scrollIntoView({behavior:'smooth',block:'center'});
                target.classList.add('highlight-target');
                var nameEl = target.querySelector('.product-title');
                var productName = nameEl ? nameEl.textContent.trim() : 'Produk';
                QToast('Produk Ditemukan', 'Anda diarahkan ke "'+productName+'" dari pencarian.', 'info');
                setTimeout(function(){ target.classList.remove('highlight-target'); },4000);
                history.replaceState(null,'',window.location.pathname);
            },400);
        })();

    </script>

    <script>
        const catalogWaitingEndpoint = 'catalog-waiting-orders.php';
        const catalogWaitingCountEndpoint = 'catalog-waiting-count.php';
        const catalogWaitingUpdateEndpoint = 'catalog-waiting-order-update.php';
        const catalogWaitingDeleteEndpoint = 'catalog-waiting-order-delete.php';
        const catalogCustomerLoadFailed = <?= $catalogCustomerLoadFailed ? 'true' : 'false'; ?>;
        const catalogOrderProducts = <?php echo json_encode($catalogOrderProducts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        let catalogWaitingRequest = null;
        let catalogWaitingOrders = [];
        let catalogWaitingHasLoaded = false;
        let catalogEditingOrder = null;
        let catalogEditingItems = [];
        let catalogEditorDirty = false;
        let catalogCustomerSelectSyncing = false;
        let catalogWaitingLastCount = null;
        let catalogWaitingCountRequest = false;
        let catalogPaymentInProgress = false;

        function catalogWaitingEscape(value) {
            const element = document.createElement('span');
            element.textContent = value == null ? '' : String(value);
            return element.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function updateCatalogWaitingBadge(total) {
            const badges = document.querySelectorAll('.catalog-waiting-badge');
            const triggers = document.querySelectorAll('.catalog-waiting-trigger');
            if (!badges.length || !triggers.length) return;
            const count = Math.max(0, Number(total) || 0);
            badges.forEach(badge => {
                badge.textContent = count > 99 ? '99+' : String(count);
                badge.hidden = count === 0;
            });
            triggers.forEach(trigger => {
                trigger.setAttribute('aria-label', count
                    ? `Tampilkan ${count} pesanan debt`
                    : 'Tampilkan pesanan debt');
            });
            if (catalogWaitingLastCount !== count) {
                const status = document.getElementById('catalogWaitingStatus');
                if (status) status.textContent = count
                    ? `${count} pesanan Debt menunggu pembayaran.`
                    : 'Tidak ada pesanan Debt yang menunggu pembayaran.';
                catalogWaitingLastCount = count;
            }
        }

        function refreshCatalogWaitingCount() {
            if (!document.getElementById('catalogWaitingBadge') || catalogWaitingCountRequest) return;
            catalogWaitingCountRequest = true;
            fetch(catalogWaitingCountEndpoint + '?_=' + Date.now(), { cache: 'no-store' })
                .then(response => {
                    if (!response.ok) throw new Error('Jumlah pesanan tidak dapat dimuat.');
                    return response.json();
                })
                .then(data => {
                    if (data.status !== 'success') throw new Error(data.message || 'Jumlah pesanan tidak dapat dimuat.');
                    updateCatalogWaitingBadge(data.total_waiting);
                })
                .catch(error => console.warn('Gagal memperbarui badge pesanan waiting.', error))
                .finally(() => {
                    catalogWaitingCountRequest = false;
                });
        }

        function loadCatalogWaitingOrders() {
            const list = document.getElementById('catalogWaitingList');
            const count = document.getElementById('catalogWaitingCount');
            if (!list || catalogWaitingRequest) return catalogWaitingRequest;

            if (!catalogWaitingHasLoaded) {
                list.innerHTML = '<div class="catalog-waiting-state"><i class="fas fa-spinner fa-spin"></i> Memuat pesanan...</div>';
            }
            catalogWaitingRequest = fetch(catalogWaitingEndpoint + '?_=' + Date.now())
                .then(response => response.json())
                .then(data => {
                    if (data.status !== 'success') throw new Error(data.message || 'Pesanan tidak dapat dimuat.');
                            catalogWaitingOrders = Array.isArray(data.orders) ? data.orders : [];
                            catalogWaitingHasLoaded = true;
                            count.textContent = Number(data.total_waiting || catalogWaitingOrders.length);
                            updateCatalogWaitingBadge(catalogWaitingOrders.length);
                            renderCatalogWaitingOrders();
                        })
                        .catch(error => {
                            count.textContent = '!';
                            list.innerHTML = '<div class="catalog-waiting-state is-error"><i class="fas fa-triangle-exclamation"></i> ' + catalogWaitingEscape(error.message) + '</div>';
                        })
                        .finally(() => {
                            catalogWaitingRequest = null;
                        });
            return catalogWaitingRequest;
        }

        function renderCatalogWaitingOrders() {
            const list = document.getElementById('catalogWaitingList');
            if (!list) return;

            if (!catalogWaitingOrders.length) {
                list.innerHTML = `
                    <div class="catalog-waiting-empty">
                        <span><i class="fas fa-hourglass-end" aria-hidden="true"></i></span>
                        <strong>Tidak ada pesanan menunggu</strong>
                        <small>Semua pesanan sudah dibayar. Pesanan Debt baru akan muncul di sini.</small>
                        <b><i class="fas fa-circle-check" aria-hidden="true"></i> Tidak ada yang perlu ditindaklanjuti</b>
                    </div>`;
                return;
            }

            if (!list.querySelector('#catalogWaitingSearch')) {
                list.innerHTML = `
                    <div class="catalog-waiting-search">
                        <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="catalogWaitingSearch" aria-label="Cari pesanan berdasarkan kode, tanggal, nama customer, atau harga" placeholder="Cari kode, tanggal, customer, harga..." autocomplete="off">
                        <span class="catalog-waiting-search-count" id="catalogWaitingSearchCount" aria-live="polite"></span>
                        <button type="button" class="catalog-waiting-search-clear" id="catalogWaitingSearchClear" aria-label="Hapus pencarian" title="Hapus pencarian" hidden>
                            <i class="fas fa-xmark" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="catalog-waiting-results" id="catalogWaitingResults"></div>`;
            }

            renderCatalogWaitingResults();
        }

        function renderCatalogWaitingResults() {
            const results = document.getElementById('catalogWaitingResults');
            const search = document.getElementById('catalogWaitingSearch');
            const count = document.getElementById('catalogWaitingSearchCount');
            const clearButton = document.getElementById('catalogWaitingSearchClear');
            if (!results || !search || !count || !clearButton) return;

            const query = search.value.trim().toLocaleLowerCase('id-ID');
            clearButton.hidden = !query;
            const filteredOrders = query
                ? catalogWaitingOrders.filter(order => {
                    const amount = Number(order.total) || 0;
                    const formattedAmount = amount.toLocaleString('id-ID');
                    const searchableText = [
                        order.code,
                        order.tanggal,
                        order.customer_name || 'Tanpa customer',
                        String(amount),
                        formattedAmount,
                        'Rp ' + formattedAmount
                    ].join(' ').toLocaleLowerCase('id-ID');
                    return searchableText.includes(query);
                })
                : catalogWaitingOrders;
            count.textContent = query
                ? `${filteredOrders.length} dari ${catalogWaitingOrders.length} pesanan`
                : `${catalogWaitingOrders.length} pesanan`;

            if (!filteredOrders.length) {
                results.innerHTML = `
                    <div class="catalog-waiting-empty catalog-waiting-no-results">
                        <span><i class="fas fa-magnifying-glass" aria-hidden="true"></i></span>
                        <strong>Pesanan tidak ditemukan</strong>
                        <small>Coba kata kunci lain seperti kode, tanggal, nama customer, atau nominal.</small>
                        <button type="button" class="catalog-waiting-search-reset" data-clear-waiting-search>
                            <i class="fas fa-xmark" aria-hidden="true"></i> Hapus pencarian
                        </button>
                    </div>`;
                return;
            }

            results.innerHTML = filteredOrders.map(order => `
                        <article class="catalog-waiting-card" data-order-id="${Number(order.id)}" data-order-code="${catalogWaitingEscape(order.code)}">
                            <div class="cw-card-top">
                                <div class="cw-order-primary"><i class="fas fa-user" aria-hidden="true"></i> ${catalogWaitingEscape(order.customer_name || 'Tanpa customer')}</div>
                                <span class="cw-waiting-badge"><i class="fas fa-hourglass-half" aria-hidden="true"></i> Waiting</span>
                            </div>
                            <div class="cw-order-meta">
                                <span><i class="fas fa-calendar-day" aria-hidden="true"></i> ${catalogWaitingEscape(order.tanggal)}</span>
                                <span class="cw-order-code-meta"><i class="fas fa-receipt" aria-hidden="true"></i> ${catalogWaitingEscape(order.code)}</span>
                            </div>
                            <div class="cw-card-bottom">
                                <strong>Rp ${Number(order.total).toLocaleString('id-ID')}</strong>
                                <div class="cw-card-actions">
                                    <button type="button" class="cw-edit-button" data-waiting-action="edit">
                                        <i class="fas fa-pen-to-square" aria-hidden="true"></i> Atur item
                                    </button>
                                    <button type="button" class="cw-pay-button" data-waiting-action="pay">
                                        <i class="fas fa-check" aria-hidden="true"></i> Bayar
                                    </button>
                                    <button type="button" class="cw-print-button" data-waiting-action="print" aria-label="Cetak struk" title="Cetak struk">
                                        <i class="fas fa-print" aria-hidden="true"></i>
                                    </button>
                                    <?php if (in_array($user['role'], ['developer', 'administrator'], true)) { ?>
                                    <button type="button" class="cw-cancel-button" data-waiting-action="cancel" aria-label="Batalkan pesanan">
                                        <i class="fas fa-trash" aria-hidden="true"></i>
                                    </button>
                                    <?php } ?>
                                    <?php if ($user['role'] === 'staff kasir') { ?>
                                    <button type="button" class="cw-delete-button" data-waiting-action="delete" aria-label="Hapus pesanan">
                                        <i class="fas fa-trash" aria-hidden="true"></i>
                                    </button>
                                    <?php } ?>
                                </div>
                            </div>
                        </article>
            `).join('');
        }

        function syncCatalogCartCustomerSelect() {
            const select = document.getElementById('cartCustomerSelect');
            if (!select) return;

            const selectedId = cartCustomer ? String(cartCustomer.id) : '';
            if (cartCustomer && !Array.from(select.options).some(option => option.value === selectedId)) {
                const option = new Option(cartCustomer.name || 'Customer', selectedId, true, true);
                option.dataset.name = cartCustomer.name || '';
                option.dataset.phone = cartCustomer.phone || '';
                select.add(option);
            }

            if (typeof $ !== 'undefined' && $.fn && $(select).hasClass('select2-hidden-accessible')) {
                $(select).val(selectedId).trigger('change.select2');
            } else {
                select.value = selectedId;
            }
            renderCartCustomer();
        }

        function renderCatalogOrderEditContext() {
            const state = window.catalogOrderEditState;
            const context = document.getElementById('cartOrderEditContext');
            const navButton = document.querySelector('.catalog-cart-nav-button');
            const modal = document.getElementById('cartModal');
            const title = document.getElementById('cartModalTitleText');
            const navTitle = document.getElementById('catalogCartNavTitle');
            const navAction = document.getElementById('catalogCartNavActionText');
            const checkoutLabel = document.getElementById('cartCheckoutLabel');
            const debtLabel = document.getElementById('cartDebtLabel');
            const totalLabel = document.getElementById('cartTotalLabel');

            if (!state || !state.active) {
                if (context) context.hidden = true;
                if (navButton) navButton.classList.remove('is-order-edit');
                if (modal) modal.classList.remove('is-order-edit');
                if (title) title.textContent = 'Keranjang';
                if (navTitle) navTitle.textContent = 'Keranjang';
                if (navAction) navAction.textContent = 'Lihat keranjang';
                if (checkoutLabel) checkoutLabel.textContent = 'Pesan';
                if (debtLabel) debtLabel.textContent = 'Debt';
                if (totalLabel) totalLabel.textContent = 'Total keseluruhan:';
                return;
            }

            const qty = cart.reduce((total, item) => total + (Number(item.qty) || 0), 0);
            if (context) context.hidden = false;
            const code = document.getElementById('cartOrderEditCode');
            const customer = document.getElementById('cartOrderEditCustomer');
            const quantity = document.getElementById('cartOrderEditQuantity');
            if (code) code.textContent = state.order.code;
            if (customer) customer.textContent = 'Customer: ' + (cartCustomer ? cartCustomer.name : 'Tanpa customer');
            if (quantity) quantity.textContent = String(qty);
            if (navButton) navButton.classList.add('is-order-edit');
            if (modal) modal.classList.add('is-order-edit');
            if (title) title.textContent = 'Edit Pesanan';
            if (navTitle) navTitle.textContent = 'Edit ' + state.order.code;
            if (navAction) navAction.textContent = 'Atur item';
            if (checkoutLabel) checkoutLabel.textContent = 'Bayar';
            if (debtLabel) debtLabel.textContent = 'Simpan';
            if (totalLabel) totalLabel.textContent = 'Total pesanan:';
        }

        function syncCatalogEditingItems(items) {
            if (!catalogEditingOrder) return;
            catalogEditingItems = items.map(function(item) {
                const isCombo = item.type === 'combo' || String(item.category || '').toLowerCase() === 'racikan';
                const rawId = String(item.id);
                const id = Number(isCombo ? rawId.replace(/^c/i, '') : rawId);
                return {
                    type: isCombo ? 'combo' : 'product',
                    id: id,
                    name: String(item.name || 'Produk'),
                    qty: Math.max(1, Number(item.qty) || 1),
                    price: Math.max(0, Number(item.price) || 0),
                    photo: item.photo || ''
                };
            }).filter(item => Number.isInteger(item.id) && item.id > 0);
            catalogEditorDirty = true;
            renderCatalogOrderEditContext();
        }

        function finishCatalogOrderEditMode() {
            const state = window.catalogOrderEditState;
            if (!state || !state.active) return;

            window.catalogOrderEditState = null;
            cart = state.originalCart;
            cartCustomer = state.originalCustomer;
            catalogEditingOrder = null;
            catalogEditingItems = [];
            catalogEditorDirty = false;
            renderCatalogOrderEditContext();
            updateCart();
            syncCatalogCartCustomerSelect();
            refreshCatalogStockAvailability();
        }

        function cancelCatalogOrderEdit() {
            if (!window.catalogOrderEditState || !window.catalogOrderEditState.active) return;
            const cancel = function() {
                finishCatalogOrderEditMode();
                const cartModal = bootstrap.Modal.getInstance(document.getElementById('cartModal'));
                if (cartModal) cartModal.hide();
                QToast('Edit dibatalkan', 'Isi keranjang sebelumnya telah dipulihkan.', 'info');
            };

            if (!catalogEditorDirty) {
                cancel();
                return;
            }
            QConfirm('Batalkan edit pesanan?', 'Perubahan yang belum disimpan akan dibuang.', {
                confirmText: 'Batalkan edit',
                icon: 'fa-triangle-exclamation',
                confirmClass: 'q-confirm-btn-danger',
                iconClass: 'q-confirm-icon-danger'
            }).then(confirmed => {
                if (confirmed) cancel();
            });
        }

        function showCatalogWaitingList() {
            const showList = function() {
                document.getElementById('catalogWaitingList').hidden = false;
                document.getElementById('catalogOrderEditor').hidden = true;
                document.getElementById('catalogWaitingFooter').hidden = false;
                document.getElementById('catalogEditorFooter').hidden = true;
                document.getElementById('catalogWaitingBack').hidden = true;
                document.getElementById('catalogWaitingTitle').textContent = 'Pesanan Menunggu';
                document.getElementById('catalogWaitingSubtitle').textContent = 'Pesanan yang belum dibayar';
                const count = document.getElementById('catalogWaitingCount');
                count.textContent = catalogWaitingOrders.length;
                count.hidden = false;
                loadCatalogWaitingOrders();
            };

            if (window.catalogOrderEditState && window.catalogOrderEditState.active) {
                if (!catalogEditorDirty) {
                    finishCatalogOrderEditMode();
                    showList();
                    return;
                }
                QConfirm('Tinggalkan edit pesanan?', 'Perubahan yang belum disimpan akan dibuang.', {
                    confirmText: 'Tinggalkan edit',
                    icon: 'fa-triangle-exclamation',
                    confirmClass: 'q-confirm-btn-danger',
                    iconClass: 'q-confirm-icon-danger'
                }).then(confirmed => {
                    if (!confirmed) return;
                    finishCatalogOrderEditMode();
                    showList();
                });
                return;
            }

            if (catalogEditorDirty) {
                QConfirm('Buang perubahan?', 'Perubahan yang belum disimpan akan hilang.', {
                    confirmText: 'Buang perubahan',
                    icon: 'fa-triangle-exclamation',
                    confirmClass: 'q-confirm-btn-danger',
                    iconClass: 'q-confirm-icon-danger'
                }).then(confirmed => {
                    if (!confirmed) return;
                    catalogEditorDirty = false;
                    catalogEditingOrder = null;
                    catalogEditingItems = [];
                    showList();
                });
                return;
            }
            showList();
        }

        function showCatalogOrderEditor() {
            document.getElementById('catalogWaitingList').hidden = true;
            document.getElementById('catalogOrderEditor').hidden = false;
            document.getElementById('catalogWaitingFooter').hidden = true;
            document.getElementById('catalogEditorFooter').hidden = false;
            document.getElementById('catalogWaitingBack').hidden = false;
            document.getElementById('catalogWaitingCount').hidden = true;
            document.getElementById('catalogWaitingTitle').textContent = 'Pesanan Menunggu';
            document.getElementById('catalogWaitingSubtitle').textContent = 'Edit ' + catalogEditingOrder.code;
        }

        function openCatalogWaitingOrder(orderId) {
            const continueLoading = function() {
                const waitingModal = bootstrap.Modal.getInstance(document.getElementById('catalogWaitingModal'));
                if (waitingModal) waitingModal.hide();

                fetch('order-detail.php?id=' + encodeURIComponent(orderId))
                    .then(response => response.json())
                    .then(data => {
                        if (data.status !== 'success') throw new Error(data.message || 'Detail pesanan tidak dapat dimuat.');
                        if (data.order.status_payment !== 'waiting') throw new Error('Pesanan ini sudah tidak menunggu pembayaran.');

                        catalogEditingOrder = {
                            id: Number(data.order.id),
                            code: String(data.order.code),
                            tanggal: String(data.order.tanggal),
                            customerId: data.customer && data.customer.id != null ? Number(data.customer.id) : null,
                            customer: data.customer ? String(data.customer.name) : 'Tanpa customer'
                        };

                        const orderItems = (data.items || []).map(function(item) {
                            const type = item.product_combo_id ? 'combo' : 'product';
                            const id = Number(item.product_combo_id || item.product_id);
                            const catalogProduct = catalogOrderProducts.find(product =>
                                product.type === type && Number(product.id) === id
                            );
                            const catalogId = type === 'combo' ? 'c' + id : String(id);
                            const productCard = Array.from(document.querySelectorAll('.product-item'))
                                .find(card => card.dataset.id === catalogId);
                            const image = productCard && productCard.querySelector('.product-img');
                            let photo = image && image.tagName === 'IMG' ? image.src : '';
                            if (!photo && item.photo) {
                                const filename = String(item.photo).split(/[\\/]/).pop();
                                photo = new URL('../../assets/img/products/' + encodeURIComponent(filename), document.baseURI).href;
                            }
                            return {
                                id: catalogId,
                                name: String(item.product_name || 'Produk'),
                                price: Math.max(0, Number(catalogProduct ? catalogProduct.price : item.price) || 0),
                                qty: Math.max(1, Number(item.qty) || 1),
                                photo: photo,
                                category: type === 'combo' ? 'racikan' : (catalogProduct ? catalogProduct.category : 'makanan'),
                                type: type
                            };
                        });

                        window.catalogOrderEditState = {
                            active: true,
                            initializing: true,
                            order: catalogEditingOrder,
                            originalCart: JSON.parse(JSON.stringify(cart)),
                            originalCustomer: cartCustomer ? Object.assign({}, cartCustomer) : null,
                            onCartChange: syncCatalogEditingItems,
                            onCustomerChange: function(customer) {
                                catalogEditingOrder.customerId = customer ? Number(customer.id) : null;
                                catalogEditingOrder.customer = customer ? customer.name : 'Tanpa customer';
                                catalogEditorDirty = true;
                                renderCatalogOrderEditContext();
                            },
                            onSave: saveCatalogWaitingOrderFromCart,
                            onPay: function() {
                                if (!cart.length) {
                                    QToast('Item kosong', 'Tambahkan minimal satu produk sebelum membayar.', 'warning');
                                    return;
                                }
                                payCatalogWaitingOrder(catalogEditingOrder.id, catalogEditingOrder.code);
                            }
                        };
                        window.catalogOrderEditState.order = catalogEditingOrder;
                        cart = orderItems;
                        catalogEditingItems = orderItems.map(function(item) {
                            return {
                                type: item.type,
                                id: Number(item.type === 'combo' ? String(item.id).slice(1) : item.id),
                                name: item.name,
                                qty: item.qty,
                                price: item.price,
                                photo: item.photo
                            };
                        });
                        catalogEditorDirty = false;
                        cartCustomer = data.customer ? {
                            id: Number(data.customer.id),
                            name: String(data.customer.name),
                            phone: String(data.customer.phone || '')
                        } : null;
                        syncCatalogCartCustomerSelect();
                        renderCatalogOrderEditContext();
                        updateCart();
                        window.catalogOrderEditState.initializing = false;
                        refreshCatalogStockAvailability(catalogEditingOrder.id);
                    })
                    .catch(error => {
                        QToast('Gagal!', error.message || 'Pesanan tidak dapat dimuat.', 'error');
                        showCatalogWaitingList();
                    });
            };

            const activeEdit = window.catalogOrderEditState;
            if (activeEdit && activeEdit.active) {
                if (!catalogEditorDirty) {
                    finishCatalogOrderEditMode();
                    continueLoading();
                    return;
                }
                QConfirm('Ganti pesanan yang sedang diedit?', 'Perubahan yang belum disimpan akan dibuang.', {
                    confirmText: 'Ganti pesanan',
                    icon: 'fa-triangle-exclamation',
                    confirmClass: 'q-confirm-btn-danger',
                    iconClass: 'q-confirm-icon-danger'
                }).then(confirmed => {
                    if (!confirmed) return;
                    finishCatalogOrderEditMode();
                    continueLoading();
                });
                return;
            }
            continueLoading();
        }

        function initializeCatalogOrderProductSelect() {
            const select = $('#catalogOrderProductSelect');
            if (!select.hasClass('select2-hidden-accessible')) select.select2({
                        width: '100%',
                        placeholder: 'Cari produk atau racikan...',
                        allowClear: true,
                        dropdownParent: $('#catalogWaitingModal'),
                        language: {
                            noResults: function() { return 'Produk tidak ditemukan'; },
                            searching: function() { return 'Mencari...'; }
                        }
            });

            const customerSelect = $('#catalogOrderCustomerSelect');
            if (!customerSelect.hasClass('select2-hidden-accessible')) {
                customerSelect.select2({
                    width: '100%',
                    dropdownParent: $('#catalogWaitingModal'),
                    minimumResultsForSearch: 8
                });
            }
            if (!customerSelect[0].dataset.changeBound) {
                customerSelect[0].dataset.changeBound = 'true';
                customerSelect[0].addEventListener('change', function() {
                    if (catalogCustomerSelectSyncing || !catalogEditingOrder) return;
                    const selected = this.options[this.selectedIndex];
                    catalogEditingOrder.customerId = this.value ? Number(this.value) : null;
                    catalogEditingOrder.customer = selected ? selected.textContent.trim() : 'Tanpa customer';
                    catalogEditorDirty = true;
                });
            }
        }

        function catalogWaitingMoney(amount) {
            return 'Rp ' + Number(amount || 0).toLocaleString('id-ID');
        }

        function renderCatalogOrderEditor() {
            if (!catalogEditingOrder) return;
            document.getElementById('catalogEditorSummary').innerHTML = `
                        <div><i class="fas fa-calendar-day" aria-hidden="true"></i><span>${catalogWaitingEscape(catalogEditingOrder.tanggal)}</span></div>`;

            const itemsContainer = document.getElementById('catalogEditorItems');
            if (!catalogEditingItems.length) {
                itemsContainer.innerHTML = `
                            <div class="catalog-editor-empty">
                                <i class="fas fa-basket-shopping" aria-hidden="true"></i>
                                <span>Belum ada item. Tambahkan produk sebelum menyimpan.</span>
                            </div>`;
            } else {
                        itemsContainer.innerHTML = catalogEditingItems.map((item, index) => `
                            <article class="catalog-editor-item">
                                <div class="catalog-editor-item-icon"><i class="fas ${item.type === 'combo' ? 'fa-layer-group' : 'fa-box'}" aria-hidden="true"></i></div>
                                <div class="catalog-editor-item-info">
                                    <strong>${catalogWaitingEscape(item.name)}</strong>
                                    <span>${catalogWaitingMoney(item.price)} / item</span>
                                    <b>${catalogWaitingMoney(item.price * item.qty)}</b>
                                </div>
                                <div class="catalog-editor-item-actions">
                                    <div class="catalog-editor-quantity">
                                        <button type="button" data-edit-action="decrease" data-index="${index}" aria-label="Kurangi jumlah ${catalogWaitingEscape(item.name)}"><i class="fas fa-minus" aria-hidden="true"></i></button>
                                        <input type="text" inputmode="numeric" pattern="[0-9]*" value="${item.qty}" data-edit-quantity="${index}" aria-label="Jumlah ${catalogWaitingEscape(item.name)}">
                                        <button type="button" data-edit-action="increase" data-index="${index}" aria-label="Tambah jumlah ${catalogWaitingEscape(item.name)}"><i class="fas fa-plus" aria-hidden="true"></i></button>
                                    </div>
                                    <button type="button" class="catalog-editor-remove" data-edit-action="remove" data-index="${index}" aria-label="Hapus ${catalogWaitingEscape(item.name)}"><i class="fas fa-trash-can" aria-hidden="true"></i></button>
                                </div>
                            </article>
                        `).join('');
            }

            updateCatalogEditorTotal();
        }

        function updateCatalogEditorTotal() {
            const total = catalogEditingItems.reduce((sum, item) => sum + item.price * item.qty, 0);
            document.getElementById('catalogEditorTotal').textContent = catalogWaitingMoney(total);
        }

        function addCatalogEditorProduct() {
            const select = document.getElementById('catalogOrderProductSelect');
            const value = select.value;
            if (!value) {
                        QToast('Pilih produk', 'Pilih produk atau racikan yang ingin ditambahkan.', 'warning');
                        return;
            }

            const parts = value.split(':');
            const type = parts[0];
            const id = Number(parts[1]);
            const product = catalogOrderProducts.find(item => item.type === type && Number(item.id) === id);
            if (!product) {
                        QToast('Produk tidak ditemukan', 'Muat ulang halaman katalog lalu coba lagi.', 'error');
                        return;
            }

            const existing = catalogEditingItems.find(item => item.type === type && Number(item.id) === id);
            if (existing) {
                        existing.qty = Math.min(999, existing.qty + 1);
            } else {
                        catalogEditingItems.push({
                            type: product.type,
                            id: Number(product.id),
                            name: product.name,
                            qty: 1,
                            price: Number(product.price) || 0,
                            photo: ''
                        });
            }
            catalogEditorDirty = true;
            renderCatalogOrderEditor();
            select.value = '';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }

        const catalogEditorItemsElement = document.getElementById('catalogEditorItems');
        if (catalogEditorItemsElement) {
            catalogEditorItemsElement.addEventListener('click', function(event) {
                        const button = event.target.closest('[data-edit-action]');
                        if (!button) return;
                        const index = Number(button.dataset.index);
                        const item = catalogEditingItems[index];
                        if (!item) return;

                        if (button.dataset.editAction === 'remove') {
                            catalogEditingItems.splice(index, 1);
                        } else if (button.dataset.editAction === 'increase') {
                            item.qty = Math.min(999, item.qty + 1);
                        } else if (button.dataset.editAction === 'decrease') {
                            item.qty = Math.max(1, item.qty - 1);
                        }
                        catalogEditorDirty = true;
                        renderCatalogOrderEditor();
            });

            catalogEditorItemsElement.addEventListener('input', function(event) {
                        const input = event.target.closest('[data-edit-quantity]');
                        if (!input) return;
                        const digits = input.value.replace(/\D/g, '').slice(0, 3);
                        input.value = digits;
                        const item = catalogEditingItems[Number(input.dataset.editQuantity)];
                        if (!item || !digits) return;
                        item.qty = Math.max(1, Math.min(999, Number(digits)));
                        catalogEditorDirty = true;
                        updateCatalogEditorTotal();
                        const row = input.closest('.catalog-editor-item');
                        const subtotal = row && row.querySelector('.catalog-editor-item-info b');
                        if (subtotal) subtotal.textContent = catalogWaitingMoney(item.price * item.qty);
            });

            catalogEditorItemsElement.addEventListener('focusout', function(event) {
                        const input = event.target.closest('[data-edit-quantity]');
                        if (!input) return;
                        const item = catalogEditingItems[Number(input.dataset.editQuantity)];
                        if (!item) return;
                        if (!input.value) item.qty = 1;
                        input.value = item.qty;
                        updateCatalogEditorTotal();
                        const row = input.closest('.catalog-editor-item');
                        const subtotal = row && row.querySelector('.catalog-editor-item-info b');
                        if (subtotal) subtotal.textContent = catalogWaitingMoney(item.price * item.qty);
            });
        }

        const catalogOrderAddButton = document.getElementById('catalogOrderAddProduct');
        if (catalogOrderAddButton) catalogOrderAddButton.addEventListener('click', addCatalogEditorProduct);

        function saveCatalogWaitingOrderFromCart() {
            if (!catalogEditingOrder) return;
            if (!cart.length) {
                QToast('Item kosong', 'Tambahkan minimal satu produk untuk menyimpan pesanan.', 'warning');
                return;
            }

            saveCatalogWaitingOrder(false, false).then(() => {
                finishCatalogOrderEditMode();
                const cartModal = bootstrap.Modal.getInstance(document.getElementById('cartModal'));
                if (cartModal) cartModal.hide();
                QToast('Tersimpan!', 'Perubahan pesanan berhasil disimpan.', 'success');
                loadCatalogWaitingOrders();
            }).catch(() => {});
        }

        function saveCatalogWaitingOrder(showSuccess, suppressErrorToast) {
            if (!catalogEditingOrder || !catalogEditingItems.length) {
                        QToast('Item kosong', 'Tambahkan minimal satu produk untuk menyimpan pesanan.', 'warning');
                        return Promise.reject(new Error('Pesanan harus memiliki minimal satu item.'));
            }

            const actionButtons = [
                document.getElementById('cartCheckoutButton'),
                document.getElementById('cartDebtButton')
            ].filter(Boolean);
            const actionButtonHtml = actionButtons.map(button => button.innerHTML);
            actionButtons.forEach(button => {
                button.disabled = true;
                button.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Menyimpan...';
            });
            return fetch(catalogWaitingUpdateEndpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            order_id: catalogEditingOrder.id,
                            customer_id: cartCustomer ? cartCustomer.id : null,
                            items: catalogEditingItems.map(item => ({ type: item.type, id: item.id, qty: item.qty }))
                        })
            })
                        .then(response => response.json())
                        .then(data => {
                            if (data.status !== 'success') throw new Error(data.message || 'Pesanan tidak dapat disimpan.');
                            catalogEditorDirty = false;
                            const order = catalogWaitingOrders.find(item => Number(item.id) === catalogEditingOrder.id);
                            if (order) order.total = Number(data.total) || 0;
                            const totalElement = document.getElementById('catalogEditorTotal');
                            if (totalElement) totalElement.textContent = catalogWaitingMoney(data.total);
                            if (showSuccess) QToast('Tersimpan!', 'Perubahan item pesanan berhasil disimpan.', 'success');
                            return data;
                        })
                        .catch(error => {
                            if (!suppressErrorToast) {
                                QToast('Gagal menyimpan', error.message || 'Perubahan pesanan tidak tersimpan.', 'error');
                            }
                            throw error;
                        })
                        .finally(() => {
                            actionButtons.forEach((button, index) => {
                                button.disabled = false;
                                button.innerHTML = actionButtonHtml[index];
                            });
                        });
        }

        const catalogEditorSaveButton = document.getElementById('catalogEditorSave');
        if (catalogEditorSaveButton) {
            catalogEditorSaveButton.addEventListener('click', function() {
                saveCatalogWaitingOrder(true).catch(() => {});
            });
        }

        const catalogEditorPayButton = document.getElementById('catalogEditorPay');
        if (catalogEditorPayButton) {
            catalogEditorPayButton.addEventListener('click', function() {
                if (!catalogEditingOrder) return;
                payCatalogWaitingOrder(catalogEditingOrder.id, catalogEditingOrder.code);
            });
        }

        const catalogWaitingListElement = document.getElementById('catalogWaitingList');
        if (catalogWaitingListElement) {
            catalogWaitingListElement.addEventListener('input', function(event) {
                if (event.target.id === 'catalogWaitingSearch') renderCatalogWaitingResults();
            });
            catalogWaitingListElement.addEventListener('click', function(event) {
                if (event.target.closest('[data-clear-waiting-search], #catalogWaitingSearchClear')) {
                    const search = document.getElementById('catalogWaitingSearch');
                    if (search) {
                        search.value = '';
                        renderCatalogWaitingResults();
                        search.focus();
                    }
                    return;
                }
                const button = event.target.closest('[data-waiting-action]');
                const card = button && button.closest('.catalog-waiting-card');
                if (!card) return;
                const orderId = Number(card.dataset.orderId);
                const code = card.dataset.orderCode;
                if (button.dataset.waitingAction === 'edit') openCatalogWaitingOrder(orderId);
                if (button.dataset.waitingAction === 'pay') payCatalogWaitingOrder(orderId, code);
                if (button.dataset.waitingAction === 'print') printCatalogWaitingReceipt(orderId);
                if (button.dataset.waitingAction === 'cancel') cancelCatalogWaitingOrder(orderId, code);
                if (button.dataset.waitingAction === 'delete') deleteCatalogWaitingOrder(orderId, code);
            });
        }

        function printCatalogWaitingReceipt(orderId) {
            const receiptUrl = '../receipt.php?id=' + encodeURIComponent(orderId);
            const receiptWindow = window.open(receiptUrl, '_blank');
            if (receiptWindow) {
                receiptWindow.focus();
            } else {
                QToast('Popup diblokir', 'Izinkan popup di browser untuk mencetak struk.', 'warning');
            }
        }

        function payCatalogWaitingOrder(orderId, code) {
            if (catalogPaymentInProgress) return;
            catalogPaymentInProgress = true;
            const useSuccessSheet = window.matchMedia('(max-width: 1199.98px)').matches &&
                typeof window.showCatalogPaymentSuccess === 'function';
            const receiptWindowName = 'qieosReceipt_' + Number(orderId);
            let receiptWindow = null;
            let receiptNavigated = false;
            QConfirm('Konfirmasi Pembayaran?', 'Pesanan ' + code + ' akan ditandai sebagai lunas.', {
                confirmText: 'Bayar',
                icon: 'fa-money-bill-wave',
                confirmClass: 'q-confirm-btn-success',
                iconClass: 'q-confirm-icon-success',
                onConfirm: function() {
                    if (useSuccessSheet) return;
                    receiptWindow = window.open('about:blank', receiptWindowName);
                    if (receiptWindow) {
                        receiptWindow.document.write('<!doctype html><html><head><title>Menyiapkan struk</title></head><body style="font:16px sans-serif;padding:24px;color:#334155">Menyiapkan struk...</body></html>');
                        receiptWindow.document.close();
                    }
                }
            }).then(confirmed => {
                if (!confirmed) {
                    catalogPaymentInProgress = false;
                    return;
                }

                const saveChanges = catalogEditingOrder && Number(catalogEditingOrder.id) === Number(orderId) && catalogEditorDirty
                    ? saveCatalogWaitingOrder(false, true)
                    : Promise.resolve();
                return saveChanges.then(() => fetch('order-pay.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ order_id: orderId })
                }))
                    .then(response => response.json())
                    .then(data => {
                        if (data.status !== 'success') throw new Error(data.message || 'Pembayaran gagal.');
                        const receiptUrl = new URL('../receipt.php?id=' + encodeURIComponent(orderId), window.location.href).href;
                        const paidOrder = catalogWaitingOrders.find(order => Number(order.id) === Number(orderId));

                        if (!useSuccessSheet) {
                            QToast('Berhasil!', 'Pesanan ' + code + ' telah terbayar.', 'success');
                            const receiptTarget = window.open(receiptUrl, receiptWindowName);
                            if (receiptTarget && !receiptTarget.closed) {
                                receiptWindow = receiptTarget;
                                receiptWindow.focus();
                                receiptNavigated = true;
                            } else if (receiptWindow && !receiptWindow.closed) {
                                receiptWindow.location.replace(receiptUrl);
                                receiptWindow.focus();
                                receiptNavigated = true;
                            }
                        }

                        catalogWaitingOrders = catalogWaitingOrders.filter(order => Number(order.id) !== Number(orderId));
                        catalogWaitingHasLoaded = true;
                        updateCatalogWaitingBadge(catalogWaitingOrders.length);
                        renderCatalogWaitingOrders();
                        const wasEditingPaidOrder = window.catalogOrderEditState &&
                            window.catalogOrderEditState.active &&
                            Number(window.catalogOrderEditState.order.id) === Number(orderId);
                        if (wasEditingPaidOrder) {
                            finishCatalogOrderEditMode();
                            const cartModal = bootstrap.Modal.getInstance(document.getElementById('cartModal'));
                            if (cartModal) cartModal.hide();
                        }
                        catalogEditingOrder = null;
                        catalogEditingItems = [];
                        catalogEditorDirty = false;
                        showCatalogWaitingList();
                        if (typeof syncStock === 'function') syncStock();
                        if (typeof notifyOrderCreated === 'function') notifyOrderCreated(orderId);
                        if (useSuccessSheet) {
                            window.showCatalogPaymentSuccess({
                                code: code,
                                total: paidOrder ? paidOrder.total : 0,
                                receiptUrl: receiptUrl
                            });
                            receiptNavigated = true;
                        }
                        catalogPaymentInProgress = false;
                    });
            }).catch(error => {
                if (!receiptNavigated && receiptWindow && !receiptWindow.closed) receiptWindow.close();
                catalogPaymentInProgress = false;
                QToast('Gagal!', error.message || 'Pembayaran gagal.', 'error');
            });
        }

        function cancelCatalogWaitingOrder(orderId, code) {
            QConfirm('Batalkan Pesanan?', 'Pesanan ' + code + ' akan dibatalkan.', {
                confirmText: 'Batalkan',
                icon: 'fa-ban',
                confirmClass: 'q-confirm-btn-danger',
                iconClass: 'q-confirm-icon-danger'
            }).then(confirmed => {
                if (!confirmed) return;
                fetch('order-cancel.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ order_id: orderId })
                })
                    .then(response => response.json())
                    .then(data => {
                        if (data.status !== 'success') throw new Error(data.message || 'Pembatalan gagal.');
                        QToast('Berhasil!', 'Pesanan telah dibatalkan.', 'success');
                        catalogEditingOrder = null;
                        showCatalogWaitingList();
                        loadCatalogWaitingOrders();
                        refreshCatalogStockAvailability();
                        try {
                            localStorage.setItem('qieos_cancel_ping', orderId + ':' + Date.now());
                        } catch (error) {
                            console.warn('Gagal mengirim pembaruan pembatalan ke tab lain.', error);
                        }
                    })
                    .catch(error => QToast('Gagal!', error.message || 'Pembatalan gagal.', 'error'));
            });
        }

        function deleteCatalogWaitingOrder(orderId, code) {
            QConfirm('Hapus Pesanan?', 'Pesanan ' + code + ' dan seluruh itemnya akan dihapus permanen.', {
                confirmText: 'Hapus',
                icon: 'fa-trash',
                confirmClass: 'q-confirm-btn-danger',
                iconClass: 'q-confirm-icon-danger'
            }).then(confirmed => {
                if (!confirmed) return;
                fetch(catalogWaitingDeleteEndpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ order_id: orderId })
                })
                    .then(response => response.json().then(data => {
                        if (!response.ok || data.status !== 'success') {
                            throw new Error(data.message || 'Pesanan gagal dihapus.');
                        }
                        return data;
                    }))
                    .then(() => {
                        catalogWaitingOrders = catalogWaitingOrders.filter(order => Number(order.id) !== Number(orderId));
                        updateCatalogWaitingBadge(catalogWaitingOrders.length);
                        document.getElementById('catalogWaitingCount').textContent = String(catalogWaitingOrders.length);
                        renderCatalogWaitingOrders();
                        QToast('Berhasil!', 'Pesanan ' + code + ' telah dihapus.', 'success');
                        refreshCatalogStockAvailability();
                        try {
                            localStorage.setItem('qieos_delete_ping', orderId + ':' + Date.now());
                        } catch (error) {
                            console.warn('Gagal mengirim pembaruan penghapusan ke tab lain.', error);
                        }
                    })
                    .catch(error => QToast('Gagal!', error.message || 'Pesanan gagal dihapus.', 'error'));
            });
        }

        document.addEventListener('qieos:order-created', function() {
            syncStock();
            refreshCatalogStockAvailability();
            refreshCatalogWaitingCount();
            const modal = document.getElementById('catalogWaitingModal');
            if (modal && modal.classList.contains('show') && document.getElementById('catalogOrderEditor').hidden) {
                loadCatalogWaitingOrders();
            }
        });

        window.addEventListener('storage', function(event) {
            if (event.key === 'qieos_order_ping' || event.key === 'qieos_cancel_ping' || event.key === 'qieos_delete_ping') {
                refreshCatalogWaitingCount();
                refreshCatalogStockAvailability();
            }
        });

        document.addEventListener('visibilitychange', function() {
            if (!document.hidden) {
                refreshCatalogWaitingCount();
                refreshCatalogStockAvailability();
            }
        });

        refreshCatalogWaitingCount();
        window.setInterval(function() {
            if (!document.hidden) {
                refreshCatalogWaitingCount();
                refreshCatalogStockAvailability();
            }
        }, 6000);

    </script>

    <script>
        (function() {
            var editableSelector = 'input:not([type="hidden"]):not([type="button"]):not([type="submit"]), textarea, select, [contenteditable="true"]';
            var viewport = window.visualViewport;
            var visibilityTimer = null;
            var normalViewportHeight = viewport ? viewport.height : window.innerHeight;
            var keyboardWasVisible = false;

            function hasEditableFocus() {
                return document.activeElement.matches(editableSelector);
            }

            function keepCartNavHidden() {
                window.clearTimeout(visibilityTimer);
                visibilityTimer = null;
                document.body.classList.add('catalog-keyboard-open');
            }

            function scheduleVisibilityCheck() {
                window.clearTimeout(visibilityTimer);
                visibilityTimer = window.setTimeout(updateCartNavVisibility, 50);
            }

            function updateCartNavVisibility() {
                if (!window.matchMedia('(max-width: 1199.98px)').matches) {
                    document.body.classList.remove('catalog-keyboard-open');
                    keyboardWasVisible = false;
                    return;
                }

                var keyboardOpen = viewport && normalViewportHeight - viewport.height > 80;
                if (keyboardOpen) keyboardWasVisible = true;

                if (keyboardOpen) {
                    document.body.classList.add('catalog-keyboard-open');
                    scheduleVisibilityCheck();
                    return;
                }

                if (hasEditableFocus() && !keyboardWasVisible) {
                    keepCartNavHidden();
                    return;
                }

                window.clearTimeout(visibilityTimer);
                visibilityTimer = null;
                document.body.classList.remove('catalog-keyboard-open');
                keyboardWasVisible = false;
                normalViewportHeight = viewport ? viewport.height : window.innerHeight;
            }

            document.addEventListener('focusin', function(event) {
                if (event.target.matches(editableSelector) && window.matchMedia('(max-width: 1199.98px)').matches) {
                    keepCartNavHidden();
                }
            });

            document.addEventListener('focusout', function(event) {
                if (!event.target.matches(editableSelector)) return;
                window.setTimeout(updateCartNavVisibility, 0);
            });

            if (viewport) {
                viewport.addEventListener('resize', updateCartNavVisibility);
                viewport.addEventListener('scroll', updateCartNavVisibility);
            }
            window.addEventListener('resize', updateCartNavVisibility);
        })();
    </script>

    <script>
        (function() {
            var headerSearch = document.getElementById('search');
            var headerSearchWrap = headerSearch && headerSearch.closest('.ch-search');
            var headerClear = document.getElementById('catalogSearchClear');
            var floatingSearch = document.getElementById('catalogMobileSearch');
            var floatingInput = document.getElementById('catalogMobileSearchInput');
            var floatingClear = document.getElementById('catalogMobileSearchClear');
            var floatingWaitingTrigger = document.getElementById('catalogMobileWaitingTrigger');
            var mobileNavbar = document.querySelector('.navbar-theme-primary');
            var contentScroller = document.querySelector('main.content');
            var mobileViewport = window.matchMedia('(max-width: 991.98px)');
            var updateFrame = null;

            if (!headerSearch || !headerSearchWrap || !headerClear ||
                !floatingSearch || !floatingInput || !floatingClear) return;

            function updateSearchClearButtons() {
                var hasSearchTerm = headerSearch.value.length > 0;
                headerClear.hidden = !hasSearchTerm;
                floatingClear.hidden = !hasSearchTerm;
            }

            function updateFloatingSearch() {
                updateFrame = null;
                var navbarBottom = mobileNavbar ? mobileNavbar.getBoundingClientRect().bottom : 0;
                floatingSearch.style.setProperty('--catalog-mobile-search-top', (navbarBottom + 8) + 'px');
                if (floatingWaitingTrigger) {
                    floatingWaitingTrigger.style.setProperty('--catalog-mobile-search-top', (navbarBottom + 8) + 'px');
                }

                var searchRect = headerSearchWrap.getBoundingClientRect();
                var headerSearchVisible = searchRect.bottom > navbarBottom + 2 && searchRect.top < window.innerHeight;
                var floatingHasFocus = floatingSearch.contains(document.activeElement);
                if (floatingHasFocus && !mobileViewport.matches) {
                    headerSearch.focus({ preventScroll: true });
                    floatingHasFocus = false;
                }
                var shouldShow = mobileViewport.matches && (!headerSearchVisible || floatingHasFocus);

                floatingSearch.classList.toggle('is-visible', shouldShow);
                floatingSearch.setAttribute('aria-hidden', shouldShow ? 'false' : 'true');
                floatingInput.tabIndex = shouldShow ? 0 : -1;
                if (floatingWaitingTrigger) {
                    floatingWaitingTrigger.classList.toggle('is-visible', shouldShow);
                    floatingWaitingTrigger.setAttribute('aria-hidden', shouldShow ? 'false' : 'true');
                    floatingWaitingTrigger.tabIndex = shouldShow ? 0 : -1;
                }
            }

            function scheduleFloatingSearchUpdate() {
                if (updateFrame !== null) return;
                updateFrame = window.requestAnimationFrame(updateFloatingSearch);
            }

            headerSearch.addEventListener('input', function() {
                floatingInput.value = headerSearch.value;
                updateSearchClearButtons();
            });

            floatingInput.addEventListener('input', function() {
                headerSearch.value = floatingInput.value;
                updateSearchClearButtons();
                scheduleCatalogFilters();
            });

            function clearCatalogSearch(input) {
                headerSearch.value = '';
                floatingInput.value = '';
                updateSearchClearButtons();
                scheduleCatalogFilters();
                input.focus({ preventScroll: true });
            }

            headerClear.addEventListener('click', function() {
                clearCatalogSearch(headerSearch);
            });

            floatingClear.addEventListener('click', function() {
                clearCatalogSearch(floatingInput);
            });

            floatingSearch.addEventListener('focusout', function() {
                window.setTimeout(scheduleFloatingSearchUpdate, 0);
            });

            if (contentScroller) {
                contentScroller.addEventListener('scroll', scheduleFloatingSearchUpdate, { passive: true });
            } else {
                window.addEventListener('scroll', scheduleFloatingSearchUpdate, { passive: true });
            }
            window.addEventListener('resize', scheduleFloatingSearchUpdate);
            if (mobileViewport.addEventListener) {
                mobileViewport.addEventListener('change', scheduleFloatingSearchUpdate);
            } else if (mobileViewport.addListener) {
                mobileViewport.addListener(scheduleFloatingSearchUpdate);
            }
            floatingInput.value = headerSearch.value;
            updateSearchClearButtons();
            scheduleFloatingSearchUpdate();
        })();
    </script>

</body>
</html>
