<?php
include '../../sessions/session.php';

$orderEditorProducts = [];
$orderEditorProductsLoadFailed = false;
if (in_array($user['role'], ['developer', 'administrator', 'staff kasir'], true)) {
    $productQuery = $conn->query("
        SELECT p.id, p.name, p.sell_price
        FROM products p
        LEFT JOIN (
            SELECT product_id, SUM(qty) AS stock
            FROM sales_stock
            GROUP BY product_id
        ) stock_totals ON stock_totals.product_id = p.id
        WHERE (p.catalog = 'active' OR p.category = 'additional')
          AND p.deleted_at IS NULL
          AND (LOWER(p.category) = 'additional' OR COALESCE(stock_totals.stock, 0) > 0)
        ORDER BY p.name ASC
    ");
    if ($productQuery) {
        while ($product = $productQuery->fetch_assoc()) {
            $orderEditorProducts[] = [
                'id' => (int) $product['id'],
                'type' => 'product',
                'name' => $product['name'],
                'price' => (int) round((float) $product['sell_price']),
            ];
        }
        $productQuery->free();
    } else {
        error_log("Gagal memuat produk untuk editor pesanan: " . $conn->error);
        $orderEditorProductsLoadFailed = true;
    }

    $comboQuery = $conn->query("
        SELECT c.id, c.name, COALESCE(SUM(ci.price * ci.qty), 0) AS price
        FROM product_combos c
        JOIN product_combo_items ci ON ci.combo_id = c.id
        LEFT JOIN products p ON p.id = ci.product_id
        LEFT JOIN (
            SELECT product_id, SUM(qty) AS stock
            FROM sales_stock
            GROUP BY product_id
        ) ingredient_stock ON ingredient_stock.product_id = ci.product_id
        WHERE c.deleted_at IS NULL
        GROUP BY c.id, c.name
        HAVING SUM(
            CASE
                WHEN p.id IS NULL OR p.deleted_at IS NOT NULL THEN 1
                WHEN COALESCE(LOWER(p.category), '') <> 'additional'
                     AND COALESCE(ingredient_stock.stock, 0) < GREATEST(COALESCE(ci.qty, 1), 1) THEN 1
                ELSE 0
            END
        ) = 0
        ORDER BY c.name ASC
    ");
    if ($comboQuery) {
        while ($combo = $comboQuery->fetch_assoc()) {
            $orderEditorProducts[] = [
                'id' => (int) $combo['id'],
                'type' => 'combo',
                'name' => $combo['name'],
                'price' => (int) round((float) $combo['price']),
            ];
        }
        $comboQuery->free();
    } else {
        error_log("Gagal memuat racikan untuk editor pesanan: " . $conn->error);
        $orderEditorProductsLoadFailed = true;
    }
}
?>

<!doctype html>
<html lang="en">

<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Pesanan - Qieos</title>

    <?php include '../../script/headscript.php'; ?>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/order.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/order.css'); ?>">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/components/payment-success.css?v=<?php echo filemtime(__DIR__ . '/../../css/components/payment-success.css'); ?>">
</head>

<body class="order-page">
    <?php include '../components/sidebar.php'; ?>
    <main class="content">
        <?php include '../components/navbar.php'; ?>

        <div class="container-fluid px-0 mt-5 mb-4">

            <!-- ===== HERO: TITLE + SEARCH + DATE RANGE (satu panel premium) ===== -->
            <div class="order-hero mb-4">
                <div class="oh-glow"></div>
                <div class="oh-glow oh-glow-2"></div>

                <div class="oh-main">
                    <div class="oh-icon">
                        <i class="fas fa-receipt"></i>
                    </div>
                    <div class="oh-text">
                        <div class="oh-title">Pesanan</div>
                        <div class="oh-sub">Daftar pesanan penjualan di kantin</div>
                    </div>
                </div>

                <div class="oh-tools">
                    <div class="oh-search">
                        <i class="fas fa-search"></i>
                        <input
                            type="text"
                            id="searchOrder"
                            placeholder="Cari pesanan..."
                            autocomplete="off">
                    </div>

                    <div class="oh-daterange">
                        <div class="oh-range-field">
                            <i class="fas fa-calendar-alt"></i>
                            <label for="filterDateStart">Dari</label>
                            <input type="date" id="filterDateStart">
                        </div>
                        <span class="oh-range-sep">—</span>
                        <div class="oh-range-field">
                            <i class="fas fa-calendar-alt"></i>
                            <label for="filterDateEnd">Sampai</label>
                            <input type="date" id="filterDateEnd">
                        </div>
                        <button class="oh-reset" onclick="resetDateRange()" title="Reset tanggal">
                            <i class="fas fa-rotate-left"></i>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Data Container -->
            <div id="orders-container"></div>

            <div id="empty-search-order" class="empty-search-order" style="display:none;">

                <div class="empty-bg-circle circle-1"></div>
                <div class="empty-bg-circle circle-2"></div>

                <div class="empty-badge">
                    <i class="fas fa-search"></i>
                    Tidak Ditemukan
                </div>

                <div class="empty-icon">
                    <i class="fas fa-box-open"></i>
                </div>

                <h3>Pesanan Tidak Ditemukan</h3>

                <p>
                    Tidak ada pesanan yang sesuai dengan pencarian Anda.
                    Coba gunakan kata kunci lain atau ubah filter pencarian.
                </p>
            </div>
        </div>
    </main>

    <!-- Modal Detail Order -->
    <div class="modal fade" id="orderDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header od-modal-header">
                    <h5 class="mb-0 text-white">
                        <i class="fas fa-receipt"></i>&nbsp; Detail Pesanan
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="order-detail-body">
                    <div class="text-center py-4">
                        <i class="fas fa-spinner fa-spin"></i> Memuat...
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Edit Customer Order -->
    <div class="modal fade" id="orderEditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">

                <div class="ec-head">
                    <div class="ec-head-top">
                        <div class="ec-head-icon">
                            <i class="fas fa-user-pen"></i>
                        </div>
                        <button type="button" class="ec-head-close" data-bs-dismiss="modal" aria-label="Tutup">
                            <i class="fas fa-xmark"></i>
                        </button>
                    </div>

                    <h5 class="ec-head-title">Edit Customer</h5>
                    <p class="ec-head-sub">
                        Pesanan <strong id="ecOrderCode">&mdash;</strong>
                    </p>
                </div>

                <div class="modal-body">
                    <div class="ec-field">
                        <div class="ec-field-head">
                            <label class="ec-label" for="ecSelect">Nama Customer</label>
                            <span class="ec-optional">Opsional</span>
                        </div>

                        <select id="ecSelect" class="ec-select" aria-label="Pilih customer">
                            <option value=""></option>
                        </select>

                        <p class="ec-note">
                            <i class="fas fa-info-circle"></i>
                            Boleh dikosongkan bila pesanan ini tidak punya nama customer.
                        </p>
                    </div>

                    <div class="ec-current" id="ecCurrent">
                        <div class="ec-current-avatar" id="ecAvatar">&mdash;</div>
                        <div class="ec-current-text">
                            <span class="ec-current-lbl">Customer saat ini</span>
                            <span class="ec-current-val" id="ecCurrentVal">&mdash;</span>
                        </div>
                        <span class="ec-current-state" id="ecState">Belum ada</span>
                    </div>
                </div>

                <div class="modal-footer ec-footer">
                    <button type="button" class="ec-btn ec-btn-clear" id="ecClear">
                        <i class="fas fa-eraser"></i> Hapus Nama
                    </button>
                    <div class="ec-footer-right">
                        <button type="button" class="ec-btn ec-btn-cancel" data-bs-dismiss="modal">Batal</button>
                        <button type="button" class="ec-btn ec-btn-save" id="ecSave">
                            <i class="fas fa-save"></i> Save
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="orderWaitingEditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable order-editor-dialog">
            <div class="modal-content order-editor-content">
                <div class="order-editor-header">
                    <span class="order-editor-handle" aria-hidden="true"></span>
                    <div class="order-editor-heading">
                        <span class="order-editor-icon"><i class="fas fa-pen-to-square" aria-hidden="true"></i></span>
                        <div>
                            <h5 id="orderEditorTitle">Edit Pesanan</h5>
                            <p id="orderEditorSubtitle">Perbarui customer dan item pesanan</p>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>

                <div class="order-editor-body">
                    <div class="order-editor-summary" id="orderEditorSummary"></div>
                    <div class="order-editor-load-error" id="orderEditorLoadError" hidden>
                        Daftar produk atau racikan tidak berhasil dimuat. Item yang sudah ada tetap dapat diedit.
                    </div>

                    <div class="order-editor-customer">
                        <label for="orderEditorCustomer">Nama customer</label>
                        <select id="orderEditorCustomer" aria-label="Pilih customer pesanan">
                            <option value="">Tanpa customer</option>
                        </select>
                    </div>

                    <div class="order-editor-add">
                        <label for="orderEditorProduct">Tambah produk atau racikan</label>
                        <div class="order-editor-add-row">
                            <select id="orderEditorProduct" aria-label="Pilih produk atau racikan">
                                <option value=""></option>
                            </select>
                            <button type="button" class="order-editor-add-button" id="orderEditorAdd">
                                <i class="fas fa-plus" aria-hidden="true"></i><span>Tambah</span>
                            </button>
                        </div>
                    </div>

                    <div class="order-editor-items" id="orderEditorItems">
                        <div class="order-editor-state"><i class="fas fa-spinner fa-spin"></i> Memuat pesanan...</div>
                    </div>
                </div>

                <div class="order-editor-footer">
                    <div class="order-editor-total">
                        <span>Total pesanan</span>
                        <strong id="orderEditorTotal">Rp 0</strong>
                    </div>
                    <div class="order-editor-actions">
                        <button type="button" class="order-editor-save" id="orderEditorSave">
                            <i class="fas fa-floppy-disk" aria-hidden="true"></i> Simpan
                        </button>
                        <button type="button" class="order-editor-pay" id="orderEditorPay">
                            <i class="fas fa-check" aria-hidden="true"></i> Bayar
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="orderPaymentSuccessSheet" class="catalog-payment-success" aria-hidden="true" hidden>
        <div class="catalog-payment-success-backdrop"></div>
        <section class="catalog-payment-success-panel" role="dialog" aria-modal="true" aria-labelledby="orderPaymentSuccessTitle">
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
                <h2 id="orderPaymentSuccessTitle">Transaksi Berhasil</h2>
                <p>Pesanan berhasil dibayar</p>
                <div class="catalog-payment-success-details">
                    <div>
                        <span>Tanggal</span>
                        <strong id="orderPaymentSuccessDate"></strong>
                    </div>
                    <div>
                        <span>Nomor Order</span>
                        <strong id="orderPaymentSuccessCode"></strong>
                    </div>
                    <div>
                        <span>Status Pembayaran</span>
                        <strong class="catalog-payment-success-paid">LUNAS</strong>
                    </div>
                </div>
                <div class="catalog-payment-success-total">
                    <span>Total</span>
                    <strong id="orderPaymentSuccessTotal"></strong>
                </div>
                <div class="catalog-payment-success-actions">
                    <button type="button" id="orderPaymentSuccessPrint" class="catalog-payment-success-action catalog-payment-success-print">
                        <i class="fas fa-print" aria-hidden="true"></i>
                        <span>Print</span>
                    </button>
                    <button type="button" id="orderPaymentSuccessContinue" class="catalog-payment-success-action catalog-payment-success-continue">
                        <i class="fas fa-store" aria-hidden="true"></i>
                        <span>Lanjut</span>
                    </button>
                </div>
            </div>
        </section>
    </div>

    <?php include '../../script/footscript.php'; ?>

    <script>
        let dateStart = '';
        let dateEnd = '';
        let currentSearch = '';
        let timeout = null;
        let currentPage = 1;
        let lastSignature = '';
        let pollTimer = null;
        let loading = false;

        const inputStart = document.getElementById("filterDateStart");
        const inputEnd = document.getElementById("filterDateEnd");

        // SEARCH (pakai debounce biar gak spam server)
        document.getElementById('searchOrder').addEventListener('keyup', function() {
            clearTimeout(timeout);
            let val = this.value;

            timeout = setTimeout(() => {
                currentSearch = val;
                loadPage(1);
            }, 300);
        });

        // FILTER DATE RANGE
        inputStart.addEventListener("change", function() {
            dateStart = this.value;
            loadPage(1);
        });

        inputEnd.addEventListener("change", function() {
            dateEnd = this.value;
            loadPage(1);
        });

        function resetDateRange() {
            dateStart = '';
            dateEnd = '';
            inputStart.value = '';
            inputEnd.value = '';
            loadPage(1);
        }

        // ==========================================================
        // REAL-TIME SYNC
        // Daftar pesanan otomatis berubah begitu ada checkout baru,
        // tanpa user harus refresh halaman.
        // ==========================================================

        // 1. Checkout di tab ini (navbar) langsung triggering
        document.addEventListener('qieos:order-created', function(e) {
            refreshOnNewOrder(e.detail && e.detail.order_id);
        });

        // 2. Checkout di tab LAIN (mis. kasir lain / device lain)
        window.addEventListener('storage', function(e) {
            if (e.key === 'qieos_order_ping') refreshOnNewOrder();
        });

        // 3. Polling:jianagu perubahan dari user/server lain
        //    (aman dipakai bareng dengan 1 & 2, ada dedup signature)
        function pollOrder() {
            if (document.hidden) return;

            fetch('../components/data/get-order-latest.php?_=' + Date.now())
                .then(res => res.json())
                .then(data => {
                    const sig = data.latest_id + '|' + data.waiting + '|' + data.paid + '|' + (data.cancelled_id || 0);

                    if (lastSignature === '') {
                        lastSignature = sig; // baseline, jangan trigger
                        return;
                    }
                    if (sig === lastSignature) return;

                    const isNew = data.latest_id > (lastSignature.split('|')[0] | 0);
                    lastSignature = sig;

                    refreshOnNewOrder(isNew ? data.latest_id : null, data);
                })
                .catch(() => {});
        }

        // Aksi saat terdeteksi perubahan
        function refreshOnNewOrder(newId, data) {
            // signature cuma di-update kalau datanya dari poll,
            // kalau event dari tab lain cukup andalkan poll yang akan rekonsiliasi
            if (newId && data) lastSignature = newId + '|' + data.waiting + '|' + data.paid + '|' + (data.cancelled_id || 0);

            if (typeof updateOmzet === 'function') updateOmzet();

            // Kalau user sedang di halaman > 1, jangan paksa pindah halaman.
            // Tapi tetap refresh halaman sekarang kalau yang berubah hanya status
            // (mis. order dibatalkan) supaya tombol Cancel hilang real-time.
            if (currentPage > 1) {
                if (newId) {
                    QToast('Pesanan Baru!', 'Ada pesanan baru di halaman pertama.', 'info');
                } else {
                    loadPage(currentPage, { silent: true });
                }
                return;
            }

            loadPage(1, { highlightId: newId || null, silent: !newId });
        }

        // Poll 5 detik + langsung cek saat tab kembali aktif
        function startLiveSync() {
            pollOrder();
            pollTimer = setInterval(pollOrder, 5000);

            document.addEventListener('visibilitychange', function() {
                if (!document.hidden) pollOrder();
            });
            window.addEventListener('pagehide', function() {
                clearInterval(pollTimer);
            });
        }

        // ==========================================================
        // AJAX Pagination
        // ==========================================================
        function loadPage(page, opts) {
            if (page < 1) return;
            opts = opts || {};
            if (loading) return;
            loading = true;
            currentPage = page;

            const list = document.getElementById('order-list');
            if (list && !opts.silent) list.style.opacity = '.55';

            let xhr = new XMLHttpRequest();
            xhr.open("GET", "../components/data/order-data.php?page=" + page +
                "&date_start=" + dateStart +
                "&date_end=" + dateEnd +
                "&search=" + currentSearch, true);

            xhr.onload = function() {
                loading = false;
                if (this.status == 200) {
                    const container = document.getElementById('orders-container');
                    container.innerHTML = this.responseText;
                    if (list) list.style.opacity = '';

                    const orders = document.querySelectorAll('.order-card');
                    const empty = document.getElementById('empty-search-order');
                    const pagination = document.getElementById('pagination');

                    if (orders.length === 0) {
                        empty.style.display = 'block';
                        if (pagination) pagination.style.display = 'none';
                    } else {
                        empty.style.display = 'none';
                        if (pagination) pagination.style.display = 'flex';
                    }

                    // tandai pesanan baru biar kelihatan "masuk"
                    if (opts.highlightId) {
                        const card = container.querySelector('.order-card[data-id="' + opts.highlightId + '"]');
                        if (card) {
                            card.classList.add('oc-fresh');
                            setTimeout(() => card.classList.remove('oc-fresh'), 2600);
                        }
                    }
                }
            }
            xhr.onerror = function() {
                loading = false;
                if (list) list.style.opacity = '';
            };
            xhr.send();
        }

        // pertama kali load
        loadPage(1);
        startLiveSync();
    </script>

    <!-- Action -->
    <script>
        // refresh list + re-baseline watcher real-time
        function refreshOrders() {
            lastSignature = ''; // biar poll berikutnya cuma ambil baseline, tidak reload lagi
            loadPage(1);
        }

        const orderPaymentSuccessSheet = document.getElementById('orderPaymentSuccessSheet');
        const orderPaymentSuccessPrint = document.getElementById('orderPaymentSuccessPrint');
        const orderPaymentSuccessContinue = document.getElementById('orderPaymentSuccessContinue');
        let orderPaymentSuccessReceiptUrl = '';

        function showOrderPaymentSuccess(details) {
            const transactionDate = new Intl.DateTimeFormat('id-ID', {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            }).format(new Date());
            const total = Number(details.total);

            document.getElementById('orderPaymentSuccessDate').textContent = transactionDate;
            document.getElementById('orderPaymentSuccessCode').textContent = String(details.code || '-');
            document.getElementById('orderPaymentSuccessTotal').textContent =
                'Rp ' + (Number.isFinite(total) ? total : 0).toLocaleString('id-ID');
            orderPaymentSuccessReceiptUrl = String(details.receiptUrl || '');
            orderPaymentSuccessSheet.hidden = false;
            orderPaymentSuccessSheet.setAttribute('aria-hidden', 'false');
            document.body.classList.add('catalog-payment-success-open');
            requestAnimationFrame(function() {
                orderPaymentSuccessSheet.classList.add('is-open');
                orderPaymentSuccessPrint.focus();
            });
        }

        orderPaymentSuccessPrint.addEventListener('click', function() {
            orderPaymentSuccessSheet.classList.remove('is-open');
            orderPaymentSuccessSheet.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('catalog-payment-success-open');
            orderPaymentSuccessSheet.hidden = true;

            if (!orderPaymentSuccessReceiptUrl) {
                QToast('Gagal!', 'Struk transaksi tidak tersedia.', 'error');
                window.setTimeout(function() {
                    window.location.assign('catalog.php');
                }, 1000);
                return;
            }

            const receiptUrl = new URL(orderPaymentSuccessReceiptUrl, window.location.href);
            receiptUrl.searchParams.set('close_after_print', '1');
            const receiptWindow = window.open(receiptUrl.href, '_blank');
            if (!receiptWindow) {
                QToast('Gagal!', 'Izinkan pop-up untuk membuka struk.', 'error');
                window.setTimeout(function() {
                    window.location.assign('catalog.php');
                }, 1000);
                return;
            }

            receiptWindow.focus();
            window.location.assign('catalog.php');
        });

        orderPaymentSuccessContinue.addEventListener('click', function() {
            window.location.assign('catalog.php');
        });

        function orderPaymentPrepareReceiptWindow(id, useSuccessSheet) {
            if (useSuccessSheet) return null;
            const receiptWindow = window.open('about:blank', 'qieosReceipt_' + Number(id));
            if (receiptWindow) {
                receiptWindow.document.write('<!doctype html><html><head><title>Menyiapkan struk</title></head><body style="font:16px sans-serif;padding:24px;color:#334155">Menyiapkan struk...</body></html>');
                receiptWindow.document.close();
            }
            return receiptWindow;
        }

        function orderPaymentComplete(details) {
            refreshOrders();
            if (typeof updateOmzet === 'function') updateOmzet();

            const receiptUrl = new URL('../receipt.php?id=' + encodeURIComponent(details.id), window.location.href).href;
            if (details.useSuccessSheet) {
                showOrderPaymentSuccess({
                    code: details.code,
                    total: details.total,
                    receiptUrl: receiptUrl
                });
                return;
            }

            QToast('Berhasil!', 'Pesanan ' + details.code + ' telah terbayar.', 'success');
            const receiptWindow = details.receiptWindow;
            const target = receiptWindow && !receiptWindow.closed
                ? receiptWindow
                : window.open(receiptUrl, 'qieosReceipt_' + Number(details.id));
            if (target && !target.closed) {
                target.location.replace(receiptUrl);
                target.focus();
            }
        }

        function requestOrderPayment(id) {
            return fetch('order-pay.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({ order_id: String(id) }).toString()
            }).then(function(response) {
                return response.json().then(function(data) {
                    if (!response.ok || data.status !== 'success') {
                        throw new Error(data.message || 'Terjadi kesalahan saat memproses pembayaran.');
                    }
                    return data;
                });
            });
        }

        function closeOrderPaymentReceiptWindow(receiptWindow) {
            if (receiptWindow && !receiptWindow.closed) receiptWindow.close();
        }

        function payOrder(id, code, total) {
            const useSuccessSheet = window.matchMedia('(max-width: 1199.98px)').matches;
            let receiptWindow = null;
            let paymentCompleted = false;

            QConfirm('Konfirmasi Pembayaran?', 'Pesanan ' + code + ' akan ditandai sebagai lunas.', {
                confirmText: 'Bayar',
                icon: 'fa-money-bill-wave',
                confirmClass: 'q-confirm-btn-success',
                iconClass: 'q-confirm-icon-success',
                onConfirm: function() {
                    receiptWindow = orderPaymentPrepareReceiptWindow(id, useSuccessSheet);
                }
            }).then(function(confirmed) {
                if (!confirmed) return null;
                return requestOrderPayment(id).then(function() {
                    paymentCompleted = true;
                    orderPaymentComplete({
                        id: id,
                        code: code,
                        total: total,
                        useSuccessSheet: useSuccessSheet,
                        receiptWindow: receiptWindow
                    });
                });
            }).catch(function(error) {
                if (!paymentCompleted) closeOrderPaymentReceiptWindow(receiptWindow);
                QToast('Gagal!', error.message || 'Terjadi kesalahan saat memproses pembayaran.', 'error');
            });
        }

        function cancelOrder(id, name) {
            QConfirm('Batalkan Pesanan?', 'Pesanan ' + name + ' akan dibatalkan. Stok akan dikembalikan.', {confirmText:'Batalkan', icon:'fa-ban', confirmClass:'q-confirm-btn-danger', iconClass:'q-confirm-icon-danger'}).then(function(ok){
                if(ok){
                    $.post('order-cancel.php', {
                        order_id: id
                    }, function(response) {
                        if (response.status === 'success') {
                            QToast('Berhasil!', 'Pesanan telah dibatalkan.', 'success');
                            refreshOrders(); // update list
                            if (typeof updateOmzet === 'function') updateOmzet(); // update omzet di navbar
                            // Broadcast so the catalog waiting-order counter can refresh.
                            try { localStorage.setItem('qieos_cancel_ping', id + ':' + Date.now()); } catch (e) {}
                        } else {
                            QToast('Gagal!', response.message || 'Terjadi kesalahan saat membatalkan pesanan.', 'error');
                        }
                    }, 'json');
                }
            });
        }

        let orderDetailModalInstance = null;
        let orderEditModalInstance = null;
        let orderWaitingEditModalInstance = null;
        let ecOrderId = null;
        let ecOrderStatus = null;

        // ==========================================================
        // EDIT CUSTOMER PESANAN (ganti / hapus nama)
        // ==========================================================

        const ORDER_CUSTOMER_LIST = <?php
            $__ocList = [];
            $__ocQ = mysqli_query($conn, "SELECT id, name, phone FROM customers WHERE deleted_at IS NULL ORDER BY name ASC");
            if ($__ocQ) {
                while ($__ocRow = mysqli_fetch_assoc($__ocQ)) {
                    $__ocList[] = [
                        'id'    => (int)$__ocRow['id'],
                        'name'  => $__ocRow['name'],
                        'phone' => $__ocRow['phone'] ?: '',
                    ];
                }
            }
            echo json_encode(array_values($__ocList), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ?>;
        const ORDER_EDITOR_PRODUCTS = <?= json_encode(
            $orderEditorProducts,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ); ?>;
        const ORDER_EDITOR_PRODUCTS_LOAD_FAILED = <?= $orderEditorProductsLoadFailed ? 'true' : 'false'; ?>;

        function ecEsc(s) {
            let d = document.createElement('div');
            d.appendChild(document.createTextNode(String(s == null ? '' : s)));
            return d.innerHTML;
        }

        function ecList() {
            return Array.isArray(ORDER_CUSTOMER_LIST) ? ORDER_CUSTOMER_LIST : [];
        }

        let orderEditorState = null;
        let orderEditorRequestSequence = 0;
        let orderEditorPayPending = false;

        const orderEditorCustomerSelect = document.getElementById('orderEditorCustomer');
        const orderEditorProductSelect = document.getElementById('orderEditorProduct');

        ORDER_EDITOR_PRODUCTS.forEach(function(product) {
            const label = product.name + ' — Rp ' + Number(product.price).toLocaleString('id-ID');
            orderEditorProductSelect.add(new Option(label, product.type + ':' + product.id));
        });

        function orderEditorEscape(value) {
            const element = document.createElement('span');
            element.textContent = String(value == null ? '' : value);
            return element.innerHTML;
        }

        function orderEditorFormatMoney(value) {
            return 'Rp ' + Number(value || 0).toLocaleString('id-ID');
        }

        function orderEditorUpdateButtons() {
            const saveButton = document.getElementById('orderEditorSave');
            const payButton = document.getElementById('orderEditorPay');
            const addButton = document.getElementById('orderEditorAdd');
            const ready = !!(orderEditorState && orderEditorState.ready);
            const hasItems = ready && orderEditorState.items.length > 0;
            const busy = !!(orderEditorState && orderEditorState.busy) || orderEditorPayPending;

            saveButton.disabled = !hasItems || busy;
            payButton.disabled = !hasItems || busy;
            addButton.disabled = !ready || busy || ORDER_EDITOR_PRODUCTS.length === 0;
        }

        function orderEditorBuildCustomers(currentCustomer) {
            orderEditorCustomerSelect.innerHTML = '';
            orderEditorCustomerSelect.add(new Option('Tanpa customer', ''));

            const customers = ecList();
            customers.forEach(function(customer) {
                orderEditorCustomerSelect.add(new Option(customer.name, String(customer.id)));
            });

            if (currentCustomer && !customers.some(function(customer) {
                return String(customer.id) === String(currentCustomer.id);
            })) {
                orderEditorCustomerSelect.add(new Option(currentCustomer.name + ' (nonaktif)', String(currentCustomer.id)));
            }
        }

        function orderEditorInitializeSelects() {
            const $customer = $(orderEditorCustomerSelect);
            const $product = $(orderEditorProductSelect);

            if (!$customer.hasClass('select2-hidden-accessible')) {
                $customer.select2({
                    width: '100%',
                    placeholder: 'Pilih customer...',
                    dropdownParent: $('#orderWaitingEditModal'),
                    language: {
                        noResults: function() { return 'Customer tidak ditemukan'; },
                        searching: function() { return 'Mencari...'; }
                    }
                });
            }
            if (!$product.hasClass('select2-hidden-accessible')) {
                $product.select2({
                    width: '100%',
                    placeholder: 'Cari produk atau racikan...',
                    dropdownParent: $('#orderWaitingEditModal'),
                    language: {
                        noResults: function() { return 'Produk atau racikan tidak ditemukan'; },
                        searching: function() { return 'Mencari...'; }
                    }
                });
            }

            $customer.off('change.orderEditor').on('change.orderEditor', function() {
                if (!orderEditorState || orderEditorState.syncingCustomer) return;
                orderEditorState.customerId = this.value ? Number(this.value) : null;
                orderEditorState.dirty = true;
            });
        }

        function orderEditorUpdateTotal() {
            if (!orderEditorState) return;
            const total = orderEditorState.items.reduce(function(sum, item) {
                return sum + (item.price * item.qty);
            }, 0);
            orderEditorState.total = total;
            document.getElementById('orderEditorTotal').textContent = orderEditorFormatMoney(total);
        }

        function orderEditorRenderItems() {
            const container = document.getElementById('orderEditorItems');

            if (!orderEditorState || orderEditorState.items.length === 0) {
                container.innerHTML = `
                    <div class="order-editor-empty">
                        <i class="fas fa-basket-shopping" aria-hidden="true"></i>
                        <strong>Belum ada item pesanan</strong>
                        <span>Tambahkan produk atau racikan untuk melanjutkan.</span>
                    </div>
                `;
                orderEditorUpdateTotal();
                orderEditorUpdateButtons();
                return;
            }

            container.innerHTML = orderEditorState.items.map(function(item, index) {
                return `
                    <div class="order-editor-item">
                        <span class="order-editor-item-icon"><i class="fas ${item.type === 'combo' ? 'fa-layer-group' : 'fa-box'}" aria-hidden="true"></i></span>
                        <div class="order-editor-item-info">
                            <strong>${orderEditorEscape(item.name)}</strong>
                            <span>${item.type === 'combo' ? 'Racikan' : 'Produk'} · ${orderEditorFormatMoney(item.price)}</span>
                        </div>
                        <div class="order-editor-item-actions">
                            <div class="order-editor-quantity">
                                <button type="button" data-editor-action="decrease" data-editor-index="${index}" aria-label="Kurangi jumlah">
                                    <i class="fas fa-minus" aria-hidden="true"></i>
                                </button>
                                <input type="number" inputmode="numeric" min="1" max="999" value="${item.qty}" data-editor-quantity="${index}" aria-label="Jumlah ${orderEditorEscape(item.name)}">
                                <button type="button" data-editor-action="increase" data-editor-index="${index}" aria-label="Tambah jumlah">
                                    <i class="fas fa-plus" aria-hidden="true"></i>
                                </button>
                            </div>
                            <button type="button" class="order-editor-remove" data-editor-action="remove" data-editor-index="${index}" aria-label="Hapus ${orderEditorEscape(item.name)}">
                                <i class="fas fa-trash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                `;
            }).join('');

            orderEditorUpdateTotal();
            orderEditorUpdateButtons();
        }

        function orderEditorSyncQuantities() {
            document.querySelectorAll('#orderEditorItems [data-editor-quantity]').forEach(function(input) {
                const index = Number(input.dataset.editorQuantity);
                if (!orderEditorState || !orderEditorState.items[index]) return;
                const parsed = Number.parseInt(input.value, 10);
                const quantity = Math.min(999, Math.max(1, Number.isFinite(parsed) ? parsed : 1));
                if (orderEditorState.items[index].qty !== quantity) orderEditorState.dirty = true;
                input.value = String(quantity);
                orderEditorState.items[index].qty = quantity;
            });
            orderEditorUpdateTotal();
        }

        function openWaitingOrderEditor(orderId) {
            const requestSequence = ++orderEditorRequestSequence;
            orderEditorState = {
                id: Number(orderId),
                code: '',
                customerId: null,
                items: [],
                ready: false,
                busy: false,
                dirty: false,
                total: 0
            };

            if (!orderWaitingEditModalInstance) {
                orderWaitingEditModalInstance = new bootstrap.Modal(document.getElementById('orderWaitingEditModal'));
            }
            orderWaitingEditModalInstance.show();

            document.getElementById('orderEditorTitle').textContent = 'Edit Pesanan';
            document.getElementById('orderEditorSubtitle').textContent = 'Memuat data pesanan...';
            document.getElementById('orderEditorSummary').innerHTML = '';
            document.getElementById('orderEditorLoadError').hidden = !ORDER_EDITOR_PRODUCTS_LOAD_FAILED;
            document.getElementById('orderEditorItems').innerHTML =
                '<div class="order-editor-state"><i class="fas fa-spinner fa-spin"></i> Memuat pesanan...</div>';
            orderEditorUpdateButtons();

            fetch('order-detail.php?id=' + encodeURIComponent(orderId))
                .then(function(response) {
                    if (!response.ok) throw new Error('Gagal memuat data pesanan.');
                    return response.json();
                })
                .then(function(data) {
                    if (requestSequence !== orderEditorRequestSequence) return;
                    if (data.status !== 'success') throw new Error(data.message || 'Pesanan tidak ditemukan.');
                    if (!data.order || data.order.status_payment !== 'waiting') {
                        throw new Error('Hanya pesanan waiting yang dapat diedit.');
                    }

                    orderEditorState.code = data.order.code;
                    orderEditorState.customerId = data.customer ? Number(data.customer.id) : null;
                    orderEditorState.items = (Array.isArray(data.items) ? data.items : [])
                        .map(function(item) {
                            const isCombo = item.product_combo_id !== null && item.product_combo_id !== undefined;
                            return {
                                type: isCombo ? 'combo' : 'product',
                                id: Number(isCombo ? item.product_combo_id : item.product_id),
                                name: item.product_name || (isCombo ? 'Racikan' : 'Produk'),
                                price: Math.max(0, Number(item.price) || 0),
                                qty: Math.min(999, Math.max(1, Number(item.qty) || 1))
                            };
                        })
                        .filter(function(item) {
                            return item.id > 0;
                        });
                    orderEditorState.ready = true;

                    document.getElementById('orderEditorTitle').textContent = 'Edit Pesanan';
                    document.getElementById('orderEditorSubtitle').textContent = 'Pesanan ' + data.order.code;
                    document.getElementById('orderEditorSummary').innerHTML = `
                        <div><i class="fas fa-file-invoice" aria-hidden="true"></i><span>${orderEditorEscape(data.order.code)}</span></div>
                        <div><i class="fas fa-calendar-alt" aria-hidden="true"></i><span>${orderEditorEscape(data.order.tanggal)}</span></div>
                    `;

                    orderEditorBuildCustomers(data.customer);
                    orderEditorInitializeSelects();
                    orderEditorState.syncingCustomer = true;
                    $(orderEditorCustomerSelect).val(orderEditorState.customerId ? String(orderEditorState.customerId) : '').trigger('change');
                    orderEditorState.syncingCustomer = false;
                    $(orderEditorProductSelect).val('').trigger('change');
                    orderEditorRenderItems();
                })
                .catch(function(error) {
                    if (requestSequence !== orderEditorRequestSequence) return;
                    orderEditorState.ready = false;
                    document.getElementById('orderEditorSubtitle').textContent = 'Data pesanan tidak dapat dimuat';
                    document.getElementById('orderEditorItems').innerHTML =
                        '<div class="order-editor-state order-editor-state-error">' + orderEditorEscape(error.message) + '</div>';
                    orderEditorUpdateButtons();
                });
        }

        function orderEditorAddSelectedProduct() {
            if (!orderEditorState || !orderEditorState.ready || orderEditorState.busy) return;
            const selectedValue = orderEditorProductSelect.value;
            if (!selectedValue) return;

            const parts = selectedValue.split(':');
            const product = ORDER_EDITOR_PRODUCTS.find(function(option) {
                return option.type === parts[0] && String(option.id) === parts[1];
            });
            if (!product) {
                QToast('Gagal!', 'Produk atau racikan tidak ditemukan.', 'error');
                return;
            }

            const existing = orderEditorState.items.find(function(item) {
                return item.type === product.type && item.id === Number(product.id);
            });
            if (existing) {
                existing.qty = Math.min(999, existing.qty + 1);
            } else {
                orderEditorState.items.push({
                    type: product.type,
                    id: Number(product.id),
                    name: product.name,
                    price: Number(product.price) || 0,
                    qty: 1
                });
            }

            orderEditorState.dirty = true;
            $(orderEditorProductSelect).val('').trigger('change');
            orderEditorRenderItems();
        }

        function orderEditorSave(showFeedback) {
            if (!orderEditorState || !orderEditorState.ready || orderEditorState.busy) {
                return Promise.reject(new Error('Pesanan belum siap disimpan.'));
            }

            orderEditorSyncQuantities();
            if (orderEditorState.items.length === 0) {
                QToast('Periksa pesanan', 'Tambahkan minimal satu item sebelum menyimpan.', 'warning');
                return Promise.reject(new Error('Pesanan harus memiliki minimal satu item.'));
            }

            const state = orderEditorState;
            state.busy = true;
            orderEditorUpdateButtons();

            return fetch('catalog-waiting-order-update.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    order_id: state.id,
                    customer_id: state.customerId,
                    items: state.items.map(function(item) {
                        return { type: item.type, id: item.id, qty: item.qty };
                    })
                })
            })
                .then(function(response) {
                    return response.json().then(function(data) {
                        if (!response.ok || data.status !== 'success') {
                            throw new Error(data.message || 'Gagal menyimpan perubahan pesanan.');
                        }
                        return data;
                    });
                })
                .then(function(data) {
                    state.dirty = false;
                    const savedTotal = Number(data.total);
                    state.total = Number.isFinite(savedTotal) ? savedTotal : state.total;
                    refreshOrders();
                    if (orderEditorState === state) {
                        document.getElementById('orderEditorTotal').textContent = orderEditorFormatMoney(state.total);
                    }
                    if (showFeedback) QToast('Berhasil!', 'Perubahan pesanan berhasil disimpan.', 'success');
                    return data;
                })
                .catch(function(error) {
                    if (showFeedback) QToast('Gagal!', error.message || 'Tidak dapat menyimpan pesanan.', 'error');
                    throw error;
                })
                .finally(function() {
                    state.busy = false;
                    if (orderEditorState === state) orderEditorUpdateButtons();
                });
        }

        function orderEditorPay() {
            if (!orderEditorState || !orderEditorState.ready || orderEditorPayPending) return;
            orderEditorSyncQuantities();
            const state = orderEditorState;
            orderEditorPayPending = true;
            orderEditorUpdateButtons();
            const useSuccessSheet = window.matchMedia('(max-width: 1199.98px)').matches;
            let receiptWindow = null;
            let paymentCompleted = false;

            QConfirm('Konfirmasi Pembayaran?', 'Pesanan ' + state.code + ' akan ditandai sebagai lunas.', {
                confirmText: 'Bayar',
                icon: 'fa-money-bill-wave',
                confirmClass: 'q-confirm-btn-success',
                iconClass: 'q-confirm-icon-success',
                onConfirm: function() {
                    if (orderEditorState === state) {
                        receiptWindow = orderPaymentPrepareReceiptWindow(state.id, useSuccessSheet);
                    }
                }
            })
                .then(function(confirmed) {
                    if (!confirmed || orderEditorState !== state) return null;
                    const saveChanges = state.dirty ? orderEditorSave(false) : Promise.resolve();
                    return saveChanges.then(function() {
                        return fetch('order-pay.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: new URLSearchParams({ order_id: String(state.id) }).toString()
                        });
                    });
                })
                .then(function(response) {
                    if (!response) return null;
                    return response.json().then(function(data) {
                        if (!response.ok || data.status !== 'success') {
                            throw new Error(data.message || 'Gagal memproses pembayaran.');
                        }
                        return data;
                    });
                })
                .then(function(result) {
                    if (!result) return;
                    if (orderEditorState === state) orderWaitingEditModalInstance.hide();
                    paymentCompleted = true;
                    orderPaymentComplete({
                        id: state.id,
                        code: state.code,
                        total: state.total,
                        useSuccessSheet: useSuccessSheet,
                        receiptWindow: receiptWindow
                    });
                })
                .catch(function(error) {
                    if (!paymentCompleted) closeOrderPaymentReceiptWindow(receiptWindow);
                    QToast('Gagal!', error.message || 'Tidak dapat memproses pembayaran.', 'error');
                })
                .finally(function() {
                    orderEditorPayPending = false;
                    orderEditorUpdateButtons();
                });
        }

        document.getElementById('orderEditorAdd').addEventListener('click', orderEditorAddSelectedProduct);
        document.getElementById('orderEditorSave').addEventListener('click', function() {
            orderEditorSave(true).catch(function() {});
        });
        document.getElementById('orderEditorPay').addEventListener('click', orderEditorPay);
        document.getElementById('orderEditorItems').addEventListener('click', function(event) {
            const button = event.target.closest('[data-editor-action]');
            if (!button || !orderEditorState || !orderEditorState.ready || orderEditorState.busy) return;
            const index = Number(button.dataset.editorIndex);
            const item = orderEditorState.items[index];
            if (!item) return;

            if (button.dataset.editorAction === 'increase') item.qty = Math.min(999, item.qty + 1);
            if (button.dataset.editorAction === 'decrease') item.qty = Math.max(1, item.qty - 1);
            if (button.dataset.editorAction === 'remove') orderEditorState.items.splice(index, 1);
            orderEditorState.dirty = true;
            orderEditorRenderItems();
        });
        document.getElementById('orderEditorItems').addEventListener('focusin', function(event) {
            if (event.target.matches('[data-editor-quantity]')) event.target.select();
        });
        document.getElementById('orderEditorItems').addEventListener('input', function(event) {
            if (!event.target.matches('[data-editor-quantity]') || !orderEditorState) return;
            const index = Number(event.target.dataset.editorQuantity);
            const item = orderEditorState.items[index];
            const parsed = Number.parseInt(event.target.value, 10);
            if (!item || event.target.value === '' || !Number.isFinite(parsed)) return;
            item.qty = Math.min(999, Math.max(1, parsed));
            orderEditorState.dirty = true;
            orderEditorUpdateTotal();
        });
        document.getElementById('orderEditorItems').addEventListener('change', function(event) {
            if (!event.target.matches('[data-editor-quantity]') || !orderEditorState) return;
            const index = Number(event.target.dataset.editorQuantity);
            const item = orderEditorState.items[index];
            if (!item) return;
            const parsed = Number.parseInt(event.target.value, 10);
            item.qty = Math.min(999, Math.max(1, Number.isFinite(parsed) ? parsed : 1));
            event.target.value = String(item.qty);
            orderEditorState.dirty = true;
            orderEditorUpdateTotal();
        });
        document.getElementById('orderWaitingEditModal').addEventListener('hidden.bs.modal', function() {
            orderEditorRequestSequence++;
            orderEditorState = null;
        });

        function ecBuildOptions(selectedId) {
            let html = '<option value=""></option>';
            ecList().forEach(function(c) {
                let sel = (selectedId && String(selectedId) === String(c.id)) ? ' selected' : '';
                html += '<option value="' + c.id + '" data-name="' + ecEsc(c.name) +
                        '" data-phone="' + ecEsc(c.phone) + '"' + sel + '>' + ecEsc(c.name) + '</option>';
            });
            return html;
        }

        // Terapkan tampilan "customer saat ini"
        function ecRenderCurrent(customerId) {
            let current  = document.getElementById('ecCurrent');
            let currentVal = document.getElementById('ecCurrentVal');
            let avatar   = document.getElementById('ecAvatar');
            let state    = document.getElementById('ecState');

            if (customerId) {
                let found = ecList().find(c => String(c.id) === String(customerId));
                let name = found ? found.name : 'Customer #' + customerId;
                currentVal.textContent = name;
                avatar.textContent = name.trim().charAt(0).toUpperCase();
                state.textContent = 'Tersimpan';
                current.classList.add('has-value');
            } else {
                currentVal.textContent = 'Belum ada nama';
                avatar.textContent = '?';
                state.textContent = 'Kosong';
                current.classList.remove('has-value');
            }
        }

        // Dipakai showDetail() untuk tahu apakah modal detail sedang dibuka
        let ecReturnToDetail = false;

        function editCustomer(id, code, customerId, status) {
            if (status !== 'waiting') {
                QToast('Tidak dapat diedit', 'Customer hanya dapat diubah pada pesanan waiting.', 'warning');
                return;
            }
            ecOrderId = id;
            ecOrderStatus = status;
            ecReturnToDetail = false;

            let openEdit = function() {
                if (!orderEditModalInstance) {
                    orderEditModalInstance = new bootstrap.Modal(document.getElementById('orderEditModal'));
                }
                orderEditModalInstance.show();

                document.getElementById('ecOrderCode').textContent = code;

                let sel = document.getElementById('ecSelect');
                sel.innerHTML = ecBuildOptions(customerId);

                ecRenderCurrent(customerId);

                let $sel = $(sel);
                if ($sel.hasClass('select2-hidden-accessible')) $sel.select2('destroy');
                $sel.select2({
                    width: '100%',
                    placeholder: 'Cari atau pilih customer...',
                    allowClear: true,
                    dropdownParent: $('#orderEditModal'),
                    language: {
                        noResults: function () { return 'Customer tidak ditemukan'; },
                        searching: function () { return 'Mencari...' }
                    }
                });
            };

            // Modal detail ditutup lebih dulu, agar tidak ada dua modal bertumpuk
            let detailEl = document.getElementById('orderDetailModal');
            let detailOpen = detailEl && detailEl.classList.contains('show');
            ecReturnToDetail = !!detailOpen;

            if (detailOpen) {
                if (!orderDetailModalInstance) {
                    orderDetailModalInstance = new bootstrap.Modal(detailEl);
                }
                orderDetailModalInstance.hide();
                detailEl.addEventListener('hidden.bs.modal', openEdit, { once: true });
            } else {
                openEdit();
            }
        }

        function ecSave(forceNull) {
            if (ecOrderStatus !== 'waiting') {
                QToast('Tidak dapat diedit', 'Customer hanya dapat diubah pada pesanan waiting.', 'warning');
                return;
            }
            // Select kosong = hapus nama customer, jadi tidak perlu konfirmasi tambahan
            let value = forceNull ? null : ($('#ecSelect').val() || null);

            let btn = document.getElementById('ecSave');
            let old = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Menyimpan...';

            $.post('order-customer-edit.php', {
                order_id: ecOrderId,
                customer_id: value === null ? '' : value
            }, function(res) {
                btn.disabled = false;
                btn.innerHTML = old;

                if (res.status === 'success') {
                    QToast('Berhasil!',
                        res.customer_name ? 'Customer diubah menjadi ' + res.customer_name + '.' : 'Nama customer dihapus.',
                        'success');

                    refreshOrders();

                    // Kalau dipanggil dari modal detail, tutup edit lalu buka lagi
                    // supaya isi detail ikut terupdate.
                    let reopen = function() {
                        if (ecReturnToDetail) showDetail(ecOrderId);
                        ecReturnToDetail = false;
                    };

                    let editEl = document.getElementById('orderEditModal');
                    editEl.addEventListener('hidden.bs.modal', reopen, { once: true });
                    orderEditModalInstance.hide();
                } else {
                    QToast('Gagal!', res.message || 'Terjadi kesalahan.', 'error');
                }
            }, 'json').fail(function() {
                btn.disabled = false;
                btn.innerHTML = old;
                QToast('Gagal!', 'Tidak dapat terhubung ke server.', 'error');
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            let save = document.getElementById('ecSave');
            let clear = document.getElementById('ecClear');
            if (save) save.addEventListener('click', function() { ecSave(false); });
            if (clear) clear.addEventListener('click', function() { ecSave(true); });
        });

        function showDetail(id) {
            if (!orderDetailModalInstance) {
                orderDetailModalInstance = new bootstrap.Modal(document.getElementById('orderDetailModal'));
            }
            orderDetailModalInstance.show();

            const container = document.getElementById('order-detail-body');
            container.innerHTML = `<div class="text-center py-4"><i class="fas fa-spinner fa-spin"></i> Memuat...</div>`;

            fetch(`order-detail.php?id=${id}`)
                .then((res) => res.json())
                .then((data) => {
                    if (data.status === "success") {
                        const order = data.order;
                        const items = data.items;

                        let total = 0;
                        let html = `
                <div class="order-info-badges">
                    <div class="order-detail-chips">
                        <span class="od-chip oc-chip-code text-capitalize">
                            <i class="fas fa-file-invoice"></i> ${order.code}
                        </span>

                        <span class="od-chip oc-chip-date">
                            <i class="fas fa-calendar-alt"></i> ${order.tanggal}
                        </span>

                        <span class="od-chip ${order.status_payment === 'paid' ? 's-paid' : 's-wait'}">
                            <i class="fas ${order.status_payment === 'paid' ? 'fa-check-circle' : 'fa-spinner fa-spin'}"></i> 
                            ${order.status_payment === 'paid' ? 'Terbayar' : 'Menunggu Pembayaran'}
                        </span>

                        ${data.customer ? `
                        <span class="od-chip oc-chip-customer">
                            <i class="fas fa-user"></i> ${data.customer.name}
                        </span>` : `
                        <span class="od-chip oc-chip-nocustomer" title="Pesanan tanpa nama customer">
                            <i class="fas fa-user-slash"></i> Tanpa Nama
                        </span>`}
                    </div>

                    <div class="order-detail-actions ${order.status_payment === 'waiting' ? 'has-edit' : 'is-paid'}">
                        ${order.status_payment === 'waiting' ? `
                        <button type="button" class="ec-btn ec-btn-edit" id="orderDetailEditCustomer">
                            <i class="fas fa-user-pen"></i> Edit Customer
                        </button>` : ''}
                        <button type="button" class="btn btn-print text-white" onclick="printReceipt(${order.id})">
                            <i class="fas fa-print text-white"></i> Print
                        </button>
                    </div>

                </div>
                <hr class="od-divider">
                `;

                        items.forEach((item) => {
                            const subtotal = (item.subtotal != null) ? Number(item.subtotal) : item.qty * item.price;
                            total += subtotal;

                            const thumb = item.photo
                                ? `<img src="../../assets/img/products/${item.photo}" alt="${item.product_name}">`
                                : `<div class="order-item-img order-item-img-empty"><i class="fas fa-box-open"></i></div>`;

                            const eye = item.product_combo_id
                                ? `<button type="button" class="combo-eye" onclick="event.stopPropagation();showComboDetail('c${item.product_combo_id}', ${item.qty})" title="Lihat detail racikan" aria-label="Lihat detail racikan"><i class="fas fa-eye"></i></button>`
                                : '';

                            html += `
                    <div class="order-item">
                    ${thumb}
                    <div class="order-item-info">
                        <strong class="text-capitalize">${item.product_name}</strong>
                        <div class="order-item-badges">
                        <span class="badge-price">Rp ${Number(item.price).toLocaleString()}</span>
                        <span class="badge-qty">Qty: ${item.qty}</span>
                        ${eye}
                        </div>
                    </div>
                    <div class="order-item-subtotal">Rp ${subtotal.toLocaleString()}</div>
                    </div>
                `;
                        });

                        html += `
                <div class="order-total-box mt-4">
                    <i class="fas fa-money-bill-wave"></i> Total keseluruhan: Rp ${total.toLocaleString()}
                </div>
                `;

                        container.innerHTML = html;
                        if (order.status_payment === 'waiting') {
                            const editButton = container.querySelector('#orderDetailEditCustomer');
                            if (editButton) {
                                editButton.addEventListener('click', function() {
                                    editCustomer(
                                        order.id,
                                        order.code,
                                        data.customer ? data.customer.id : null,
                                        order.status_payment
                                    );
                                });
                            }
                        }
                    } else {
                        container.innerHTML = `
                <div class="text-center text-danger py-4">
                    <i class="fas fa-exclamation-triangle"></i> ${data.message}
                </div>
                `;
                    }
                })
                .catch((err) => {
                    container.innerHTML = `
                <div class="text-center text-danger py-4">
                <i class="fas fa-exclamation-triangle"></i> Terjadi kesalahan memuat data.
                </div>
            `;
                    console.error(err);
                });
        }

        function printReceipt(id) {
            const receiptUrl = `../receipt.php?id=${id}`;

            // buka struk di tab baru
            const newWindow = window.open(receiptUrl, '_blank');

            // OPTIONAL: auto focus
            if (newWindow) {
                newWindow.focus();
            }

            // SHARE (jika user klik manual)
            if (navigator.share) {
                navigator.share({
                    title: 'Struk Pembelian',
                    text: 'Berikut struk pembelian',
                    url: receiptUrl
                }).catch(err => console.log(err));
            }
        }
    </script>
</body>

</html>
