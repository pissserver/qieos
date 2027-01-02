<?php
include '../../sessions/session.php';

$canViewSales = in_array(($user['role'] ?? ''), ['developer', 'administrator', 'staff kasir'], true);
$defaultTab = $canViewSales ? 'sales' : 'tenant';
?>

<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Rekap - Qieos</title>
    <?php include '../../script/headscript.php'; ?>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/pages/recap.css?v=<?php echo filemtime(__DIR__ . '/../../css/pages/recap.css'); ?>-mobile-2">
</head>
<body>
<?php include '../components/sidebar.php'; ?>

<main class="content">
<?php include '../components/navbar.php'; ?>

<div class="container-fluid px-0 recap-page">
    <section class="recap-hero">
        <div class="recap-hero-copy">
            <span class="recap-hero-kicker">PUSAT LAPORAN</span>
            <h1>Rekap Harian</h1>
            <p>Ringkasan penjualan dan pembayaran tenant dalam satu tampilan yang cepat dibaca.</p>
        </div>
        <span class="recap-hero-icon" aria-hidden="true"><i class="fas fa-chart-pie"></i></span>
    </section>

    <section class="recap-shell">
        <div class="recap-tabs" role="tablist" aria-label="Jenis rekap">
            <?php if($canViewSales): ?>
            <button type="button"
                    class="recap-tab is-active"
                    id="salesTab"
                    role="tab"
                    aria-selected="true"
                    aria-controls="salesPanel"
                    data-recap-tab="sales">
                <i class="fas fa-cash-register" aria-hidden="true"></i>
                <span>Penjualan</span>
            </button>
            <?php endif; ?>

            <button type="button"
                    class="recap-tab<?= !$canViewSales ? ' is-active' : '' ?>"
                    id="tenantTab"
                    role="tab"
                    aria-selected="<?= !$canViewSales ? 'true' : 'false' ?>"
                    aria-controls="tenantPanel"
                    data-recap-tab="tenant">
                <i class="fas fa-building" aria-hidden="true"></i>
                <span>Tenant</span>
            </button>
        </div>

        <?php if($canViewSales): ?>
        <div class="recap-panel is-active"
             id="salesPanel"
             role="tabpanel"
             aria-labelledby="salesTab"
             data-recap-panel="sales">
            <div class="recap-filter-card">
                <div class="recap-filter-heading">
                    <span class="recap-filter-icon" aria-hidden="true">
                        <i class="fas fa-cash-register"></i>
                    </span>
                    <div class="recap-filter-copy">
                        <span class="recap-filter-kicker">PERIODE PENJUALAN</span>
                        <strong>Pilih rentang tanggal</strong>
                        <span class="recap-filter-note">Gunakan preset cepat atau tentukan tanggal sendiri.</span>
                    </div>
                    <span class="recap-filter-range" aria-hidden="true">
                        <i class="fas fa-calendar-range"></i>
                        RANGE
                    </span>
                </div>

                <div class="recap-filter-grid">
                    <label class="recap-date-field">
                        <span>Tanggal Awal</span>
                        <span class="recap-date-control">
                            <i class="fas fa-calendar-day" aria-hidden="true"></i>
                            <input type="date" id="salesFirstDate" required>
                        </span>
                    </label>

                    <label class="recap-date-field">
                        <span>Tanggal Akhir</span>
                        <span class="recap-date-control">
                            <i class="fas fa-calendar-check" aria-hidden="true"></i>
                            <input type="date" id="salesLastDate" required>
                        </span>
                    </label>

                    <div class="recap-presets" aria-label="Preset tanggal penjualan">
                        <button type="button" class="recap-preset is-active" data-preset="today" aria-pressed="true">Hari Ini</button>
                        <button type="button" class="recap-preset" data-preset="yesterday" aria-pressed="false">Kemarin</button>
                        <button type="button" class="recap-preset" data-preset="week" aria-pressed="false">7 Hari</button>
                        <button type="button" class="recap-preset" data-preset="month" aria-pressed="false">Bulan Ini</button>
                        <button type="button" class="recap-print-btn" id="salesPrintBtn">
                            <i class="fas fa-print" aria-hidden="true"></i>
                            <span>Print Rekap</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="recap-summary-grid" aria-live="polite">
                <article class="recap-summary-card recap-summary-primary">
                    <span class="recap-summary-icon"><i class="fas fa-wallet" aria-hidden="true"></i></span>
                    <span class="recap-summary-copy">
                        <span>Total Nominal</span>
                        <strong id="salesNominal">Rp 0</strong>
                    </span>
                </article>
                <article class="recap-summary-card">
                    <span class="recap-summary-icon"><i class="fas fa-cubes" aria-hidden="true"></i></span>
                    <span class="recap-summary-copy">
                        <span>Total Qty Terjual</span>
                        <strong id="salesQty">0</strong>
                    </span>
                </article>
                <article class="recap-summary-card">
                    <span class="recap-summary-icon"><i class="fas fa-boxes-stacked" aria-hidden="true"></i></span>
                    <span class="recap-summary-copy">
                        <span>Produk / Racikan</span>
                        <strong id="salesItems">0</strong>
                    </span>
                </article>
            </div>

            <div class="recap-data-card" id="salesDataCard" aria-busy="true">
                <div class="recap-data-heading">
                    <div>
                        <span class="recap-data-kicker">DETAIL PRODUK</span>
                        <strong>Produk terjual</strong>
                    </div>
                    <span class="recap-period-label" id="salesPeriodLabel"></span>
                </div>
                <div class="recap-table-wrap">
                    <table class="recap-table recap-sales-table">
                        <thead>
                            <tr>
                                <th>Produk</th>
                                <th class="recap-cell-center">Qty</th>
                                <th>Kasir</th>
                                <th class="recap-cell-right">Harga / Unit</th>
                                <th class="recap-cell-right">Nominal</th>
                            </tr>
                        </thead>
                        <tbody id="salesTableBody"></tbody>
                        <tfoot id="salesTableFoot" class="recap-sales-foot" hidden>
                            <tr>
                                <td colspan="5">
                                    <span class="recap-footer-grid">
                                        <strong>Total</strong>
                                        <span id="salesFootQty" class="recap-footer-qty">0</span>
                                        <span id="salesFootNominal" class="recap-footer-nominal">Rp 0</span>
                                    </span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div class="recap-data-state" id="salesDataState">
                    <i class="fas fa-spinner fa-spin" aria-hidden="true"></i>
                    <span>Memuat data penjualan...</span>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="recap-panel<?= !$canViewSales ? ' is-active' : '' ?>"
             id="tenantPanel"
             role="tabpanel"
             aria-labelledby="tenantTab"
             data-recap-panel="tenant"
             <?= $canViewSales ? 'hidden' : '' ?>>
            <div class="recap-filter-card">
                <div class="recap-filter-heading">
                    <span class="recap-filter-icon" aria-hidden="true">
                        <i class="fas fa-building"></i>
                    </span>
                    <div class="recap-filter-copy">
                        <span class="recap-filter-kicker">PERIODE PEMBAYARAN</span>
                        <strong>Pilih rentang dan jenis pembayaran</strong>
                        <span class="recap-filter-note">Pilih periode lalu tentukan tenant atau utilitas.</span>
                    </div>
                    <span class="recap-filter-range" aria-hidden="true">
                        <i class="fas fa-sliders"></i>
                        FILTER
                    </span>
                </div>

                <div class="recap-filter-grid recap-filter-grid-tenant">
                    <label class="recap-date-field">
                        <span>Tanggal Awal</span>
                        <span class="recap-date-control">
                            <i class="fas fa-calendar-day" aria-hidden="true"></i>
                            <input type="date" id="tenantFirstDate" required>
                        </span>
                    </label>

                    <label class="recap-date-field">
                        <span>Tanggal Akhir</span>
                        <span class="recap-date-control">
                            <i class="fas fa-calendar-check" aria-hidden="true"></i>
                            <input type="date" id="tenantLastDate" required>
                        </span>
                    </label>

                    <label class="recap-date-field recap-type-field">
                        <span>Jenis Pembayaran</span>
                        <span class="recap-date-control">
                            <i class="fas fa-tags" aria-hidden="true"></i>
                            <select id="tenantType">
                                <option value="all">Semua Pembayaran</option>
                                <option value="tenant">Tenant</option>
                                <option value="utility">Air & Listrik</option>
                            </select>
                        </span>
                    </label>

                    <div class="recap-presets" aria-label="Preset tanggal tenant">
                        <button type="button" class="recap-preset is-active" data-preset="today" aria-pressed="true">Hari Ini</button>
                        <button type="button" class="recap-preset" data-preset="yesterday" aria-pressed="false">Kemarin</button>
                        <button type="button" class="recap-preset" data-preset="week" aria-pressed="false">7 Hari</button>
                        <button type="button" class="recap-preset" data-preset="month" aria-pressed="false">Bulan Ini</button>
                        <button type="button" class="recap-print-btn" id="tenantPrintBtn">
                            <i class="fas fa-print" aria-hidden="true"></i>
                            <span>Print Rekap</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="recap-summary-grid" aria-live="polite">
                <article class="recap-summary-card recap-summary-primary">
                    <span class="recap-summary-icon"><i class="fas fa-wallet" aria-hidden="true"></i></span>
                    <span class="recap-summary-copy">
                        <span>Total Nominal</span>
                        <strong id="tenantNominal">Rp 0</strong>
                    </span>
                </article>
                <article class="recap-summary-card">
                    <span class="recap-summary-icon"><i class="fas fa-receipt" aria-hidden="true"></i></span>
                    <span class="recap-summary-copy">
                        <span>Total Pembayaran</span>
                        <strong id="tenantCount">0</strong>
                    </span>
                </article>
                <article class="recap-summary-card">
                    <span class="recap-summary-icon"><i class="fas fa-chart-line" aria-hidden="true"></i></span>
                    <span class="recap-summary-copy">
                        <span>Rata-rata</span>
                        <strong id="tenantAverage">Rp 0</strong>
                    </span>
                </article>
            </div>

            <div class="recap-data-card" id="tenantDataCard" aria-busy="true">
                <div class="recap-data-heading">
                    <div>
                        <span class="recap-data-kicker">DETAIL PEMBAYARAN</span>
                        <strong>Riwayat pembayaran</strong>
                    </div>
                    <span class="recap-period-label" id="tenantPeriodLabel"></span>
                </div>
                <div class="recap-table-wrap">
                    <table class="recap-table recap-tenant-table">
                        <thead>
                            <tr>
                                <th>Tenant</th>
                                <th>Jenis</th>
                                <th>Tanggal</th>
                                <th>Kasir</th>
                                <th class="recap-cell-right">Nominal</th>
                            </tr>
                        </thead>
                        <tbody id="tenantTableBody"></tbody>
                        <tfoot id="tenantTableFoot" class="recap-tenant-foot" hidden>
                            <tr>
                                <td colspan="5">
                                    <span class="recap-footer-grid recap-footer-grid-tenant">
                                        <strong>Total</strong>
                                        <span id="tenantFootNominal" class="recap-footer-nominal">Rp 0</span>
                                    </span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div class="recap-data-state" id="tenantDataState">
                    <i class="fas fa-spinner fa-spin" aria-hidden="true"></i>
                    <span>Memuat data pembayaran...</span>
                </div>
            </div>
        </div>
    </section>
