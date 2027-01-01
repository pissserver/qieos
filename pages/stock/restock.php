<?php
include '../../sessions/session.php';
include __DIR__ . '/components/data/purchase-number.php';

$restockRequestContext = null;
$restockRequestError = '';
$requestContextId = isset($_GET['request_id']) ? (int)$_GET['request_id'] : 0;
if($requestContextId > 0){
    $requestResult = mysqli_query($conn, "
        SELECT id, code
        FROM stock_requests
        WHERE id = $requestContextId
          AND status = 'pending'
        LIMIT 1
    ");

    if(!$requestResult){
        error_log('Restock request context lookup failed: ' . mysqli_error($conn));
        $restockRequestError = 'Konteks request tidak dapat dimuat. Silakan kembali ke halaman transfer.';
    }else{
        $request = mysqli_fetch_assoc($requestResult);
        if(!$request){
            $restockRequestError = 'Request tidak ditemukan atau sudah diproses.';
        }else{
            $requestItemsResult = mysqli_query($conn, "
                SELECT
                    i.product_id,
                    SUM(i.qty) AS requested_qty,
                    p.name,
                    p.code AS product_code,
                    p.unit,
                    COALESCE(warehouse.total, 0) AS warehouse_stock
                FROM stock_request_items i
                JOIN products p ON p.id = i.product_id
                LEFT JOIN (
                    SELECT product_id, SUM(remaining_qty) AS total
                    FROM purchase_items
                    WHERE deleted_at IS NULL
                    GROUP BY product_id
                ) warehouse ON warehouse.product_id = i.product_id
                WHERE i.request_id = $requestContextId
                GROUP BY i.product_id, p.name, p.code, p.unit, warehouse.total
                ORDER BY MIN(i.id) ASC
            ");

            if(!$requestItemsResult){
                error_log('Restock request items lookup failed: ' . mysqli_error($conn));
                $restockRequestError = 'Rincian kekurangan stok tidak dapat dimuat.';
            }else{
                $restockRequestContext = [
                    'id' => (int)$request['id'],
                    'code' => $request['code'],
                    'shortages' => [],
                    'items' => []
                ];
                while($requestItem = mysqli_fetch_assoc($requestItemsResult)){
                    $requestedQty = (int)$requestItem['requested_qty'];
                    $warehouseStock = (int)$requestItem['warehouse_stock'];
                    $shortage = max(0, $requestedQty - $warehouseStock);
                    if($shortage <= 0) continue;

                    $restockRequestContext['shortages'][] = [
                        'product_id' => (int)$requestItem['product_id'],
                        'name' => $requestItem['name'],
                        'code' => $requestItem['product_code'],
                        'unit' => $requestItem['unit'],
                        'requested_qty' => $requestedQty,
                        'warehouse_stock' => $warehouseStock,
                        'shortage' => $shortage
                    ];
                    $restockRequestContext['items'][] = [
                        'product_id' => (int)$requestItem['product_id'],
                        'shortage' => $shortage,
                        'unit' => $requestItem['unit']
                    ];
                }
            }
        }
    }
}

$formNumber = next_purchase_form_number($conn);
if($formNumber === false){
    die('Gagal membuat nomor form: ' . mysqli_error($conn));
}

// Produk untuk dropdown (semua kategori kecuali Additional)
$qProd = mysqli_query($conn, "SELECT id, name, code, unit FROM products WHERE deleted_at IS NULL AND category <> 'Additional' ORDER BY name ASC");
$products = [];
while($p = mysqli_fetch_assoc($qProd)){
    $products[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'code' => $p['code'], 'unit' => $p['unit']];
}

$productUnits = [];
foreach($products as $product){
    $productId = (int)$product['id'];
    $productUnits[$productId] = [];
    if(trim((string)$product['unit']) !== ''){
        $productUnits[$productId][] = $product['unit'];
    }
}
$qConversionUnits = mysqli_query($conn, "
    SELECT uc.product_id, uci.unit_name
    FROM unit_conversions uc
    JOIN unit_conversion_items uci
        ON uci.conversion_id = uc.id
    WHERE uc.deleted_at IS NULL
    ORDER BY uc.product_id ASC, uci.id ASC
");
if(!$qConversionUnits){
    die(mysqli_error($conn));
}
while($conversionUnit = mysqli_fetch_assoc($qConversionUnits)){
    $productId = (int)$conversionUnit['product_id'];
    $unitName = trim((string)$conversionUnit['unit_name']);
    if(!isset($productUnits[$productId]) || $unitName === '') continue;
    $existingUnits = array_map('strtolower', $productUnits[$productId]);
    if(!in_array(strtolower($unitName), $existingUnits, true)){
        $productUnits[$productId][] = $unitName;
    }
}

$qSuppliers = mysqli_query($conn, "
    SELECT id, name
    FROM suppliers
    WHERE deleted_at IS NULL
    ORDER BY name ASC
");
if(!$qSuppliers){
    die(mysqli_error($conn));
}
$suppliers = [];
while($supplier = mysqli_fetch_assoc($qSuppliers)){
    $suppliers[] = [
        'id' => (int)$supplier['id'],
        'name' => $supplier['name']
    ];
}

?>

<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Pembelian Stok - Qieos</title>
<?php include '../../script/headscript.php'; ?>

<link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/restock.css?v=<?= filemtime(__DIR__ . '/../../css/pages/restock.css') ?>">

<!-- Search + Show entries + baris info + pagination premium.
     WAJIB setelah css/pages/restock.css: file ini menimpa gaya dasar
     DataTables di file halaman. Dipakai juga oleh 4 halaman Master. -->
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/components/datatable-premium.css?v=<?= filemtime(__DIR__ . '/../../css/components/datatable-premium.css') ?>">

<!-- CSS tabel daftar belanja dimuat di head (bukan di fragment
     restock-table.php) supaya toggle Form <-> Edit tidak kedap-kedip:
     style sudah terpasang sebelum markup tabel di-inject via innerHTML. -->
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/restock-table.css?v=<?= filemtime(__DIR__ . '/../../css/pages/restock-table.css') ?>">
</head>

<body>

<?php include '../components/sidebar.php'; ?>

<main class="content">
<?php include '../components/navbar.php'; ?>

<div class="container-fluid px-0 mt-5">
    <!-- FORM -->
    <div class="section-card mb-4">
        <div class="panel-header panel-primary">
            <div class="panel-left">
                <div class="panel-icon">
                    <i class="fas fas fa-file-alt"></i>
                </div>

                <div>
                    <div class="panel-title">
                        Daftar Belanja 
                    </div>
                    <div class="panel-subtitle">
                        Buat daftar produk yang akan dibelanja
                    </div>
                </div>
            </div>

            <div class="panel-toggle-wrap">
                <span class="toggle-label active" id="labelForm">Form</span>

                <label class="switch-toggle">
                    <input type="checkbox" id="panelToggle">
                    <span class="slider-toggle"></span>
                </label>

                <span class="toggle-label" id="labelEdit">Edit</span>
            </div>
        </div>

        <div class="mt-5 px-4">
            <div class="stock-body">

                <div id="formMode" class="panel-mode active">
        <form id="form-stock"
                            action="restock-action.php?action=store"
                            method="POST">

                        <input type="hidden" name="form_number" value="<?= $formNumber ?>">

                        <section class="purchase-flow-guide purchase-flow-create" aria-labelledby="purchaseFlowTitle">
                            <div class="purchase-flow-heading">
                                <span class="purchase-flow-icon" aria-hidden="true"><i class="fas fa-route"></i></span>
                                <div class="purchase-flow-copy">
                                    <span class="purchase-flow-kicker">PANDUAN PROSES</span>
                                    <strong id="purchaseFlowTitle">Dari daftar belanja sampai stok siap</strong>
                                    <span>Ikuti tahapan ini agar barang datang dan stok tercatat dengan rapi.</span>
                                </div>
                            </div>
                            <ol class="purchase-flow-steps">
                                <li><span class="purchase-flow-number">01</span><span class="purchase-flow-label">Buat form belanja</span></li>
                                <li><span class="purchase-flow-number">02</span><span class="purchase-flow-label">Print form belanja</span></li>
                                <li><span class="purchase-flow-number">03</span><span>Edit sesuai barang datang</span></li>
                                <li><span class="purchase-flow-number">04</span><span>Buat form receipt</span></li>
                                <li><span class="purchase-flow-number">05</span><span>Restock ke gudang</span></li>
                            </ol>
                        </section>
                        <?php if($restockRequestError !== ''): ?>
                        <section class="restock-request-context restock-request-context-error" role="alert">
                            <span class="restock-request-context-icon" aria-hidden="true"><i class="fas fa-circle-exclamation"></i></span>
                            <div class="restock-request-context-copy">
                                <strong>Request tidak tersedia</strong>
                                <span><?= htmlspecialchars($restockRequestError, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <a class="restock-request-back" href="transfer.php">
                                <i class="fas fa-arrow-left" aria-hidden="true"></i> Kembali ke transfer
                            </a>
                        </section>
                        <?php elseif($restockRequestContext): ?>
                        <section class="restock-request-context<?= empty($restockRequestContext['shortages']) ? ' restock-request-context-ready' : '' ?>" aria-labelledby="restockRequestTitle">
                            <div class="restock-request-context-top">
                                <span class="restock-request-context-icon" aria-hidden="true">
                                    <i class="fas <?= empty($restockRequestContext['shortages']) ? 'fa-circle-check' : 'fa-boxes-stacked' ?>"></i>
                                </span>
                                <div class="restock-request-context-copy">
                                    <span class="restock-request-kicker">PELENGKAP REQUEST STOK</span>
                                    <strong id="restockRequestTitle"><?= htmlspecialchars($restockRequestContext['code'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span>
                                        <?php if(empty($restockRequestContext['shortages'])): ?>
                                            Stok gudang kini mencukupi. Kembali ke transfer untuk menyetujui request.
                                        <?php else: ?>
                                            Qty kekurangan sudah disiapkan di form. Lengkapi harga, proses pembelian, lalu restock ke gudang.
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <a class="restock-request-back" href="transfer.php">
                                    <i class="fas fa-arrow-left" aria-hidden="true"></i> Kembali ke transfer
                                </a>
                            </div>
                            <?php if(!empty($restockRequestContext['shortages'])): ?>
                            <div class="restock-request-items">
                                <?php foreach($restockRequestContext['shortages'] as $shortage): ?>
                                <div class="restock-request-item">
                                    <span class="restock-request-product">
                                        <strong><?= htmlspecialchars($shortage['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                        <small><?= htmlspecialchars($shortage['code'], ENT_QUOTES, 'UTF-8') ?></small>
                                    </span>
                                    <span class="restock-request-quantity">
                                        Gudang <?= number_format($shortage['warehouse_stock']) ?>
                                        <i class="fas fa-arrow-right" aria-hidden="true"></i>
                                        Request <?= number_format($shortage['requested_qty']) ?>
                                    </span>
                                    <span class="restock-request-needed">
                                        <strong><?= number_format($shortage['shortage']) ?></strong>
                                        <?= htmlspecialchars($shortage['unit'] ?: 'qty', ENT_QUOTES, 'UTF-8') ?> kurang
                                    </span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </section>
                        <?php endif; ?>
                        <div class="purchase-form-preview">
                            <div class="purchase-form-identity">
                                <span class="purchase-form-icon" aria-hidden="true"><i class="fas fa-file-invoice"></i></span>
                                <div class="purchase-form-copy">
                                    <span>Nomor form yang akan dibuat</span>
                                    <strong><?= htmlspecialchars($formNumber, ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                            </div>
                            <div class="purchase-item-actions">
                                <div class="purchase-item-count" id="purchaseItemCount" role="status" aria-atomic="true">
                                    <i class="fas fa-boxes-stacked" aria-hidden="true"></i>
                                    <span>0 produk dipilih</span>
                                </div>
                                <button type="button" class="btn-restock-import" id="btnImportRestock" aria-label="Import daftar belanja dari Excel">
                                    <i class="fas fa-file-import" aria-hidden="true"></i>
                                    Import Excel
                                </button>
                            </div>
                        </div>
                        <script>
                            (function(){
                                const steps = Array.from(document.querySelectorAll('.purchase-flow-steps li'));
                                if(!steps.length || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

                                const stepDuration = 2000;
                                const completePause = 2200;
                                let currentStep = 0;
                                steps[currentStep].classList.add('is-active');
                                steps[currentStep].setAttribute('aria-current', 'step');

                                function advancePurchaseFlow(){
                                    steps[currentStep].classList.remove('is-active');
                                    steps[currentStep].classList.add('is-done');
                                    steps[currentStep].removeAttribute('aria-current');
                                    currentStep++;

                                    if(currentStep >= steps.length){
                                        window.setTimeout(function(){
                                            steps.forEach(function(step){
                                                step.classList.remove('is-done', 'is-active');
                                                step.removeAttribute('aria-current');
                                            });
                                            currentStep = 0;
                                            steps[currentStep].classList.add('is-active');
                                            steps[currentStep].setAttribute('aria-current', 'step');
                                            window.setTimeout(advancePurchaseFlow, stepDuration);
                                        }, completePause);
                                        return;
                                    }

                                    steps[currentStep].classList.add('is-active');
                                    steps[currentStep].setAttribute('aria-current', 'step');
                                    window.setTimeout(advancePurchaseFlow, stepDuration);
                                }

                                window.setTimeout(advancePurchaseFlow, stepDuration);
                            })();
                        </script>

                        <div id="itemsContainer">

                            <div class="item-row row mb-3">

                                <div class="col-md-3 item-product">
                                    <div class="input-group-modern">
                                        <div class="item-number" aria-label="Nomor item">01</div>
                                        <div class="input-icon input-icon-product">
                                            <i class="fas fa-box"></i>
                                        </div>
                                        <select
                                            name="product_id[]"
                                            class="form-control product-select"
                                            placeholder="Nama Produk"
                                            required>
                                            <option value=""></option>
                                            <?php foreach($products as $p): ?>
                                            <option value="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>" data-unit="<?= htmlspecialchars($p['unit'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?><?= trim((string)$p['code']) !== '' ? ' (' . htmlspecialchars($p['code'], ENT_QUOTES, 'UTF-8') . ')' : '' ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="col-md-2">
                                    <div class="input-group-modern">
                                        <div class="input-icon input-icon-qty">
                                            <i class="fas fa-cubes"></i>
                                        </div>
                                        <input type="number"
                                            name="qty_buy[]"
                                            class="form-control"
                                            step="1"
                                            placeholder="Qty"
                                            required>
                                    </div>
                                </div>

                                <div class="col-md-2">
                                    <div class="input-group-modern">
                                        <div class="input-icon input-icon-unit">
                                            <i class="fas fa-balance-scale"></i>
                                        </div>
                                        <select
                                            name="unit_buy[]"
                                            class="form-control unit-select"
                                            placeholder="Satuan"
                                            required>
                                            <option value=""></option>
                                        </select>
                                    </div>
                                </div>

                                <div class="col-md-5 item-price">
                                    <div class="input-group-modern">
                                        <div class="input-icon input-icon-price">
                                            <i class="fas fa-wallet"></i>
                                        </div>
                                        <input type="number"
                                            name="price_buy[]"
                                            class="form-control"
                                            placeholder="Total Harga Produk"
                                            step="any"
                                            min="0"
                                            required>
                                    </div>
                                </div>

                            </div>

                        </div>

                        <div class="mp-add-footer d-flex justify-content-end gap-2 mt-4">

                            <button type="button"
                                    class="btn-save btn-save-ghost"
                                    onclick="addItem()">

                                <i class="fas fa-plus"></i>
                                Tambah Item

                            </button>

                            <button type="submit"
                                    class="btn-save">

                                <i class="fas fa-save"></i>
                                Save

                            </button>

                        </div>

                    </form>
                </div>

                <div id="editMode" class="panel-mode">
                    <div id="purchase-table" class="dt-premium"></div>
                </div>
            </div>
        </div>
    </div>   
</div>
</main>

<!-- IMPORT RESTOCK MODAL -->
<div class="modal fade" id="importRestockModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content stock-panel border-0 restock-import-modal">
            <div class="panel-header panel-dark restock-import-header">
                <div class="panel-left">
                    <div class="panel-icon"><i class="fas fa-file-import" aria-hidden="true"></i></div>
                    <div>
                        <div class="panel-title">Import Daftar Belanja</div>
                        <div class="panel-subtitle">Isi form restock dari file Excel</div>
                    </div>
                </div>
                <button class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="restock-import-body">
                <div class="restock-import-guide">
                    <p><i class="fas fa-info-circle" aria-hidden="true"></i> Unduh template, isi daftar produk, lalu unggah file tersebut.</p>
                    <p>Kolom <b>nama_barang</b>, <b>qty</b>, dan <b>total_harga</b> wajib diisi. Nama barang harus sama dengan produk yang tersedia. Baris contoh yang diawali <code>#</code> akan dilewati. Data hanya dimasukkan ke form ini; periksa kembali sebelum menekan Save.</p>
                </div>
                <a href="restock-template.php" class="btn-restock-template">
                    <i class="fas fa-file-download" aria-hidden="true"></i> Download Template
                </a>
                <form id="importRestockForm" enctype="multipart/form-data">
                    <label class="restock-import-dropzone" id="restockImportDropzone" for="restockImportFile">
                        <input type="file" id="restockImportFile" name="file" accept=".xlsx,.xls" hidden>
                        <i class="fas fa-cloud-upload-alt" aria-hidden="true"></i>
                        <span>Klik untuk <b>pilih file</b> Excel</span>
                        <small>Format .xlsx / .xls · maksimal 5MB</small>
                    </label>
                    <div class="restock-import-fileinfo d-none" id="restockImportFileInfo">
                        <i class="fas fa-file-excel" aria-hidden="true"></i>
                        <span id="restockImportFileName"></span>
                        <button type="button" id="restockImportFileRemove" aria-label="Hapus file"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                    </div>
                    <div class="restock-import-footer">
                        <button type="submit" class="btn-save" id="btnRestockImportSubmit">
                            <i class="fas fa-upload" aria-hidden="true"></i> Import Sekarang
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- EDIT MODAL -->
<div class="modal fade" id="editPurchaseModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content stock-panel border-0">

            <div class="panel-header panel-dark my-3 mx-3 mp-add-header">
                <div class="panel-left">
                    <div class="panel-icon">
                        <i class="fas fas fa-file-alt"></i>
                    </div>

                    <div class="mp-add-head-text">
                        <div class="panel-title">
                            Edit Daftar Belanja 
                        </div>
                        <div class="panel-subtitle">
                            Edit barang, qty, dan satuan daftar belanja
                        </div>
                    </div>
                </div>

                <button class="btn-close btn-close-white mp-add-close" data-bs-dismiss="modal"></button>
            </div>

            <div class="mt-2 px-5 mp-add-body" id="editPurchaseContent"></div>
        </div>
    </div>
</div>

<!-- RESTOCK MODAL (validasi & restock) -->
<div class="modal fade" id="restockModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content restock-modal-content border-0">

            <div class="restock-modal-header">
                <div class="restock-modal-head-left">
                    <div class="restock-modal-icon">
                        <i class="fas fa-truck-ramp-box"></i>
                    </div>

                    <div class="restock-modal-head-text">
                        <div class="restock-modal-title">Validasi &amp; Restock</div>
                        <div class="restock-modal-subtitle">
                            Periksa daftar belanja sebelum menambah stok gudang
                        </div>
                    </div>
                </div>

                <button class="btn-close btn-close-white restock-modal-close" data-bs-dismiss="modal"></button>
            </div>

            <div class="restock-modal-body" id="restockContent"></div>

            <div class="restock-processing" id="restockProcessing" hidden>
                <div class="rp-ring">
                    <i class="fas fa-truck-ramp-box"></i>
                </div>
                <div class="rp-text" id="rpText">Memvalidasi daftar belanja...</div>
                <div class="rp-sub">Qty masuk ke Qty Stock, Remaining Qty &amp; Unit Stock</div>

                <div class="rp-steps">
                    <div class="rp-step" data-step="0">
                        <span class="rp-step-ico"><i class="fas fa-list-check"></i></span>
                        <span class="rp-step-title">Memvalidasi daftar belanja</span>
                    </div>
                    <div class="rp-step" data-step="1">
                        <span class="rp-step-ico"><i class="fas fa-boxes-stacked"></i></span>
                        <span class="rp-step-title">Menambahkan ke stok gudang</span>
                    </div>
                    <div class="rp-step" data-step="2">
                        <span class="rp-step-ico"><i class="fas fa-lock"></i></span>
                        <span class="rp-step-title">Mengunci data restock</span>
                    </div>
                </div>

                <div class="rp-progress"><span id="rpBarFill"></span></div>
            </div>
        </div>
    </div>
</div>

<?php include '../../script/footscript.php'; ?>

<!-- Pager ringkas + chip info (helper yang sama dipakai halaman Master) -->
<script src="<?php echo BASE_URL; ?>/script/datatable-compact.js?v=<?php echo filemtime(__DIR__ . '/../../script/datatable-compact.js'); ?>"></script>

<script>
    document.getElementById("form-stock").addEventListener("submit", function(e){
        e.preventDefault();

        if(!validatePurchaseItems()) return;

        let formData = new FormData(this);

        fetch(this.action,{
            method:"POST",
            body:formData
        })
        .then(res=>res.json())
        .then(res=>{
            if(res.status==="success"){
                QToast("Berhasil", res.msg, "success");
                if(window.notifyPurchaseWorkflowChanged) window.notifyPurchaseWorkflowChanged();
                resetItemRows();

                // Auto-switch ke tab Edit dan muat data terbaru
                panelToggle.checked = true;
                panelToggle.dispatchEvent(new Event('change'));
            }else{
                QToast("Error", res.msg, "error");
            }
        });
    });

    function validatePurchaseItems(){
        let rows = document.querySelectorAll('#itemsContainer .item-row');
        let valid = true;
        rows.forEach(function(r){
            let sel = r.querySelector('select[name="product_id[]"]');
            let qty = r.querySelector('input[name="qty_buy[]"]');
            let unit = r.querySelector('select[name="unit_buy[]"]');
            let priceBuy = r.querySelector('input[name="price_buy[]"]');
            
            if(!sel || !sel.value){
                QToast('Error', 'Nama produk wajib dipilih', 'error');
                valid = false;
                return;
            }
            if(!qty || !qty.value.trim()){
                QToast('Error', 'Qty wajib diisi', 'error');
                valid = false;
                return;
            }
            if(!unit || !unit.value.trim()){
                QToast('Error', 'Satuan wajib diisi', 'error');
                valid = false;
                return;
            }
            if(!priceBuy || !priceBuy.value.trim()){
                QToast('Error', 'Total harga produk wajib diisi', 'error');
                valid = false;
                return;
            }
        });
        return valid;
    }

    // Reset form item ke kondisi awal (satu baris kosong seperti halaman baru)
    function resetItemRows(){
        let container = document.getElementById('itemsContainer');
        container.querySelectorAll('.product-select, .unit-select').forEach(function(sel){
            let $s = $(sel);
            if($s.hasClass('select2-hidden-accessible')) $s.select2('destroy');
        });
        container.innerHTML = '';

        let row = document.createElement('div');
        row.className = 'item-row row mb-3';
        row.innerHTML = `
            <div class="col-md-3 item-product">
                <div class="input-group-modern">
                    <div class="item-number" aria-label="Nomor item">01</div>
                    <div class="input-icon input-icon-product"><i class="fas fa-box"></i></div>
                    <select name="product_id[]" class="form-control product-select" placeholder="Nama Produk" required>
                        ${buildProductOptions('')}
                    </select>
                </div>
            </div>
            <div class="col-md-2">
                <div class="input-group-modern">
                    <div class="input-icon input-icon-qty"><i class="fas fa-cubes"></i></div>
                    <input type="number" name="qty_buy[]" class="form-control" step="1" placeholder="Qty" required>
                </div>
            </div>
            <div class="col-md-2">
                <div class="input-group-modern">
                    <div class="input-icon input-icon-unit"><i class="fas fa-balance-scale"></i></div>
                    <select name="unit_buy[]" class="form-control unit-select" placeholder="Satuan" required>
                        ${buildUnitOptions('')}
                    </select>
                </div>
            </div>
            <div class="col-md-5 item-price">
                <div class="input-group-modern">
                    <div class="input-icon input-icon-price"><i class="fas fa-wallet"></i></div>
                    <input type="number" name="price_buy[]" class="form-control" step="any" placeholder="Total Harga Produk" min="0">
                </div>
            </div>
        `;
        container.appendChild(row);
        initProductSelect(row.querySelector('.product-select'));
        initUnitSelect(row.querySelector('.unit-select'));
        updatePurchaseItemCount();
    }

    // Daftar produk untuk dropdown dinamis (semua kecuali Additional)
    var PRODUCT_LIST = <?= json_encode(array_values($products), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    var RESTOCK_REQUEST_ITEMS = <?= json_encode(
        $restockRequestContext ? $restockRequestContext['items'] : [],
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>;

    function updatePurchaseItemCount(){
        const selectedCount = document.querySelectorAll('#itemsContainer .product-select option:checked:not([value=""])').length;
        const countLabel = document.querySelector('#purchaseItemCount span');
        if(countLabel){
            countLabel.textContent = selectedCount + ' produk dipilih';
        }
        updatePurchaseItemNumbers(document.getElementById('itemsContainer'));
    }

    function updatePurchaseItemNumbers(container){
        if(!container) return;
        container.querySelectorAll('.item-row').forEach(function(row, index){
            const number = row.querySelector('.item-number');
            if(number) number.textContent = String(index + 1).padStart(2, '0');
        });
    }

    function updateEditPurchaseTotal(){
        const container = document.getElementById('itemsContainerEdit');
        const totalLabel = document.getElementById('editPurchaseTotal');
        const countLabel = document.getElementById('editPurchaseItemCount');
        const qtyTotalLabel = document.getElementById('editPurchaseQtyTotal');
        if(!container || !totalLabel) return;

        const prices = container.querySelectorAll('input[name="price_buy[]"]');
        let total = 0;
        prices.forEach(function(input){
            const price = Number(input.value);
            if(Number.isFinite(price)) total += price;
        });

        totalLabel.textContent = 'Rp ' + total.toLocaleString('id-ID', {maximumFractionDigits: 0});
        if(countLabel){
            countLabel.textContent = container.querySelectorAll('.item-row').length + ' item';
        }
        if(qtyTotalLabel){
            let qtyTotal = 0;
            container.querySelectorAll('input[name="qty_buy[]"]').forEach(function(input){
                const qty = input.value.trim() === '' ? 0 : Number(input.value);
                if(Number.isFinite(qty)) qtyTotal += qty;
            });
            qtyTotalLabel.textContent = qtyTotal.toLocaleString('id-ID', {maximumFractionDigits: 2});
        }
    }

    document.addEventListener('input', function(event){
        if(event.target.matches('#itemsContainerEdit input[name="price_buy[]"], #itemsContainerEdit input[name="qty_buy[]"]')){
            updateEditPurchaseTotal();
        }
    });

    document.getElementById('itemsContainer').addEventListener('change', function(event){
        if(event.target.matches('.product-select')){
            updatePurchaseItemCount();
        }
    });

    document.addEventListener('keydown', function(event){
        if(event.key !== 'Tab' || event.shiftKey) return;

        const priceInput = event.target.closest('input[name="price_buy[]"]');
        if(!priceInput) return;

        const itemsContainer = priceInput.closest('#itemsContainer, #itemsContainerEdit');
        if(!itemsContainer) return;

        const rows = itemsContainer.querySelectorAll('.item-row');
        if(priceInput.closest('.item-row') !== rows[rows.length - 1]) return;

        event.preventDefault();
        if(itemsContainer.id === 'itemsContainerEdit'){
            addItemEdit();
        }else{
            addItem();
        }

        const newProductSelect = itemsContainer.querySelector('.item-row:last-child .product-select');
        $(newProductSelect).select2('open');
    });

    // Satuan dasar dan konversi yang hanya berlaku untuk tiap produk.
    var PRODUCT_UNITS = <?= json_encode($productUnits, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    function escAttr(s){
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function buildProductOptions(selected){
        let html = '<option value=""></option>';
        PRODUCT_LIST.forEach(function(p){
            let sel = (selected !== '' && String(selected) === String(p.id)) ? ' selected' : '';
            let label = p.name + (p.code ? ' (' + p.code + ')' : '');
            html += '<option value="' + p.id + '" data-name="' + escAttr(p.name) + '" data-unit="' + escAttr(p.unit || '') + '"' + sel + '>' + escAttr(label) + '</option>';
        });
        return html;
    }

    function buildUnitOptions(selected, productId){
        selected = selected ? String(selected) : '';
        let html = '<option value=""></option>';
        const units = PRODUCT_UNITS[String(productId)] || [];
        units.forEach(function(u){
            let sel = (selected !== '' && String(u) === selected) ? ' selected' : '';
            html += '<option value="' + escAttr(u) + '"' + sel + '>' + escAttr(u) + '</option>';
        });
        return html;
    }

    function updateUnitOptions($unitSel, productId, preferredUnit){
        if(!$unitSel || !$unitSel.length) return;
        const units = PRODUCT_UNITS[String(productId)] || [];
        const currentUnit = preferredUnit || $unitSel.val() || '';
        const matchedUnit = units.find(function(unit){
            return String(unit).toLowerCase() === String(currentUnit).toLowerCase();
        });
        const baseUnit = units[0] || '';
        $unitSel.html(buildUnitOptions(matchedUnit || baseUnit, productId));
        $unitSel.val(matchedUnit || baseUnit || '').trigger('change');
    }

    function applyItemSelect2($sel){
        if(!$sel || !$sel.length) return;
        if($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
        let opts = {
            width: '100%',
            placeholder: 'Cari / Pilih Produk...',
            allowClear: true
        };
        if($sel.closest('#editPurchaseModal').length){
            opts.dropdownParent = $('#editPurchaseModal .modal-content');
        }
        $sel.select2(opts);
        $sel.on('select2:open', function(){
            if($(this).hasClass('product-select')){
                $('.select2-container--open .select2-dropdown').addClass('product-select-dropdown');
            }
        });
        $sel.on('change', function(){
            let row = $(this).closest('.item-row');
            let unitSel = row.find('select[name="unit_buy[]"]');
            let opt = this.options[this.selectedIndex];
            updateUnitOptions(unitSel, this.value, opt ? opt.getAttribute('data-unit') : '');
        });
    }

    const SUPPLIERS = <?= json_encode($suppliers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    function refreshSupplierOptions($supplier, selectedSupplierId){
        if(!$supplier.length) return;

        let options = '<option value=""></option>';
        let selectedExists = false;

        SUPPLIERS.forEach(function(supplier){
            let id = String(supplier.id);
            let selected = selectedSupplierId !== '' && id === String(selectedSupplierId);
            if(selected) selectedExists = true;
            options += '<option value="' + id + '"' + (selected ? ' selected' : '') + '>' + escAttr(supplier.name) + '</option>';
        });

        $supplier.html(options);
        $supplier.val(selectedExists ? String(selectedSupplierId) : '').trigger('change');
    }

    function applySupplierSelect2($sel){
        if(!$sel || !$sel.length) return;
        if($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
        let opts = {
            width: '100%',
            placeholder: 'Pilih Supplier...',
            allowClear: true,
            dropdownParent: $('#editPurchaseModal .modal-content')
        };
        $sel.select2(opts);
    }

    function applyUnitSelect2($sel){
        if(!$sel || !$sel.length) return;
        if($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
        let opts = {
            width: '100%',
            placeholder: 'Pilih Satuan...',
            allowClear: true
        };
        if($sel.closest('#editPurchaseModal').length){
            opts.dropdownParent = $('#editPurchaseModal .modal-content');
        }
        $sel.select2(opts);
        $sel.off('select2:open.unitDropdown').on('select2:open.unitDropdown', function(){
            $('.select2-container--open .select2-dropdown').addClass('unit-select-dropdown');
        });
    }

    function initProductSelect(sel){
        if(!sel || typeof $ === 'undefined') return;
        applyItemSelect2($(sel));
    }

    function initUnitSelect(sel){
        if(!sel || typeof $ === 'undefined') return;
        applyUnitSelect2($(sel));
    }

    function initEditSelects(){
        document.querySelectorAll('#itemsContainerEdit .product-select').forEach(function(sel){
            applyItemSelect2($(sel));
        });
        document.querySelectorAll('#itemsContainerEdit .unit-select').forEach(function(sel){
            applyUnitSelect2($(sel));
        });
        let $supplier = $('#editPurchaseForm select[name="supplier_id"]');
        let selectedSupplierId = $supplier.data('selected') || '';
        refreshSupplierOptions($supplier, selectedSupplierId);
        applySupplierSelect2($supplier);
        updatePurchaseItemNumbers(document.getElementById('itemsContainerEdit'));
    }

    document.addEventListener('DOMContentLoaded', function(){
        document.querySelectorAll('#itemsContainer .product-select').forEach(initProductSelect);
        document.querySelectorAll('#itemsContainer .unit-select').forEach(initUnitSelect);
        updatePurchaseItemCount();
        updatePurchaseItemNumbers(document.getElementById('itemsContainer'));
    });

    const panelToggle = document.getElementById('panelToggle');

    // seluruh area toggle bisa diklik (kecuali switch langsung)
    const panelToggleWrap = document.querySelector('.panel-toggle-wrap');
    if(panelToggleWrap){
        panelToggleWrap.addEventListener('click', function(e){
            if(e.target.closest('.switch-toggle')) return;
            panelToggle.checked = !panelToggle.checked;
            panelToggle.dispatchEvent(new Event('change'));
        });
    }

    panelToggle.addEventListener('change', function(){

        const formMode = document.getElementById('formMode');
        const editMode = document.getElementById('editMode');

        const labelForm = document.getElementById('labelForm');
        const labelEdit = document.getElementById('labelEdit');

        if(this.checked){
            formMode.classList.remove('active');
            editMode.classList.add('active');

            labelForm.classList.remove('active');
            labelEdit.classList.add('active');

            /* Selalu muat ulang tiap pindah ke Edit supaya isinya selalu
               terbaru (realtime) tanpa refresh halaman. */
            loadPurchaseTable();
        }else{
            editMode.classList.remove('active');
            formMode.classList.add('active');

            labelEdit.classList.remove('active');
            labelForm.classList.add('active');
        }

    });

    /* ---------- DataTable ---------- */

    /* Breakpoint, pager, dan chip info sekarang milik helper bersama
       script/datatable-compact.js, sama seperti halaman Master. Jadi angka
       575.98 tidak lagi ditulis ulang di file ini - kalau suatu saat
       berubah, cukup diubah satu tempat. */
    function isPurchaseMobile(){
        return MP_TABLE.isMobile();
    }

    let purchaseIsMobile = isPurchaseMobile();

    function positionPurchaseActions(mobile){
        $('#purchaseTable tbody tr.purchase-row').each(function(){
            const $row = $(this);
            const $actions = $row.find('.mp-actions');
            const $target = mobile ? $row.find('.mp-meta-bottom') : $row.children('td:last-child');

            if($actions.length && $target.length && $actions.parent()[0] !== $target[0]){
                $target.append($actions);
            }
        });
    }

    function purchaseDataTable(){
        const mobile = isPurchaseMobile();

        const options = {
            pageLength: 5,
            lengthMenu: [[5,10,25,50],[5,10,25,50]],

            /* Pager kustom dari script/datatable-compact.js: 3 nomor di
               mobile, 5 di tablet/desktop, halaman 1 & terakhir dikunci di
               dua ujung, dan "…" hanya muncul kalau memang ada nomor yang
               disembunyikan. Bentuk pil & warnanya sudah diatur di
               css/components/datatable-premium.css. */
            pagingType: "mp_compact",

            /* Chip "Menampilkan 1-5 dari 137 daftar belanja", plus
               "dari N daftar belanja" kalau sedang difilter. */
            infoCallback: MP_TABLE.infoCallback('daftar belanja'),

            searchDelay: 250,

            /* Opsi "responsive: true" DIHAPUS. Opsi itu hanya dibaca oleh
               extension Responsive (responsive.dataTables.min.js) yang
               TIDAK dimuat di script/headscript.php - yang ada hanya
               jquery.dataTables.min.js + dataTables.bootstrap5.min.js,
               jadi nilainya diam-diam diabaikan. Responsif di halaman ini
               ditangani manual: tukar "dom" saat breakpoint mobile
               (lihat bawah) + overflow-x pada kolom tabel. */
            autoWidth: false,

            /* Pertahankan urutan server: data descending dan nomor urut
               ascending dari baris paling atas. */
            order: [],
            ordering: true,
            language:{
                search:"",
                searchPlaceholder:"Cari daftar belanja...",

                /* Panah Previous/Next memakai glyph, bukan teks bawaan.
                   Pada rentang 9 pil, dua pil TEKS ("Previous"/"Next")
                   memakan ~150px dari baris pager sementara sisa ruang di
                   layar 320-360px cuma ~290-330px. Aksesibilitas tetap
                   terjaga: aria-label dibacakan bahasa Indonesia lewat
                   oAria.paginate di bawah. */
                paginate:{
                    previous:"&#8249;",  // ‹
                    next:"&#8250;"       // ›
                },

                /* Label yang dibacakan screen reader tetap bahasa Indonesia. */
                oAria:{
                    paginate:{
                        pageLabel:"Halaman {page}",
                        previous:"Halaman sebelumnya",
                        next:"Halaman berikutnya"
                    }
                },

                zeroRecords: `
                    <div class="empty-search">
                        <img src="../../assets/img/illustrations/empty-data.png" class="empty-img">
                        <div class="empty-title">Purchase tidak ditemukan</div>
                        <div class="empty-sub">
                            Coba gunakan kata kunci lain
                        </div>
                    </div>
                `,

                emptyTable: `
                    <div class="empty-search">
                        <img src="../../assets/img/illustrations/empty-data.png" class="empty-img">
                        <div class="empty-title">Belum ada data list belanja</div>
                        <div class="empty-sub">
                            Silakan buat list belanja terlebih dahulu
                        </div>
                    </div>
                `
            }
        };

        /* Mobile pakai "fltip": search + show entries + tabel + baris info
           chip + pagination. "l" dan "i" ikut dirender supaya user bisa
           menaikkan jumlah baris dan tahu posisinya di daftar tanpa
           harus scroll ke atas.

           "dom" HANYA di-set untuk mobile. Di desktop/tablet TIDAK di-set,
           sama seperti keempat halaman Master, jadi wrapper .row + .col-*
           bawaan DataTables Bootstrap 5 yang dipakai:

             <'row'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'row dt-row'
             <'col-sm-12'tr>><'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>

           Wrapper itu yang bikin css/components/datatable-premium.css bisa
           meratakan baris atas (Show n entries kiri + search kanan) dan
           baris bawah (chip info kiri + pagination kanan). DULU halaman ini
           memakai dom custom "<'dt-top'<'dl'l><'df'f>>rt<'dt-bot'i<'dt-pag'p>>"
           yang menghilangkan wrapper tersebut, sehingga tampilannya beda dari
           halaman Master. */
        if(mobile) options.dom = "fltip";

        positionPurchaseActions(mobile);
        const dt = $('#purchaseTable').DataTable(options);

        dt.columns.adjust();

        return dt;
    }

    function loadPurchaseTable(){
        /* --- Ambil state SEBELUM markup ditimpa -------------------------------
           Dulu state tidak disimpan sama sekali, jadi setiap loadPurchaseTable()
           (setelah simpan / edit daftar belanja) tabel lompat balik ke
           halaman 1 DAN filter pencarian ikut hilang.

           Penting diambil di sini: setelah innerHTML diganti, node
           <table id="purchaseTable"> yang lama ikut terbuang. isDataTable()
           mencari node berdasarkan identitas (o.nTable === t), jadi
           sesudah itu isDataTable('#purchaseTable') sudah false dan
           state-nya tidak bisa diambil lagi. */
        const prev = $.fn.DataTable.isDataTable('#purchaseTable')
            ? $('#purchaseTable').DataTable()
            : null;

        const keep = prev ? {
            page: prev.page(),
            keyword: prev.search(),
            length: prev.page.len()
        } : null;

        fetch('restock-table.php')
        .then(res => res.text())
        .then(html => {
            /* destroy dulu, node lama masih terpasang jadi aman. Kalau
               dibiarkan, instance-nya menumpuk di registry
               DataTable.settings setiap reload. Sesudahnya baris
               innerHTML = html menghapus node lama itu.

               DULU urutannya terbalik (innerHTML dulu, destroy belakangan)
               sehingga isDataTable() selalu false dan tidak ada yang
               pernah ikut di-destroy. */
            if(prev) prev.destroy();

            document.getElementById('purchase-table').innerHTML = html;

            // Tunggu DOM + CSS terinisialisasi (tanpa arbitrary delay)
            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    purchaseIsMobile = isPurchaseMobile();

                    const dt = purchaseDataTable();

                    if(keep){
                        dt.page.len(keep.length)
                          .search(keep.keyword)
                          .page(keep.page)
                          .draw(false);
                    }
                });
            });
        });
    }

    function updatePurchaseWorkflowStatus($row, incompleteItems, receipt, used){
        const status = used
            ? {
                className: 'status-complete',
                icon: 'fa-circle-check',
                label: 'Selesai',
                title: 'Sudah divalidasi dan direstock'
            }
            : receipt
                ? {
                    className: 'status-restock',
                    icon: 'fa-truck-ramp-box',
                    label: 'Perlu restock',
                    title: 'Receipt sudah dibuat. Tekan tombol restock untuk melanjutkan'
                }
                : incompleteItems > 0
                    ? {
                        className: 'status-incomplete',
                        icon: 'fa-triangle-exclamation',
                        label: 'Data belum lengkap',
                        title: incompleteItems + ' item belum memiliki supplier dan/atau nomor invoice. Tekan Edit untuk melengkapi'
                    }
                    : {
                        className: 'status-receipt',
                        icon: 'fa-receipt',
                        label: 'Buat receipt',
                        title: 'Data lengkap. Buka Edit untuk membuat receipt'
                    };
        const $status = $row.find('.purchase-workflow-status');
        $status
            .removeClass('status-complete status-restock status-incomplete status-receipt')
            .addClass(status.className)
            .attr('title', status.title)
            .attr('aria-label', status.title)
            .html(
                '<i class="fas ' + status.icon + '" aria-hidden="true"></i>' +
                '<span class="workflow-label">' + status.label + '</span>'
            );
    }

    function updatePurchaseTableRow(summary){
        if(!$.fn.DataTable.isDataTable('#purchaseTable')) return;

        const purchaseId = String(summary.purchase_id || '');
        const dt = $('#purchaseTable').DataTable();
        const $row = dt.rows().nodes().to$().filter(function(){
            return String(this.getAttribute('data-id')) === purchaseId;
        });
        if(!$row.length) return;

        const $purchaseRow = $row.first();
        const totalItems = Number(summary.total_items) || 0;
        const totalPrice = Number(summary.total_price) || 0;
        const receipt = summary.receipt ? String(summary.receipt) : '';
        const incompleteItems = Number(summary.incomplete_items) || 0;
        const used = Number(summary.used_flag) === 1;
        const formattedPrice = 'Rp ' + totalPrice.toLocaleString('id-ID');
        updatePurchaseWorkflowStatus($purchaseRow, incompleteItems, receipt, used);

        if(receipt){
            $purchaseRow.find('.purchase-box-text > .text-muted').remove();
            $purchaseRow.addClass('has-receipt');
            $purchaseRow.find('.printPurchaseBtn').remove();
            let $badge = $purchaseRow.find('.table-receipt-badge');
            if(!$badge.length){
                $badge = $(`
                    <span class="purchase-receipt-badge table-receipt-badge mt-1">
                        <i class="fas fa-circle-check"></i>
                        <span><small>RECEIPT</small><strong></strong></span>
                    </span>
                `);
                $purchaseRow.find('.purchase-box-text > .fw-bold').after($badge);
            }
            $badge.find('strong').text(receipt);
        }

        $purchaseRow.find('.note-badge').html('<i class="fas fa-box"></i> ' + totalItems);
        $purchaseRow.find('.created-badge').html('<i class="fas fa-money-bill"></i> ' + formattedPrice);
        $purchaseRow.find('.mp-meta-item').has('i.fa-box').html('<i class="fas fa-box"></i> ' + totalItems + ' item');
        $purchaseRow.find('.mp-meta-total-value').text(formattedPrice);

        if(used){
            $purchaseRow.addClass('is-restocked');
            $purchaseRow.find('.btn-delete').remove();
            $purchaseRow.find('.restockPurchaseBtn')
                .removeClass('btn-restock')
                .addClass('btn-restocked')
                .attr('title', 'Sudah direstock ke stok gudang')
                .html('<i class="fas fa-circle-check"></i>');
        }else if(receipt){
            $purchaseRow.find('.btn-delete').remove();
            if(!$purchaseRow.find('.restockPurchaseBtn').length){
                const $restock = $('<button type="button" class="action-btn btn-restock restockPurchaseBtn" title="Validasi &amp; Restock ke stok gudang"><i class="fas fa-truck-ramp-box"></i></button>');
                $restock.attr('data-id', purchaseId).attr('data-date', $purchaseRow.attr('data-date') || '');
                $purchaseRow.find('.mp-actions').append($restock);
            }
        }

        dt.row($purchaseRow.get(0)).invalidate('dom').draw(false);
        if(window.notifyPurchaseWorkflowChanged) window.notifyPurchaseWorkflowChanged();
    }

    // Update baris purchase menjadi state "restocked" tanpa reload tabel.
    // Animasi smooth: tombol berubah, class ditambahkan, pulse effect.
    function markPurchaseRestocked(purchaseId){
        if(!$.fn.DataTable.isDataTable('#purchaseTable')) return;

        const $table = $('#purchaseTable');
        const $row = $table.find('tr[data-id="' + purchaseId + '"]');
        
        if(!$row.length){
            // Fallback: row tidak ada di halaman saat ini (filtered/pagination),
            // atau markup belum punya data-id — reload tabel
            loadPurchaseTable();
            return;
        }

        // Tambah class restocked dengan animasi pulse
        $row.addClass('is-restocked').css('animation', 'restockPulse 0.6s ease');
        updatePurchaseWorkflowStatus($row, 0, true, true);
        
        // Keep Edit available; only remove Delete and mark the receipt restocked.
        const $actions = $row.find('.mp-actions');
        $actions.find('.btn-delete').fadeOut(300, function(){ $(this).remove(); });
        
        const $restockBtn = $actions.find('.restockPurchaseBtn');
        $restockBtn.removeClass('btn-restock')
                   .addClass('btn-restocked')
                   .attr('title', 'Sudah direstock ke stok gudang')
                   .html('<i class="fas fa-circle-check"></i>')
                   .css({transform: 'scale(1.1)', transition: 'transform 0.3s ease'});
        
        setTimeout(() => $restockBtn.css('transform', 'scale(1)'), 300);

        // Tambah meta chip "Stok masuk" di mobile summary
        const $meta = $row.find('.mp-meta');
        if($meta.length && !$meta.find('.mp-meta-chip-restocked').length){
            $meta.find('.mp-meta-item').last().after(`
                <span class="mp-meta-item mp-meta-chip-restocked" style="animation: fadeInScale 0.4s ease;">
                    <i class="fas fa-circle-check"></i>
                    Stok masuk
                </span>
            `);
        }
    }

    /* Rebuild tabel saat pindah mobile <-> desktop.
       Re-init in-place (tanpa fetch): data yang sama tetap tampil, jadi
       tidak ada flash kosong tiap kali jendela di-resize. */
    let purchaseResizeTimer;
    window.addEventListener('resize', function(){
        clearTimeout(purchaseResizeTimer);
        purchaseResizeTimer = setTimeout(function(){
            if(isPurchaseMobile() === purchaseIsMobile) return;
            if(!$.fn.DataTable.isDataTable('#purchaseTable')) return;

            const current = $('#purchaseTable').DataTable();
            const page = current.page();
            const keyword = current.search();
            const length = current.page.len();

            current.destroy();

            purchaseIsMobile = isPurchaseMobile();
            const dt = purchaseDataTable();
            dt.page.len(length)
              .search(keyword)
              .page(page)
              .draw(false);
        }, 250);
    });

    function addItem()
    {
        let html = `
            <div class="item-row row mb-3">

                <div class="col-md-3 item-product">
                    <div class="input-group-modern">
                        <div class="item-number" aria-label="Nomor item">01</div>
                        <div class="input-icon input-icon-product">
                            <i class="fas fa-box"></i>
                        </div>
                        <select
                            name="product_id[]"
                            class="form-control product-select"
                            placeholder="Nama Produk"
                            required>
                            ${buildProductOptions('')}
                        </select>
                    </div>
                </div>

                <div class="col-md-2">
                    <div class="input-group-modern">
                        <div class="input-icon input-icon-qty">
                            <i class="fas fa-cubes"></i>
                        </div>
                        <input type="number"
                            name="qty_buy[]"
                            class="form-control"
                            step="1"
                            placeholder="Qty"
                            required>
                    </div>
                </div>

                <div class="col-md-2">
                    <div class="input-group-modern">
                        <div class="input-icon input-icon-unit">
                            <i class="fas fa-balance-scale"></i>
                        </div>
                        <select
                            name="unit_buy[]"
                            class="form-control unit-select"
                            placeholder="Satuan"
                            required>
                            ${buildUnitOptions('')}
                        </select>
                    </div>
                </div>

                <div class="col-md-4 item-price">
                    <div class="input-group-modern">
                        <div class="input-icon input-icon-price">
                            <i class="fas fa-wallet"></i>
                        </div>
                        <input type="number"
                            name="price_buy[]"
                            class="form-control"
                            placeholder="Total Harga Produk"
                            step="any"
                            min="0">
                    </div>
                </div>

                <div class="col-md-1 item-remove">
                    <div class="input-group-modern">
                        <button type="button"
                                class="input-icon input-icon-danger"
                                onclick="removeItem(this)">
                            <i class="fas fa-trash"></i>
                            <span>Hapus</span>
                        </button>
                    </div>
                </div>

            </div>
        `;

        document
            .getElementById('itemsContainer')
            .insertAdjacentHTML('beforeend', html);

        const row = document.querySelector('#itemsContainer .item-row:last-child');
        let last = row.querySelector('select.product-select');
        initProductSelect(last);
        let lastUnit = row.querySelector('select.unit-select');
        initUnitSelect(lastUnit);
        updatePurchaseItemCount();
        return row;
    }

    function addItemEdit()
    {
        let html = `
            <div class="item-row mb-3 border rounded-3 p-3">

                <input type="hidden"
                    name="item_id[]"
                    value="">

                <div class="row g-3 align-items-end">
                <div class="col-md-4 item-product">
                    <div class="input-group-modern">
                        <div class="item-number" aria-label="Nomor item">01</div>
                        <div class="input-icon input-icon-product">
                            <i class="fas fa-box"></i>
                        </div>
                        <select
                            name="product_id[]"
                            class="form-control product-select"
                            placeholder="Nama Produk"
                            required>
                            ${buildProductOptions('')}
                        </select>
                    </div>
                </div>

                <div class="col-md-2">
                    <div class="input-group-modern">
                        <div class="input-icon input-icon-qty">
                            <i class="fas fa-cubes"></i>
                        </div>
                        <input type="number"
                            name="qty_buy[]"
                            class="form-control"
                            placeholder="Qty"
                            min="0"
                            required>
                    </div>
                </div>

                <div class="col-md-2">
                    <div class="input-group-modern">
                        <div class="input-icon input-icon-unit">
                            <i class="fas fa-balance-scale"></i>
                        </div>
                        <select
                            name="unit_buy[]"
                            class="form-control unit-select"
                            placeholder="Satuan"
                            required>
                            ${buildUnitOptions('')}
                        </select>
                    </div>
                </div>

                <div class="col-md-4 item-price">
                    <div class="input-group-modern">
                        <div class="input-icon input-icon-price">
                            <i class="fas fa-wallet"></i>
                        </div>
                        <input type="number"
                            name="price_buy[]"
                            class="form-control"
                            placeholder="Total Harga Produk"
                            min="0"
                            value="">
                    </div>
                </div>

                <div class="col-md-1 item-remove">
                    <div class="input-group-modern">
                        <button type="button"
                                class="input-icon input-icon-danger"
                                onclick="removeItem(this)">
                            <i class="fas fa-trash"></i>
                            <span>Hapus</span>
                        </button>
                    </div>
                </div>

                </div>

            </div>
        `;

        document
            .querySelector('#itemsContainerEdit')
            .insertAdjacentHTML('beforeend', html);

        let last = document.querySelector('#itemsContainerEdit .item-row:last-child select.product-select');
        applyItemSelect2($(last));
        let lastUnit = document.querySelector('#itemsContainerEdit .item-row:last-child select.unit-select');
        applyUnitSelect2($(lastUnit));
        updateEditPurchaseTotal();
        updatePurchaseItemNumbers(document.getElementById('itemsContainerEdit'));
    }

    function removeItem(button)
    {
        button.closest('.item-row').remove();
        updatePurchaseItemCount();
        updateEditPurchaseTotal();
        updatePurchaseItemNumbers(document.getElementById('itemsContainer'));
        updatePurchaseItemNumbers(document.getElementById('itemsContainerEdit'));
    }

    function prefillRequestShortages(){
        if(!RESTOCK_REQUEST_ITEMS.length) return;

        const container = document.getElementById('itemsContainer');
        container.querySelectorAll('.product-select, .unit-select').forEach(function(select){
            const $select = $(select);
            if($select.hasClass('select2-hidden-accessible')) $select.select2('destroy');
        });
        container.innerHTML = '';

        RESTOCK_REQUEST_ITEMS.forEach(function(item){
            const row = addItem();
            const productSelect = row.querySelector('.product-select');
            productSelect.value = String(item.product_id);
            $(productSelect).trigger('change');

            const unitSelect = row.querySelector('.unit-select');
            const availableUnits = PRODUCT_UNITS[String(item.product_id)] || [];
            const preferredUnit = availableUnits.find(function(unit){
                return String(unit).toLowerCase() === String(item.unit || '').toLowerCase();
            }) || availableUnits[0] || '';
            $(unitSelect).val(preferredUnit).trigger('change');

            row.querySelector('input[name="qty_buy[]"]').value = String(item.shortage);
            row.querySelector('input[name="price_buy[]"]').placeholder = 'Isi total harga pembelian';
        });

        updatePurchaseItemCount();
        updatePurchaseItemNumbers(container);
    }

    prefillRequestShortages();
</script>

<!-- Script Edit -->
<script>
    // OPEN EDIT MODAL
    $(document).on('click','.editPurchaseBtn',function(){

        let id = $(this).data('id');

        $('#editPurchaseModal').modal('show');

        document.getElementById('editPurchaseContent').innerHTML = `
            <div class="text-center py-5">
                <i class="fas fa-spinner fa-spin fa-2x text-secondary"></i>
            </div>
        `;

        fetch('restock-edit.php?id=' + id)
        .then(res => res.text())
        .then(html => {
            document.getElementById('editPurchaseContent').innerHTML = html;
            initEditSelects();
            updateEditPurchaseTotal();
            if($('#editPurchaseForm').attr('data-is-locked') === '1'){
                $('#itemsContainerEdit :input, #editPurchaseForm select[name="supplier_id"], #editPurchaseForm input[name="invoice_no"]').prop('disabled', true);
                $('#editPurchaseForm .mp-add-footer').remove();
            }
        });

    });

    function validateEditPurchaseForm(){
        let valid = true;
        const supplier = $('#editPurchaseContent select[name="supplier_id"]');
        const invoiceNo = $('#editPurchaseContent input[name="invoice_no"]');

        if(!supplier.val()){
            QToast('Error', 'Supplier wajib dipilih', 'error');
            return false;
        }
        if(!invoiceNo.val() || !String(invoiceNo.val()).trim()){
            QToast('Error', 'No invoice wajib diisi', 'error');
            return false;
        }

        $('#editPurchaseContent .item-row').each(function(){
            let r = $(this);
            let sel = r.find('select[name="product_id[]"]');
            let qty = r.find('input[name="qty_buy[]"]');
            let unit = r.find('select[name="unit_buy[]"]');
            let priceBuy = r.find('input[name="price_buy[]"]');

            if(!sel.val()){
                QToast('Error', 'Nama produk wajib dipilih', 'error');
                valid = false;
                return false;
            }
            if(!qty.val() || !String(qty.val()).trim()){
                QToast('Error', 'Qty wajib diisi', 'error');
                valid = false;
                return false;
            }
            if(!unit.val() || !String(unit.val()).trim()){
                QToast('Error', 'Satuan wajib diisi', 'error');
                valid = false;
                return false;
            }
            if(!priceBuy.val() || !String(priceBuy.val()).trim()){
                QToast('Error', 'Total harga produk wajib diisi', 'error');
                valid = false;
                return false;
            }
        });
        return valid;
    }

    function saveEditPurchaseForm(form){
        const formData = form instanceof FormData ? form : new FormData(form);
        const id = formData.get('id');
        return fetch('restock-action.php?action=update&id=' + encodeURIComponent(id), {
            method: 'POST',
            body: formData
        }).then(function(response){ return response.json(); });
    }

    // Edit Action
    $(document).on('submit','#editPurchaseForm',function(e){
        e.preventDefault();
        if(!validateEditPurchaseForm()) return;

        saveEditPurchaseForm(this)
        .then(function(result){
            if(result.status === 'success'){
                updatePurchaseTableRow(result);
                QToast('Berhasil', 'Data berhasil diperbarui', 'success');
            }else{
                QToast('Gagal', result.msg || 'Terjadi kesalahan', 'error');
            }
        })
        .catch(function(error){
            console.error('Gagal memperbarui daftar belanja:', error);
            QToast('Error', 'Gagal memproses update', 'error');
        });
    });

    $(document).on('click', '#createReceiptBtn', async function(){
        const form = document.getElementById('editPurchaseForm');
        if(!form || !validateEditPurchaseForm()) return;

        const formNumber = $('#editPurchaseContent .purchase-form-badge strong').text().trim();
        const receiptNumber = formNumber.replace(/^FORM-/, 'RECEIPT-');
        const confirmation = await QConfirm(
            'Konfirmasi Pembuatan Receipt',
            `Perubahan terbaru pada form ${formNumber} akan disimpan terlebih dahulu, lalu dibuat menjadi receipt penerimaan ${receiptNumber}. Periksa detail sebelum melanjutkan.`,
            {
                confirmText: 'Ya, buat receipt',
                cancelText: 'Periksa kembali',
                icon: 'fa-file-circle-check',
                confirmClass: 'q-confirm-btn-success',
                iconClass: 'q-confirm-icon-info'
            }
        );
        if(!confirmation) return;

        const button = this;
        const formData = new FormData(form);
        const purchaseId = formData.get('id');
        const formControls = $('#editPurchaseForm :input, #editPurchaseForm .mp-add-footer button');
        const overlay = document.getElementById('receiptProcessing');
        const progress = document.getElementById('receiptProcessingProgress');
        const steps = $('#receiptProcessing [data-receipt-step]');
        button.disabled = true;
        formControls.prop('disabled', true);
        overlay.hidden = false;
        overlay.classList.remove('is-success');
        document.getElementById('receiptProcessingIcon').innerHTML = '<i class="fas fa-receipt"></i>';
        document.getElementById('receiptProcessingTitle').textContent = 'Menyiapkan receipt';
        document.getElementById('receiptProcessingMessage').textContent = 'Menyimpan perubahan pembelian...';
        progress.style.width = '22%';
        steps.removeClass('is-active is-done').filter('[data-receipt-step="save"]').addClass('is-active');

        try {
            const saveResult = await saveEditPurchaseForm(formData);
            if(saveResult.status !== 'success') throw new Error(saveResult.msg || 'Gagal menyimpan pembelian');
            updatePurchaseTableRow(saveResult);

            steps.filter('[data-receipt-step="save"]').removeClass('is-active').addClass('is-done');
            steps.filter('[data-receipt-step="create"]').addClass('is-active');
            progress.style.width = '58%';
            document.getElementById('receiptProcessingTitle').textContent = 'Membuat receipt';
            document.getElementById('receiptProcessingMessage').textContent = 'Menautkan nomor receipt ke form pembelian...';
            const receiptResponse = await fetch('restock-action.php?action=create_receipt', {
                method: 'POST',
                body: new URLSearchParams({id: purchaseId})
            });
            const receiptResult = await receiptResponse.json();
            if(!receiptResponse.ok || receiptResult.status !== 'success'){
                throw new Error(receiptResult.msg || 'Gagal membuat receipt');
            }

            $('#editPurchaseContent .purchase-form-badges').append(`
                <span class="purchase-receipt-badge">
                    <i class="fas fa-circle-check"></i>
                    <span><small>FORM RECEIPT</small><strong></strong></span>
                </span>
            `);
            $('#editPurchaseContent .purchase-receipt-badge strong').text(receiptResult.receipt);
            $('#editPurchaseContent .purchase-receipt-badge').addClass('receipt-badge-success');
            $('#createReceiptBtn').replaceWith(`
                <button type="button" class="btn btn-receipt-print" data-print-purchase="${receiptResult.purchase_id}" title="Buka PDF receipt untuk dicetak atau diunduh">
                    <i class="fas fa-download"></i><span>Buka PDF Receipt</span>
                </button>
            `);
            $('#editPurchaseForm')
                .attr('data-has-receipt', '1')
                .attr('data-is-locked', '1');
            $('#editPurchaseForm .purchase-receipt-toolbar').after(`
                <div class="alert alert-success py-2 purchase-locked-notice">
                    <i class="fas fa-lock me-1"></i>
                    Receipt sudah dibuat. Detail pembelian dikunci dan tidak dapat diubah.
                </div>
            `);
            $('#editPurchaseForm .purchase-edit-notice').remove();
            $('#itemsContainerEdit :input').prop('disabled', true);
            $('#itemsContainerEdit .item-remove').remove();
            $('#editPurchaseForm .mp-add-footer').remove();
            steps.filter('[data-receipt-step="create"]').removeClass('is-active').addClass('is-done');
            steps.filter('[data-receipt-step="done"]').addClass('is-active is-done');
            progress.style.width = '100%';
            overlay.classList.add('is-success');
            document.getElementById('receiptProcessingIcon').innerHTML = '<i class="fas fa-check"></i>';
            document.getElementById('receiptProcessingTitle').textContent = 'Receipt berhasil dibuat';
            document.getElementById('receiptProcessingMessage').textContent = receiptResult.receipt;
            window.setTimeout(function(){ overlay.hidden = true; }, 900);
            updatePurchaseTableRow(receiptResult);
            QToast('Berhasil', receiptResult.msg, 'success');
        } catch(error) {
            console.error('Gagal membuat receipt pembelian:', error);
            overlay.hidden = true;
            button.disabled = false;
            formControls.prop('disabled', false);
            QToast('Gagal', error.message || 'Receipt tidak dapat dibuat', 'error');
        }
    });

    // RESTOCK (validasi) MODAL
    $(document).on('click','.restockPurchaseBtn',function(){

        let id = $(this).data('id');

        $('#restockModal').modal('show');

        document.getElementById('restockContent').innerHTML = `
            <div class="text-center py-5">
                <i class="fas fa-spinner fa-spin fa-2x text-secondary"></i>
            </div>
        `;

        fetch('restock-view.php?id=' + id)
        .then(res => res.text())
        .then(html => {
            document.getElementById('restockContent').innerHTML = html;
        });

    });

    // Kunci modal + blur halaman belakang selama proses validasi
    let restockBusy = false;

    function setRestockBusy(on){
        restockBusy = on;
        document.body.classList.toggle('restock-busy', on);
    }

    $('#restockModal').on('hide.bs.modal', function(e){
        if(restockBusy) e.preventDefault();
    });

    // Validasi & Restock Action
    $(document).on('submit','#restockValidateForm',function(e){
        e.preventDefault();

        let form = $(this);

        // Konfirmasi dulu supaya tidak sembarangan klik
        QConfirm(
            'Validasi & Restock?',
            'Qty pada daftar belanja ini akan masuk ke Stok Gudang. Setelah divalidasi, data tidak dapat diubah lagi.',
            {
                confirmText:'Ya, Restock',
                cancelText:'Batal',
                icon:'fa-truck-ramp-box',
                confirmClass:'q-confirm-btn-success',
                iconClass:'q-confirm-icon-warning'
            }
        ).then(function(ok){
            if(!ok) return;
            runRestockValidate(form);
        });
    });

    function runRestockValidate(form){
        let formData = new FormData(form[0]);

        let btn = form.find('.btn-validate-restock');
        btn.prop('disabled', true).addClass('is-loading');
        btn.find('span').text('Memproses...');
        btn.find('i').attr('class', 'fas fa-circle-notch fa-spin');

        let processing = $('#restockProcessing');
        let rpText = $('#rpText');
        let rpSteps = $('.rp-step', processing);
        let rpBar = $('#rpBarFill');

        let DUR = 4800;
        let phaseMs = DUR / 3;
        let started = Date.now();

        rpSteps.removeClass('is-running is-done is-waiting').addClass('is-waiting');
        rpBar.css('width', '0%');

        let stepTitles = [
            'Memvalidasi daftar belanja...',
            'Menambahkan ke Stok Gudang...',
            'Mengunci data restock...'
        ];

        function runPhase(i){
            if(i > 0){
                rpSteps.eq(i - 1).removeClass('is-running').addClass('is-done');
            }
            rpSteps.eq(i).removeClass('is-waiting').addClass('is-running');
            rpBar.css('width', Math.round(((i + 1) / 3) * 100) + '%');
            rpText.text(stepTitles[i]);
        }

        setRestockBusy(true);
        processing.prop('hidden', false);
        runPhase(0);

        let timers = [];
        for(let i = 1; i < 3; i++){
            timers.push(setTimeout(function(){ if(i < 3) runPhase(i); }, phaseMs * i));
        }

        timers.push(setTimeout(function(){
            rpSteps.eq(2).removeClass('is-running').addClass('is-done');
            rpBar.css('width', '100%');
            rpText.text('Selesai');
        }, DUR));

        function cancelTimers(){
            timers.forEach(clearTimeout);
        }

        // Animasi sukses di dalam overlay processing: ring berubah jadi
        // checkmark besar + badge checklist di atasnya + burst partikel
        // + semua step hijau.
        function showRestockSuccess(processing, rpSteps, rpBar, rpText){
            rpSteps.removeClass('is-running').addClass('is-done');
            rpBar.css('width', '100%');
            rpText.text('Data berhasil direstock!');

            // Ring jadi checkmark statis besar dengan glow, icon check
            // putih di tengah lingkaran hijau
            let ring = processing.find('.rp-ring');
            ring.css('animation', 'none');
            ring.addClass('rp-ring-success');
            ring.html('<i class="fas fa-check"></i>');

            // Burst partikel (12 buah, posisi acak)
            let burst = $('<div class="rp-burst"></div>');
            for(let i = 0; i < 12; i++){
                let ang = (i / 12) * 360;
                burst.append('<span class="rp-particle" style="--ang:' + ang + 'deg;--i:' + i + '"></span>');
            }
            processing.append(burst);

            // Overlay jadi tema sukses
            processing.addClass('rp-success');

            // Hapus partikel setelah animasi selesai
            setTimeout(function(){ burst.remove(); }, 1400);
        }

        fetch('restock-action.php?action=validate',{
            method:'POST',
            body:formData
        })
        .then(res => res.json())
        .then(res => {

            let remain = Math.max(0, DUR - (Date.now() - started));

            setTimeout(function(){

                cancelTimers();

                if(res.status === 'success'){
                    if(window.notifyPurchaseWorkflowChanged) window.notifyPurchaseWorkflowChanged();

                    // Animasi sukses spektakuler: ring jadi checkmark besar,
                    // confetti burst, semua step hijau, glow effect
                    showRestockSuccess(processing, rpSteps, rpBar, rpText);

                    // Setelah animasi sukses selesai (1.5s), sembunyikan
                    // overlay lalu isi field + tunggu 3s sebelum tutup modal
                    setTimeout(function(){
                        processing.prop('hidden', true);

                        // Isi field qty stock / remaining qty / unit stock langsung
                        // (tanpa animasi berjenjang) begitu proses selesai
                        form.find('.rv-field').each(function(){
                            let el = $(this);
                            let val = el.attr('data-value');
                            el.text(val !== undefined && val !== '' ? val : '—').addClass('is-filled');
                        });

                        // Ganti tombol validasi dengan alert permanen
                        form.find('.restock-view-footer').html(`
                            <div class="restock-alert-done">
                                <i class="fas fa-shield-halved"></i>
                                <span>Data sudah masuk ke stok gudang dan tidak dapat diubah.</span>
                            </div>
                        `);

                        form.find('.restock-notice').addClass('restock-notice-done')
                            .html(`
                                <i class="fas fa-circle-check"></i>
                                <div>
                                    <strong>Sudah direstock.</strong>
                                    Data sudah masuk ke <b>Stok Gudang</b> dan tidak dapat diubah lagi.
                                </div>
                            `);

                        QToast('Berhasil', res.msg || 'Restock berhasil', 'success');

                        setRestockBusy(false);

                        // Modal tetap tampil 3 detik supaya user melihat hasil
                        // konversi, lalu ditutup smooth. Tabel diperbarui realtime
                        // tanpa reload penuh.
                        setTimeout(function(){
                            $('#restockModal').modal('hide');
                            markPurchaseRestocked(formData.get('id'));
                        }, 3000);
                    }, 1500);

                }else{

                    processing.prop('hidden', true);

                    btn.prop('disabled', false).removeClass('is-loading');
                    btn.find('span').text('Validasi & Restock');
                    btn.find('i').attr('class', 'fas fa-circle-check');

                    QToast('Gagal', res.msg || 'Terjadi kesalahan', 'error');

                    setRestockBusy(false);

                }

            }, remain);

        })
        .catch(() => {
            cancelTimers();
            processing.prop('hidden', true);
            btn.prop('disabled', false).removeClass('is-loading');
            btn.find('span').text('Validasi & Restock');
            btn.find('i').attr('class', 'fas fa-circle-check');
            QToast('Error', 'Gagal memproses restock', 'error');
            setRestockBusy(false);
        });
    }

    // Delete Action
    $(document).on('click','.deletePurchaseBtn',function(){

        let id = $(this).data('id');
        let date = $(this).data('date');
        let formattedDate = new Date(date).toLocaleDateString('en-GB', {
            day: '2-digit',
            month: 'long',
            year: 'numeric'
        });

        QConfirm('Hapus Daftar Belanja?', 'Daftar belanja tanggal ' + formattedDate + ' akan dihapus permanen.', {confirmText:'Hapus', icon:'fa-trash-can', confirmClass:'q-confirm-btn-danger', iconClass:'q-confirm-icon-danger'}).then(function(ok){
            if(ok){
                fetch('restock-action.php?action=destroy', {
                    method: 'POST',
                    body: new URLSearchParams({ id: id })
                })
                .then(res=>res.json())
                .then(res=>{

                    if(res.status==='success'){

                        QToast('Terhapus', 'Data berhasil dihapus', 'success');
                        if(window.notifyPurchaseWorkflowChanged) window.notifyPurchaseWorkflowChanged();

                        loadPurchaseTable();

                    }

                });
            }
        });

    });

    function getLocalPrintTimestamp(){
        const now = new Date();
        const offsetMinutes = -now.getTimezoneOffset();
        const offsetSign = offsetMinutes >= 0 ? '+' : '-';
        const offsetHours = String(Math.floor(Math.abs(offsetMinutes) / 60)).padStart(2, '0');
        const offsetRemainder = String(Math.abs(offsetMinutes) % 60).padStart(2, '0');
        const localDateTime = [
            now.getFullYear(),
            String(now.getMonth() + 1).padStart(2, '0'),
            String(now.getDate()).padStart(2, '0')
        ].join('-') + 'T' + [
            String(now.getHours()).padStart(2, '0'),
            String(now.getMinutes()).padStart(2, '0'),
            String(now.getSeconds()).padStart(2, '0')
        ].join(':');

        return localDateTime + offsetSign + offsetHours + ':' + offsetRemainder;
    }

    $(document).on('click', '.printPurchaseBtn, [data-print-purchase]', function(){
        const id = $(this).attr('data-print-purchase') || $(this).data('id');
        const printedAt = getLocalPrintTimestamp();
        const pdfUrl = 'restock-pdf.php?id=' + encodeURIComponent(id) +
            '&printed_at=' + encodeURIComponent(printedAt);
        const printWindow = window.open(pdfUrl, '_blank');
        if(!printWindow){
            QToast('Gagal', 'Izinkan pop-up browser untuk membuka dokumen PDF', 'error');
        }
    });

    $(document).on('click', '#btnImportRestock', function(){
        $('#importRestockModal').modal('show');
    });

    $(document).on('change', '#restockImportFile', function(){
        const file = this.files && this.files[0];
        if(!file) return;
        $('#restockImportFileName').text(file.name);
        $('#restockImportFileInfo').removeClass('d-none');
        $('#restockImportDropzone').addClass('d-none');
    });

    $(document).on('click', '#restockImportFileRemove', function(){
        $('#restockImportFile').val('');
        $('#restockImportFileInfo').addClass('d-none');
        $('#restockImportDropzone').removeClass('d-none');
    });

    $('#importRestockModal').on('hidden.bs.modal', function(){
        $('#importRestockForm')[0].reset();
        $('#restockImportFile').val('');
        $('#restockImportFileInfo').addClass('d-none');
        $('#restockImportDropzone').removeClass('d-none');
    });

    function populateRestockImportItems(items){
        const container = document.getElementById('itemsContainer');
        items.forEach(function(item){
            let row = null;
            const firstRow = container.querySelector('.item-row');
            if(firstRow &&
                !firstRow.querySelector('.product-select').value &&
                !firstRow.querySelector('[name="qty_buy[]"]').value &&
                !firstRow.querySelector('[name="price_buy[]"]').value){
                row = firstRow;
            }else{
                row = addItem();
            }

            const productSelect = row.querySelector('.product-select');
            $(productSelect).val(String(item.product_id)).trigger('change');
            row.querySelector('[name="qty_buy[]"]').value = item.qty;
            row.querySelector('[name="price_buy[]"]').value = item.total_price;
            const unitSelect = row.querySelector('.unit-select');
            $(unitSelect).val(item.unit).trigger('change');
        });
        updatePurchaseItemCount();
    }

    $(document).on('submit', '#importRestockForm', function(event){
        event.preventDefault();
        const file = document.getElementById('restockImportFile').files[0];
        if(!file){
            QToast('Perhatian', 'Pilih file Excel terlebih dahulu', 'warning');
            return;
        }

        const button = document.getElementById('btnRestockImportSubmit');
        const originalHtml = button.innerHTML;
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Memproses...';

        fetch('restock-import-preview.php', {
            method: 'POST',
            body: new FormData(this)
        })
        .then(function(response){ return response.json(); })
        .then(function(result){
            if(result.status !== 'success'){
                QToast('Gagal', result.message || 'File Excel tidak dapat diproses', 'error');
                return;
            }
            if(!Array.isArray(result.items) || result.items.length === 0){
                QToast('Gagal', 'Tidak ada baris valid untuk dimasukkan ke form', 'error');
                if(result.errors && result.errors.length) console.warn('Baris import dilewati:', result.errors);
                return;
            }

            populateRestockImportItems(result.items);
            $('#importRestockModal').modal('hide');
            let message = result.items.length + ' item dimasukkan ke form untuk diperiksa';
            if(result.errors && result.errors.length) message += ', ' + result.errors.length + ' baris dilewati';
            QToast('Import Selesai', message, result.errors && result.errors.length ? 'warning' : 'success');
            if(result.errors && result.errors.length) console.warn('Baris import dilewati:', result.errors);
        })
        .catch(function(){
            QToast('Error', 'Gagal memproses file Excel', 'error');
        })
        .finally(function(){
            button.disabled = false;
            button.innerHTML = originalHtml;
        });
    });

</script>

</body>
</html>
