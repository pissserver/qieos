<?php include '../../sessions/session.php'; ?>

<?php
/* 🔥 Next REQ code generator */
$last    = mysqli_fetch_assoc(mysqli_query($conn,"SELECT MAX(id) AS max_id FROM stock_requests"));
$next_id = $last && $last['max_id'] ? ((int)$last['max_id'] + 1) : 1;
$next_code = 'REQ-' . str_pad($next_id, 7, '0', STR_PAD_LEFT);

/* 🔥 Produk + stok gudang untuk isi dropdown */
$pq = mysqli_query($conn,"
    SELECT
        p.id,
        p.name,
        p.code,
        COALESCE(SUM(pi.remaining_qty),0) AS stock
    FROM products p
    LEFT JOIN purchase_items pi
        ON pi.product_id = p.id
        AND pi.deleted_at IS NULL
    WHERE p.category != 'additional'
      AND p.deleted_at IS NULL
    GROUP BY p.id, p.name, p.code
    ORDER BY p.name ASC
");

$products = [];
while($prod = mysqli_fetch_assoc($pq)){
    $products[] = [
        'id'    => (int)$prod['id'],
        'name'  => $prod['name'],
        'code'  => $prod['code'],
        'stock' => (int)$prod['stock']
    ];
}
?>

<!doctype html>
<html>
    <head>
        <title>Stok Kantin - Qieos</title>
        <?php include '../../script/headscript.php'; ?>

        <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/sales-stock.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/sales-stock.css'); ?>">
        <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/history-request-table.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/history-request-table.css'); ?>">
        <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/components/datatable-premium.css?v=<?php echo filemtime(__DIR__ . '/../../css/components/datatable-premium.css'); ?>">
    </head>

    <body>
        <?php include '../components/sidebar.php'; ?>

        <main class="content">
            <?php include '../components/navbar.php'; ?>

            <div class="container-fluid px-0 mt-4 mb-4">
                <!-- REQUEST / HISTORY -->
                <div class="section-card request-stock-card mb-4 mt-5">
                    <div class="panel-header panel-primary">
                        <div class="panel-left">
                            <div class="panel-icon">
                                <i class="fas fa-paper-plane"></i>
                            </div>

                            <div>
                                <div class="panel-title">
                                    Request Stok Gudang
                                </div>

                                <div class="panel-subtitle">
                                    Ajukan permintaan stok kantin ke gudang
                                </div>
                            </div>
                        </div>

                        <div class="panel-toggle-wrap">
                            <span class="toggle-label active" id="labelForm">Request</span>

                            <label class="switch-toggle">
                                <input type="checkbox" id="panelToggle">
                                <span class="slider-toggle"></span>
                            </label>

                            <span class="toggle-label" id="labelEdit">Riwayat</span>
                        </div>
                    </div>

                    <div class="my-4 px-4">
                        <div id="formMode" class="panel-mode active">
                            <form id="form-request" autocomplete="off">
                                <!-- 🎫 Nomor Request -->
                                <div class="req-hero">
                                    <div class="req-hero-left">
                                        <div class="req-hero-label">
                                            <i class="fas fa-file-invoice me-2"></i>
                                            No. Request
                                        </div>
                                        <div class="req-hero-number">
                                            <span id="nextReqCode"><?= $next_code ?></span>
                                            <span class="req-hero-status">
                                                <span class="status-dot"></span>
                                                Draft
                                            </span>
                                        </div>
                                    </div>

                                    <div class="req-hero-right">
                                        <div class="req-hero-date">
                                            <i class="far fa-calendar-alt"></i>
                                            <?= date('d F Y') ?>
                                        </div>
                                        <div class="req-hero-hint">
                                            <i class="fas fa-info-circle me-1"></i>
                                            Qty request mengikuti stok gudang
                                        </div>
                                    </div>
                                </div>

                                <!-- Daftar item -->
                                <div id="itemsContainer" class="mt-4"></div>

                                <!-- Tombol tambah dan import -->
                                <div class="request-stock-actions">
                                    <button type="button" id="addItemBtn" class="btn-add-item">
                                        <i class="fas fa-plus me-2"></i>
                                        Tambah Produk
                                    </button>
                                    <button type="button" id="btnImportRequest" class="btn-import-request">
                                        <i class="fas fa-file-import" aria-hidden="true"></i>
                                        Import Excel
                                    </button>
                                </div>

                                <!-- Ringkasan + submit -->
                                <div class="req-summary">
                                    <div class="req-summary-stats">
                                        <span class="summary-pill">
                                            <i class="fas fa-boxes-stacked"></i>
                                            <b id="sumItems">0</b> item
                                        </span>
                                        <span class="summary-pill">
                                            <i class="fas fa-cubes"></i>
                                            <b id="sumQty">0</b> pcs
                                        </span>
                                    </div>

                                    <button type="submit" id="submitBtn" class="btn btn-request">
                                        <i class="fas fa-paper-plane me-2"></i>
                                        Kirim Request
                                    </button>
                                </div>
                            </form>
                        </div>

                        <div id="editMode" class="panel-mode">
                            <div id="history-table" class="dt-premium">
                                <div class="text-center py-5">
                                    <i class="fas fa-spinner fa-spin fa-2x text-secondary"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- STOK Kantin -->
                <div class="section-card sales-stock-card mb-4">
                    <div class="panel-header panel-primary">
                        <div class="panel-left">
                            <div class="panel-icon">
                                <i class="fas fa-boxes-stacked"></i>
                            </div>

                            <div>
                                <div class="panel-title">
                                    Stok Kantin
                                </div>
                                <div class="panel-subtitle">
                                    List stok produk yang siap dijual
                                </div>
                            </div>
                        </div>

                        <div class="stock-head-meta">
                            <span class="stock-count">
                                <i class="fas fa-layer-group"></i>
                                <b id="stockCount">0</b> produk
                            </span>
                        </div>
                    </div>

                    <div class="mt-4 px-4">
                        <div id="sales-table" class="dt-premium"></div>
                    </div>
                </div>
            </div>
        </main>

        <div class="modal fade" id="importRequestModal" tabindex="-1">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content request-import-modal">
                    <div class="request-import-header">
                        <div class="request-import-heading">
                            <span class="request-import-icon" aria-hidden="true"><i class="fas fa-file-import"></i></span>
                            <span>
                                <strong>Import Request Stok</strong>
                                <small>Isi form request dari file Excel</small>
                            </span>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="request-import-body">
                        <div class="request-import-guide">
                            <p><i class="fas fa-info-circle" aria-hidden="true"></i> Unduh template, isi daftar produk dan qty, lalu unggah kembali.</p>
                            <p>Kolom <b>produk</b> dan <b>qty</b> wajib diisi. Nama produk harus sama dengan produk yang tersedia. Baris contoh yang diawali <code>#</code> dilewati. Data hanya masuk ke form request, belum dikirim ke gudang.</p>
                        </div>
                        <a href="sales-stock-template.php" class="btn-request-template">
                            <i class="fas fa-file-download" aria-hidden="true"></i> Download Template
                        </a>
                        <form id="importRequestForm" enctype="multipart/form-data">
                            <label class="request-import-dropzone" id="requestImportDropzone" for="requestImportFile">
                                <input type="file" id="requestImportFile" name="file" accept=".xlsx,.xls" hidden>
                                <i class="fas fa-cloud-upload-alt" aria-hidden="true"></i>
                                <span>Klik untuk <b>pilih file</b> Excel</span>
                                <small>Format .xlsx / .xls · maksimal 5MB</small>
                            </label>
                            <div class="request-import-fileinfo d-none" id="requestImportFileInfo">
                                <i class="fas fa-file-excel" aria-hidden="true"></i>
                                <span id="requestImportFileName"></span>
                                <button type="button" id="requestImportFileRemove" aria-label="Hapus file"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                            </div>
                            <div class="request-import-footer">
                                <button type="submit" class="btn-request-import-submit" id="btnRequestImportSubmit">
                                    <i class="fas fa-upload" aria-hidden="true"></i> Import Sekarang
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <?php include '../components/modals/request-detail-modal.php'; ?>

        <?php include '../../script/footscript.php'; ?>

        <script src="<?php echo BASE_URL; ?>/script/datatable-compact.js?v=<?php echo filemtime(__DIR__ . '/../../script/datatable-compact.js'); ?>"></script>

        <script>
            const PRODUCTS = <?= json_encode($products) ?>;

            /* ---------- helpers ---------- */
            let nextCode = document.getElementById('nextReqCode').textContent.trim();
            var editingRequestId = null;

            function fmt(n){
                return String(n || 0).replace(/\B(?=(\d{3})+(?!\d))/g, ".");
            }

            function getProduct(id){
                for(let p of PRODUCTS){
                    if(p.id === id) return p;
                }
                return null;
            }

            function bumpReqCode(){
                const num = parseInt(nextCode.replace('REQ-',''));
                nextCode = 'REQ-' + String(num + 1).padStart(7, '0');
                document.getElementById('nextReqCode').textContent = nextCode;
            }

            function setHeroStatus(mode){
                const pill = document.querySelector('.req-hero-status');
                if(mode === 'edit'){
                    pill.classList.add('status-pending');
                    pill.innerHTML = '<span class="status-dot"></span> Pending';
                } else {
                    pill.classList.remove('status-pending');
                    pill.innerHTML = '<span class="status-dot"></span> Draft';
                }
            }

            function setFormMode(mode){
                editingRequestId = (mode === 'edit') ? editingRequestId : null;
                const btn = document.getElementById('submitBtn');
                if(mode === 'edit'){
                    btn.innerHTML = '<i class="fas fa-save me-2"></i> Save';
                } else {
                    btn.innerHTML = '<i class="fas fa-paper-plane me-2"></i> Kirim Request';
                    setHeroStatus('draft');
                    document.getElementById('nextReqCode').textContent = nextCode;
                }
            }

            /* ---------- render row ---------- */
            function rowTemplate(){
                let opts = '<option value="">Pilih Produk</option>';
                opts += PRODUCTS.map(p =>
                    `<option value="${p.id}" data-stock="${p.stock}">${p.name} (${p.code})</option>`
                ).join('');

                return `
                    <div class="req-item">
                        <div class="req-item-index"></div>

                        <div class="req-item-body">
                            <div class="req-f input-produk">
                                <label><i class="fas fa-box-open"></i> Produk</label>
                                <select class="item-select">
                                    ${opts}
                                </select>
                            </div>

                            <div class="req-f input-qty">
                                <label><i class="fas fa-cubes"></i> Qty</label>
                                <input type="number" class="item-qty" min="1" placeholder="0">
                                <small class="maks-hint"></small>
                            </div>

                            <div class="req-f input-stok">
                                <label><i class="fas fa-warehouse"></i> Stok Gudang</label>
                                <span class="stock-chip">
                                    <i class="fas fa-warehouse"></i>
                                    <span class="stock-amt">-</span> tersedia
                                </span>
                            </div>
                        </div>

                        <button type="button" class="item-remove" title="Hapus">
                            <i class="fas fa-trash-alt"></i>
                        </button>
                    </div>
                `;
            }

            function reindexItems(){
                document.querySelectorAll("#itemsContainer .req-item").forEach(function(row, i){
                    row.querySelector(".req-item-index").textContent =
                        String(i + 1).padStart(2, "0");
                });
            }

            function refreshRow(row){
                const sel = row.querySelector(".item-select");
                const qty = row.querySelector(".item-qty");
                const chip = row.querySelector(".stock-chip");
                const stockAmt = row.querySelector(".stock-amt");
                const hint = row.querySelector(".maks-hint");

                const pid = parseInt(sel.value || 0);
                const prod = getProduct(pid);

                row.classList.remove("no-stock");

                if(!prod){
                    chip.className = "stock-chip";
                    stockAmt.textContent = "-";
                    hint.textContent = "";
                    updateSummary();
                    return;
                }

                const stock = prod.stock;
                stockAmt.textContent = fmt(stock);
                hint.textContent = stock > 0 ? "Maks: " + fmt(stock) : "Stok habis";

                chip.className = "stock-chip";
                if(stock === 0){
                    chip.classList.add("chip-empty");
                    row.classList.add("no-stock");
                }

                updateSummary();
            }

            function rowEvents(row){
                const qty = row.querySelector(".item-qty");
                const sel = row.querySelector(".item-select");

                $(sel).select2({
                    width: '100%',
                    placeholder: 'Cari / pilih produk...',
                    minimumResultsForSearch: 0,
                    dropdownParent: $('.section-card').first(),
                    language: {
                        noResults: function(){ return 'Produk tidak ditemukan'; },
                        searching: function(){ return 'Mencari...' }
                    }
                });

                $(sel).on('change', function(){
                    this.closest(".req-item").querySelector(".item-qty").value = "";
                    refreshRow(this.closest(".req-item"));
                });

                qty.addEventListener("input", function(){
                    refreshRow(this.closest(".req-item"));
                });

                row.querySelector(".item-remove").addEventListener("click", function(){
                    const item = this.closest(".req-item");
                    $(item.querySelector('.item-select')).select2('destroy');
                    item.style.height = item.offsetHeight + "px";
                    item.classList.add("removing");

                    item.style.height = "0";
                    item.style.margin = "0";
                    item.style.padding = "0";

                    setTimeout(function(){
                        item.remove();
                        reindexItems();
                        updateSummary();
                    }, 300);
                });
            }

            function addItem(){
                const container = document.getElementById("itemsContainer");
                const tpl = document.createElement("div");
                tpl.innerHTML = rowTemplate().trim();
                const row = tpl.firstElementChild;
                row.style.animation = "fadeSlide .35s ease";

                container.appendChild(row);
                rowEvents(row);
                reindexItems();
                updateSummary();

                return row;
            }

            /* ---------- summary ---------- */
            function updateSummary(){
                let items = 0, qty = 0;

                document.querySelectorAll("#itemsContainer .req-item").forEach(function(row){
                    const pid = parseInt(row.querySelector(".item-select").value || 0);
                    const val = parseInt(row.querySelector(".item-qty").value || 0);

                    if(pid > 0){
                        items++;
                        qty += val || 0;

                    }
                });

                document.getElementById("sumItems").textContent = items;
                document.getElementById("sumQty").textContent = fmt(qty);

            }

            /* ---------- submit ---------- */
            const form = document.getElementById("form-request");

            form.addEventListener("submit", async function(e){
                e.preventDefault();

                const rows = document.querySelectorAll("#itemsContainer .req-item");
                const items = [];

                for(const row of rows){
                    const pid = parseInt(row.querySelector(".item-select").value || 0);
                    const qty = parseInt(row.querySelector(".item-qty").value || 0);

                    if(pid <= 0) continue;
                    items.push({product_id: pid, qty});
                }

                if(items.length === 0){
                    QToast("Error", "Silakan pilih minimal 1 produk", "error");
                    return;
                }

                const btn = document.getElementById("submitBtn");
                const oldTxt = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Mengirim...';

                try {
                    const payload = editingRequestId
                        ? { action: "update", request_id: editingRequestId, items: items }
                        : { items: items };

                    const res = await fetch("sales-action.php", {
                        method: "POST",
                        headers: {"Content-Type": "application/json"},
                        body: JSON.stringify(payload)
                    });

                    const data = await res.json();

                    QToast(data.status, data.msg, data.status);

                    if(data.status === "success"){
                        document.getElementById("itemsContainer").innerHTML = "";
                        addItem();

                        if(editingRequestId){
                            editingRequestId = null;
                            setFormMode("create");
                        } else {
                            bumpReqCode();
                        }

                        loadTable();
                        loadHistory();
                    }
                } catch {
                    QToast("error", "Server error", "error");
                }

                btn.disabled = false;
                btn.innerHTML = oldTxt;
            });

            /* ---------- edit / delete request ---------- */
            function editRequest(btn){
                const tr = btn.closest('tr');
                const id = parseInt(tr.dataset.id);
                const code = tr.dataset.code;

                let items = [];
                try {
                    items = JSON.parse(tr.dataset.items || '[]');
                } catch(e){ items = []; }

                editingRequestId = id;

                const container = document.getElementById('itemsContainer');
                container.querySelectorAll('.item-select').forEach(function(sel){
                    if($(sel).hasClass('select2-hidden-accessible')) $(sel).select2('destroy');
                });
                container.innerHTML = '';

                if(items.length === 0){
                    addItem();
                } else {
                    items.forEach(function(it){
                        const row = addItem();
                        const sel = row.querySelector('.item-select');
                        sel.value = it.product_id;
                        $(sel).trigger('change');
                        row.querySelector('.item-qty').value = it.qty;
                        refreshRow(row);
                    });
                    reindexItems();
                }

                document.getElementById('nextReqCode').textContent = code;
                setHeroStatus('pending');
                setFormMode('edit');

                const toggle = document.getElementById('panelToggle');
                if(toggle.checked){
                    toggle.checked = false;
                    toggle.dispatchEvent(new Event('change'));
                }

                window.scrollTo({ top: 0, behavior: 'smooth' });
            }

            function deleteRequest(btn){
                const tr = btn.closest('tr');
                const id   = parseInt(tr.dataset.id);
                const code = tr.dataset.code;

                QConfirm(
                    'Hapus Request?',
                    code + ' akan dihapus permanen.',
                    {
                        confirmText: 'Hapus',
                        icon: 'fa-trash',
                        confirmClass: 'q-confirm-btn-danger',
                        iconClass: 'q-confirm-icon-danger'
                    }
                ).then(function(ok){
                    if(!ok) return;

                    fetch('sales-action.php', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({ action: 'delete', request_id: id })
                    })
                    .then(function(res){ return res.json(); })
                    .then(function(data){
                        QToast(data.status, data.msg, data.status);
                        if(data.status === 'success') loadHistory();
                    });
                });
            }

            function populateRequestImportItems(items){
                const container = document.getElementById("itemsContainer");
                items.forEach(function(item){
                    const productId = String(item.product_id);
                    let row = Array.from(container.querySelectorAll(".req-item")).find(function(candidate){
                        return candidate.querySelector(".item-select").value === productId;
                    });
                    const existingProduct = Boolean(row);

                    if(!row){
                        row = Array.from(container.querySelectorAll(".req-item")).find(function(candidate){
                            return !candidate.querySelector(".item-select").value &&
                                !candidate.querySelector(".item-qty").value;
                        });
                    }
                    if(!row) row = addItem();

                    const productSelect = row.querySelector(".item-select");
                    if(!productSelect.value){
                        productSelect.value = productId;
                        $(productSelect).trigger("change");
                    }
                    const qtyInput = row.querySelector(".item-qty");
                    const currentQty = existingProduct ? parseInt(qtyInput.value || 0, 10) : 0;
                    qtyInput.value = currentQty + item.qty;
                    refreshRow(row);
                });
                reindexItems();
                updateSummary();
            }

            $(document).on("click", "#btnImportRequest", function(){
                $("#importRequestModal").modal("show");
            });

            $(document).on("change", "#requestImportFile", function(){
                const file = this.files && this.files[0];
                if(!file) return;
                $("#requestImportFileName").text(file.name);
                $("#requestImportFileInfo").removeClass("d-none");
                $("#requestImportDropzone").addClass("d-none");
            });

            $(document).on("click", "#requestImportFileRemove", function(){
                $("#requestImportFile").val("");
                $("#requestImportFileInfo").addClass("d-none");
                $("#requestImportDropzone").removeClass("d-none");
            });

            $("#importRequestModal").on("hidden.bs.modal", function(){
                $("#importRequestForm")[0].reset();
                $("#requestImportFile").val("");
                $("#requestImportFileInfo").addClass("d-none");
                $("#requestImportDropzone").removeClass("d-none");
            });

            $(document).on("submit", "#importRequestForm", function(event){
                event.preventDefault();
                if(!document.getElementById("requestImportFile").files[0]){
                    QToast("Perhatian", "Pilih file Excel terlebih dahulu", "warning");
                    return;
                }

                const button = document.getElementById("btnRequestImportSubmit");
                const originalHtml = button.innerHTML;
                button.disabled = true;
                button.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Memproses...';

                fetch("sales-stock-import-preview.php", {
                    method: "POST",
                    body: new FormData(this)
                })
                .then(function(response){ return response.json(); })
                .then(function(result){
                    if(result.status !== "success"){
                        QToast("Gagal", result.message || "File Excel tidak dapat diproses", "error");
                        return;
                    }
                    if(!Array.isArray(result.items) || result.items.length === 0){
                        QToast("Gagal", "Tidak ada baris valid untuk dimasukkan ke form", "error");
                        if(result.errors && result.errors.length) console.warn("Baris import dilewati:", result.errors);
                        return;
                    }

                    populateRequestImportItems(result.items);
                    $("#importRequestModal").modal("hide");
                    let message = "Data dari " + result.items.length + " baris dimasukkan ke form untuk diperiksa";
                    if(result.errors && result.errors.length) message += ", " + result.errors.length + " baris dilewati";
                    QToast("Import Selesai", message, result.errors && result.errors.length ? "warning" : "success");
                    if(result.errors && result.errors.length) console.warn("Baris import dilewati:", result.errors);
                })
                .catch(function(){
                    QToast("Error", "Gagal memproses file Excel", "error");
                })
                .finally(function(){
                    button.disabled = false;
                    button.innerHTML = originalHtml;
                });
            });

            /* ---------- init ---------- */
            document.getElementById("addItemBtn").addEventListener("click", function(){
                addItem();
            });
            addItem();

            /* ---------- LOAD TABLE ---------- */
            /* Breakpoint, pager, dan chip info sekarang milik helper bersama
               script/datatable-compact.js, sama seperti Master, Purchasing,
               Stok Gudang, Mutasi, dan Transfer. Jadi angka 575.98 tidak lagi
               ditulis ulang di file ini - kalau suatu saat berubah, cukup
               diubah satu tempat. */
            function isStockMobile(){
                return MP_TABLE.isMobile();
            }

            let stockIsMobile = isStockMobile();

            function updateStockCount(total){
                const el = document.getElementById('stockCount');
                if(el) el.textContent = total || 0;
            }

            function stockDataTable(){
                const mobile = isStockMobile();

                const options = {
                    pageLength: 5,
                    lengthMenu: [[5,10,25,50],[5,10,25,50]],

                    /* Pager kustom dari script/datatable-compact.js: 3 nomor di
                       mobile, 5 di tablet/desktop, halaman 1 & terakhir dikunci
                       di dua ujung, dan "..." hanya muncul kalau memang ada
                       nomor yang disembunyikan. Bentuk pil & warnanya sudah
                       diatur di css/components/datatable-premium.css.

                       DULU mobile memakai "simple_numbers" dengan pageLength 4
                       dan desktop memakai "lftip" (length di kiri, filter di
                       kanan, tabel, info, paginate). Sekarang keduanya ikut
                       default Bootstrap 5 supaya baris kontrolnya bisa
                       diratakan oleh premium. */
                    pagingType: "mp_compact",

                    /* Chip "Menampilkan 1-5 dari 137 produk", plus
                       "dari N produk" kalau sedang difilter. */
                    infoCallback: MP_TABLE.infoCallback('produk'),

                    searchDelay: 250,

                    /* Opsi "responsive: true" DIHAPUS. Opsi itu hanya dibaca
                       oleh extension Responsive (responsive.dataTables.min.js)
                       yang TIDAK dimuat di script/headscript.php - yang ada
                       hanya jquery.dataTables.min.js + dataTables.bootstrap5.min.js,
                       jadi nilainya diam-diam diabaikan. Responsif di
                       halaman ini ditangani manual: tukar "dom" saat
                       breakpoint mobile (lihat bawah) + card mode mobile yang
                       dikerjakan css/pages/sales-stock.css. */
                    autoWidth: false,
                    language: {
                        search:"",
                        searchPlaceholder:"Cari produk...",

                        /* Panah Previous/Next memakai glyph, bukan teks
                           "Previous". Pada rentang 9 pil, dua pil teks memakan
                           ~150px dari baris pager sementara sisa ruang di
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
                                <div class="empty-title">Produk tidak ditemukan</div>
                                <div class="empty-sub">
                                    Coba gunakan kata kunci lain
                                </div>
                            </div>
                        `,

                        emptyTable: `
                            <div class="empty-search">
                                <img src="../../assets/img/illustrations/empty-data.png" class="empty-img">
                                <div class="empty-title">Belum ada data produk</div>
                                <div class="empty-sub">
                                    Silakan tambahkan stok terlebih dahulu
                                </div>
                            </div>
                        `
                    },
                    order: [],
                };

                /* Mobile pakai "fltip": search + show entries + tabel + baris
                   info chip + pagination. "l" dan "i" ikut dirender supaya user
                   bisa menaikkan jumlah baris dan tahu posisinya di daftar
                   tanpa scroll ke atas.

                   DULU mobile memakai dom "ftp" (tanpa "l" & "i") plus rule
                   ".dataTables_wrapper .dataTables_length/_info{display:none}"
                   di css/pages/sales-stock.css, sehingga Show n entries dan
                   baris info disembunyikan di layar kecil. Sekarang keduanya
                   tampil, sama seperti halaman lain.

                   "dom" HANYA di-set untuk mobile. Di desktop/tablet TIDAK
                   di-set, sama seperti halaman lain, jadi wrapper .row +
                   .col-* bawaan DataTables Bootstrap 5 yang dipakai:

                     <'row'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'row dt-row'
                     <'col-sm-12'tr>><'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>> */
                if(mobile) options.dom = "fltip";

                const dt = $("#stockTable").DataTable(options);

                dt.columns.adjust();
                updateStockCount(dt.page.info().recordsTotal);

                return dt;
            }

            function loadTable() {
                /* --- Ambil state SEBELUM markup ditimpa -------------------------------
                   Penting diambil di sini: setelah innerHTML diganti, node
                   <table id="stockTable"> yang lama ikut terbuang.
                   isDataTable() mencari node berdasarkan identitas
                   (o.nTable === t), jadi sesudah itu isDataTable("#stockTable")
                   sudah false dan state-nya tidak bisa diambil lagi.

                   Yang penting di halaman ini: loadTable() dipanggil setelah
                   kirim request, jadi tanpa ini tabel lompat balik ke halaman 1
                   DAN filter pencarian ikut hilang tepat setelah user mengirim. */
                const prev = $.fn.DataTable.isDataTable("#stockTable")
                    ? $("#stockTable").DataTable()
                    : null;

                const keep = prev ? {
                    page: prev.page(),
                    keyword: prev.search(),
                    length: prev.page.len()
                } : null;

                fetch("sales-table.php")
                    .then((res) => res.text())
                    .then((html) => {
                        /* destroy dulu, node lama masih terpasang jadi aman.
                           Kalau dibiarkan, instance-nya menumpuk di registry
                           DataTable.settings setiap loadTable(). Sesudahnya
                           innerHTML menghapus node lama itu.

                           DULU urutannya terbalik (innerHTML dulu, destroy
                           belakangan) sehingga isDataTable() selalu false dan
                           tidak ada yang pernah ikut di-destroy. */
                        if(prev) prev.destroy();

                        document.getElementById("sales-table").innerHTML = html;

                        stockIsMobile = isStockMobile();

                        const dt = stockDataTable();

                        if(keep){
                            /* Halaman di luar rentang otomatis dikembalikan
                               DataTable ke 0, jadi aman walau baris habis. */
                            dt.page.len(keep.length)
                              .search(keep.keyword)
                              .page(keep.page)
                              .draw(false);
                        }
                    });
            }

            /* ---------- LOAD REQUEST ---------- */
            function historyDataTableOptions(){
                const mobile = isStockMobile();

                const options = {
                    pageLength: 5,
                    lengthMenu: [[5,10,25,50],[5,10,25,50]],

                    /* Pager + chip info yang sama dengan tabel Stok Kantin,
                       supaya kedua tabel di halaman ini serasi satu sama
                       lain dan dengan halaman lain. */
                    pagingType: "mp_compact",
                    infoCallback: MP_TABLE.infoCallback('request'),

                    autoWidth: false,
                    language:{
                        search:"",
                        searchPlaceholder:"Cari request...",

                        paginate:{
                            previous:"&#8249;",  // ‹
                            next:"&#8250;"       // ›
                        },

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
                                <div class="empty-title">Request tidak ditemukan</div>
                                <div class="empty-sub">
                                    Coba gunakan kata kunci lain
                                </div>
                            </div>
                        `,

                        emptyTable: `
                            <div class="empty-search">
                                <img src="../../assets/img/illustrations/empty-data.png" class="empty-img">
                                <div class="empty-title">Belum ada data request</div>
                                <div class="empty-sub">
                                    Silakan tambahkan stok terlebih dahulu
                                </div>
                            </div>
                        `
                    },

                    /* PENTING: IKUTIN SORT SQL */
                    order: []
                };

                /* Sama seperti tabel Stok Kantin: "dom" hanya di-set untuk
                   mobile. DULU tabel ini tidak pernah punya "dom" sama sekali,
                   termasuk di mobile, sehingga "l" & "i" ikut hilang. */
                if(mobile) options.dom = "fltip";

                return options;
            }

            function historyDataTable(){
                const table = $('#requestHistory');
                if(!table.length) return null;

                const ht = table.DataTable(historyDataTableOptions());
                ht.columns.adjust();

                return ht;
            }

            function loadHistory(){
                /* Ambil state SEBELUM markup ditimpa - lihat catatan lengkap
                   di loadTable() di atas, mekanismenya sama persis. */
                const prev = $.fn.DataTable.isDataTable('#requestHistory')
                    ? $('#requestHistory').DataTable()
                    : null;

                const keep = prev ? {
                    page: prev.page(),
                    keyword: prev.search(),
                    length: prev.page.len()
                } : null;

                fetch('../components/tables/history-request-table.php?view=sales')
                .then(res=>res.text())
                .then(html=>{
                    /* destroy dulu, node lama masih terpasang. DULU urutannya
                       terbalik sehingga isDataTable() selalu false. */
                    if(prev) prev.destroy();

                    document.getElementById("history-table").innerHTML = html;

                    requestAnimationFrame(()=>{
                        const ht = historyDataTable();

                        if(ht && keep){
                            ht.page.len(keep.length)
                              .search(keep.keyword)
                              .page(keep.page)
                              .draw(false);
                        }
                    });
                });
            }

            /* ---------- REBUILD KETIKA GANTI MOBILE / DESKTOP ----------
               Kedua tabel di halaman ini (Stok Kantin & Riwayat) punya
               breakpoint yang sama, jadi satu handler cukup. Tabel yang belum
               termuat / sedang di luar panel toggle dilewati. */
            let stockResizeTimer;
            window.addEventListener("resize", function(){
                clearTimeout(stockResizeTimer);
                stockResizeTimer = setTimeout(function(){
                    if(isStockMobile() === stockIsMobile) return;

                    /* Simpan state kedua tabel dulu, baru flip flag. Keduanya
                       rebuild in-place (tanpa fetch) supaya tidak ada flash
                       kosong. */
                    const keep = {};

                    ['#stockTable', '#requestHistory'].forEach(function(sel){
                        if(!$.fn.DataTable.isDataTable(sel)) return;

                        const current = $(sel).DataTable();
                        keep[sel] = {
                            page: current.page(),
                            keyword: current.search(),
                            length: current.page.len()
                        };

                        current.destroy();
                    });

                    stockIsMobile = isStockMobile();

                    if($('#stockTable').length) stockDataTable();
                    if($('#requestHistory').length) historyDataTable();

                    Object.keys(keep).forEach(function(sel){
                        const k = keep[sel];
                        if(!k) return;

                        $(sel).DataTable()
                              .page.len(k.length)
                              .search(k.keyword)
                              .page(k.page)
                              .draw(false);
                    });
                }, 250);
            });

            function escapeHtml(s){
                return String(s == null ? '' : s)
                    .replace(/&/g,'&amp;').replace(/</g,'&lt;')
                    .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            }

            loadTable();

            /* 🔥 TOGGLE REQUEST / RIWAYAT */
            const panelToggle = document.getElementById('panelToggle');
            let historyLoaded = false;

            const panelToggleWrap = document.querySelector('.panel-toggle-wrap');
            if(panelToggleWrap){
                panelToggleWrap.addEventListener('click', function(e){
                    if(e.target.closest('.switch-toggle')) return;
                    panelToggle.checked = !panelToggle.checked;
                    panelToggle.dispatchEvent(new Event('change'));
                });
            }

            panelToggle.addEventListener('change', function () {
                const formMode = document.getElementById('formMode');
                const editMode = document.getElementById('editMode');
                const labelForm = document.getElementById('labelForm');
                const labelEdit = document.getElementById('labelEdit');

                if (this.checked) {
                    labelForm.classList.remove('active');
                    labelEdit.classList.add('active');

                    requestAnimationFrame(() => {
                        formMode.classList.remove('active');
                        editMode.classList.add('active');
                    });

                    if (!historyLoaded) {
                        historyLoaded = true;
                        loadHistory();
                    }
                } else {
                    labelEdit.classList.remove('active');
                    labelForm.classList.add('active');

                    requestAnimationFrame(() => {
                        editMode.classList.remove('active');
                        formMode.classList.add('active');
                    });
                }
            });

            function toggleCatalog(id, el){

                let status = el.checked ? 'active' : 'nonactive';
                let row = document.getElementById('row-' + id);

                // UI langsung berubah (smooth UX)
                if(row){
                    row.classList.toggle('catalog-active', el.checked);
                }

                fetch('sales-toggle-catalog.php', {
                    method:'POST',
                    headers:{'Content-Type':'application/json'},
                    body:JSON.stringify({
                        id:id,
                        status:status
                    })
                })
                .then(res=>res.json())
                .then(res=>{
                    console.log(res);

                    if(!res.success){
                        alert('Gagal update catalog');
                        el.checked = !el.checked;

                        if(row){
                            row.classList.toggle('catalog-active', el.checked);
                        }
                    }

                })
                .catch(()=>{
                    alert('Server error');
                    el.checked = !el.checked;

                    if(row){
                        row.classList.toggle('catalog-active', el.checked);
                    }
                });

            }
        </script>
    </body>
</html>