</div>
</main>

<?php include '../../script/footscript.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function(){
    const defaultTab = <?= json_encode($defaultTab) ?>;
    const tabButtons = Array.from(document.querySelectorAll('[data-recap-tab]'));
    const panels = Array.from(document.querySelectorAll('[data-recap-panel]'));
    const loadedTabs = {};
    const requests = {};
    const dateTimers = {};

    function pad(value){
        return String(value).padStart(2, '0');
    }

    function toIso(date){
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
    }

    function today(){
        return new Date();
    }

    function presetRange(preset){
        const end = today();
        const start = new Date(end);

        if(preset === 'yesterday'){
            start.setDate(start.getDate() - 1);
            end.setDate(end.getDate() - 1);
        }else if(preset === 'week'){
            start.setDate(start.getDate() - 6);
        }else if(preset === 'month'){
            start.setDate(1);
        }

        return {first: toIso(start), last: toIso(end)};
    }

    function formatDate(value){
        if(!value) return '-';
        const parts = value.split('-');
        if(parts.length !== 3) return value;
        return parts[2] + ' ' + ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'][Number(parts[1]) - 1] + ' ' + parts[0];
    }

    function formatMoney(value){
        return 'Rp ' + Number(value || 0).toLocaleString('id-ID', {maximumFractionDigits: 0});
    }

    function escapeHtml(value){
        const div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function setPanelState(tab, state, message){
        const card = document.getElementById(tab + 'DataCard');
        const stateElement = document.getElementById(tab + 'DataState');
        card.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
        stateElement.className = 'recap-data-state' + (state === 'error' ? ' is-error' : '');
        stateElement.innerHTML = state === 'loading'
            ? '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i><span>' + escapeHtml(message || 'Memuat data...') + '</span>'
            : state === 'error' || state === 'empty'
                ? '<i class="fas ' + (state === 'error' ? 'fa-circle-exclamation' : 'fa-inbox') + '" aria-hidden="true"></i><span>' + escapeHtml(message || 'Data tidak tersedia.') + '</span>'
                : '';
    }

    function setPreset(tab, preset, shouldLoad){
        const range = presetRange(preset);
        document.getElementById(tab + 'FirstDate').value = range.first;
        document.getElementById(tab + 'LastDate').value = range.last;

        const panel = document.querySelector('[data-recap-panel="' + tab + '"]');
        panel.querySelectorAll('.recap-preset').forEach(function(button){
            const active = button.dataset.preset === preset;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });

        if(shouldLoad !== false) loadTab(tab);
    }

    function setCustomPreset(tab){
        const panel = document.querySelector('[data-recap-panel="' + tab + '"]');
        panel.querySelectorAll('.recap-preset').forEach(function(button){
            button.classList.remove('is-active');
            button.setAttribute('aria-pressed', 'false');
        });
    }

    function renderSales(data){
        document.getElementById('salesNominal').textContent = formatMoney(data.summary.nominal);
        document.getElementById('salesQty').textContent = Number(data.summary.qty || 0).toLocaleString('id-ID');
        document.getElementById('salesItems').textContent = Number(data.summary.item_count || 0).toLocaleString('id-ID');
        document.getElementById('salesPeriodLabel').textContent = formatDate(data.first_date) + ' — ' + formatDate(data.last_date);

        const body = document.getElementById('salesTableBody');
        const foot = document.getElementById('salesTableFoot');
        body.innerHTML = '';
        foot.hidden = true;

        if(!data.rows.length){
            setPanelState('sales', 'empty', 'Tidak ada penjualan pada periode ini.');
            return;
        }

        setPanelState('sales', 'ready', '');
        foot.hidden = false;
        document.getElementById('salesFootQty').textContent = Number(data.summary.qty || 0).toLocaleString('id-ID');
        document.getElementById('salesFootNominal').textContent = formatMoney(data.summary.nominal);
        data.rows.forEach(function(row){
            const typeBadge = row.is_combo
                ? '<span class="recap-type-badge recap-type-racikan">Racikan</span>'
                : '<span class="recap-type-badge recap-type-product">Produk</span>';
            const tr = document.createElement('tr');
            tr.innerHTML =
                '<td data-label="Produk">' +
                    '<span class="recap-product-name">' + escapeHtml(row.item_name) + '</span>' +
                    '<span class="recap-product-meta">' + typeBadge + ' ' + escapeHtml(row.item_code || 'Produk') + '</span>' +
                '</td>' +
                '<td class="recap-cell-center" data-label="Qty"><strong>' + Number(row.qty).toLocaleString('id-ID') + '</strong></td>' +
                '<td data-label="Kasir"><span class="recap-cashier">' + escapeHtml(row.cashier_names || '-') + '</span></td>' +
                '<td class="recap-cell-right" data-label="Harga / Unit">' + formatMoney(row.price) + '</td>' +
                '<td class="recap-cell-right recap-nominal" data-label="Nominal">' + formatMoney(row.nominal) + '</td>';
            body.appendChild(tr);
        });
    }

    function renderTenant(data){
        document.getElementById('tenantNominal').textContent = formatMoney(data.summary.nominal);
        document.getElementById('tenantCount').textContent = Number(data.summary.payment_count || 0).toLocaleString('id-ID');
        document.getElementById('tenantAverage').textContent = formatMoney(data.summary.average);
        document.getElementById('tenantPeriodLabel').textContent = formatDate(data.first_date) + ' — ' + formatDate(data.last_date);

        const body = document.getElementById('tenantTableBody');
        const foot = document.getElementById('tenantTableFoot');
        body.innerHTML = '';
        foot.hidden = true;

        if(!data.rows.length){
            setPanelState('tenant', 'empty', 'Tidak ada pembayaran pada periode ini.');
            return;
        }

        setPanelState('tenant', 'ready', '');
        foot.hidden = false;
        document.getElementById('tenantFootNominal').textContent = formatMoney(data.summary.nominal);
        data.rows.forEach(function(row){
            const tr = document.createElement('tr');
            tr.innerHTML =
                '<td data-label="Tenant"><span class="recap-product-name">' + escapeHtml(row.tenant_name) + '</span></td>' +
                '<td class="recap-cell-center" data-label="Jenis"><span class="recap-type-badge recap-type-' + escapeHtml(row.payment_type) + '">' + escapeHtml(row.payment_type_label) + '</span></td>' +
                '<td data-label="Tanggal">' + escapeHtml(formatDate(row.payment_date.slice(0, 10))) + '</td>' +
                '<td data-label="Kasir">' + escapeHtml(row.cashier_name) + '</td>' +
                '<td class="recap-cell-right recap-nominal" data-label="Nominal">' + formatMoney(row.nominal) + '</td>';
            body.appendChild(tr);
        });
    }

    async function loadTab(tab){
        const firstInput = document.getElementById(tab + 'FirstDate');
        const lastInput = document.getElementById(tab + 'LastDate');
        const first = firstInput.value;
        const last = lastInput.value;

        if(!first || !last){
            setPanelState(tab, 'error', 'Tanggal awal dan akhir wajib diisi.');
            return;
        }
        if(first > last){
            setPanelState(tab, 'error', 'Tanggal awal tidak boleh lebih besar dari tanggal akhir.');
            return;
        }

        setPanelState(tab, 'loading', 'Memuat data...');
        if(requests[tab]) requests[tab].abort();
        const controller = new AbortController();
        requests[tab] = controller;

        const params = new URLSearchParams({
            tab: tab,
            first_date: first,
            last_date: last
        });
        if(tab === 'tenant') params.set('type', document.getElementById('tenantType').value);

        try{
            const response = await fetch('recap-data.php?' + params.toString(), {
                cache: 'no-store',
                signal: controller.signal
            });
            const result = await response.json();
            if(!response.ok || result.status !== 'success') throw new Error(result.msg || 'Data rekap gagal dimuat.');

            if(tab === 'sales') renderSales(result);
            else renderTenant(result);
            loadedTabs[tab] = true;
        }catch(error){
            if(error.name === 'AbortError') return;
            setPanelState(tab, 'error', error.message || 'Data rekap gagal dimuat.');
        }
    }

    function activateTab(tab){
        tabButtons.forEach(function(button){
            const active = button.dataset.recapTab === tab;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        panels.forEach(function(panel){
            const active = panel.dataset.recapPanel === tab;
            panel.classList.toggle('is-active', active);
            panel.hidden = !active;
        });
        if(!loadedTabs[tab]) loadTab(tab);
    }

    tabButtons.forEach(function(button){
        button.addEventListener('click', function(){
            activateTab(this.dataset.recapTab);
        });
    });

    ['sales', 'tenant'].forEach(function(tab){
        const panel = document.querySelector('[data-recap-panel="' + tab + '"]');
        if(!panel) return;

        panel.querySelectorAll('.recap-preset').forEach(function(button){
            button.addEventListener('click', function(){
                setPreset(tab, this.dataset.preset);
            });
        });

        [tab + 'FirstDate', tab + 'LastDate'].forEach(function(inputId){
            document.getElementById(inputId).addEventListener('change', function(){
                setCustomPreset(tab);
                clearTimeout(dateTimers[tab]);
                dateTimers[tab] = setTimeout(function(){ loadTab(tab); }, 220);
            });
        });
    });

    const tenantType = document.getElementById('tenantType');
    tenantType.addEventListener('change', function(){ loadTab('tenant'); });

    document.getElementById('salesPrintBtn')?.addEventListener('click', function(){
        const first = document.getElementById('salesFirstDate').value;
        const last = document.getElementById('salesLastDate').value;
        if(first && last) window.open('recap-print.php?first_date=' + encodeURIComponent(first) + '&last_date=' + encodeURIComponent(last), '_blank');
    });

    document.getElementById('tenantPrintBtn').addEventListener('click', function(){
        const first = document.getElementById('tenantFirstDate').value;
        const last = document.getElementById('tenantLastDate').value;
        const type = tenantType.value;
        if(first && last) window.open('recap-print-tenant.php?first_date=' + encodeURIComponent(first) + '&last_date=' + encodeURIComponent(last) + '&type=' + encodeURIComponent(type), '_blank');
    });

    ['sales', 'tenant'].forEach(function(tab){
        const panel = document.querySelector('[data-recap-panel="' + tab + '"]');
        if(!panel) return;
        setPreset(tab, 'today', false);
    });

    activateTab(defaultTab);
});
</script>
</body>
</html>
