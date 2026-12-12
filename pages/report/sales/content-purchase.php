<div id="purchaseContent" class="section-card report-panel" style="display:none;">

    <div class="panel-header panel-primary mb-4">
        <div class="panel-left">
            <div class="panel-icon">
                <i class="fas fa-file-invoice"></i>
            </div>

            <div>
                <div class="panel-title">
                    Laporan Pembelian
                </div>

                <div class="panel-subtitle">
                    Rekap atau detail pembelian berdasarkan form belanja.
                </div>
            </div>
        </div>
    </div>

    <div class="purchase-restock-alert" role="note">
        <span class="purchase-restock-alert-icon" aria-hidden="true">
            <i class="fas fa-circle-info"></i>
        </span>
        <div class="purchase-restock-alert-copy">
            <strong>Periksa status restock</strong>
            <span>Jika Harga/Satuan masih Rp 0, data tersebut belum direstock.</span>
        </div>
        <a class="btn btn-primary purchase-restock-alert-link"
           href="<?= BASE_URL ?>/pages/stock/restock.php"
           target="_blank"
           rel="noopener noreferrer"
           aria-label="Buka halaman Restock di tab baru">
            <span class="purchase-restock-link-icon" aria-hidden="true">
                <i class="fas fa-boxes-stacked"></i>
            </span>
            <span>Buka Restock</span>
            <i class="fas fa-arrow-up-right-from-square purchase-restock-link-external" aria-hidden="true"></i>
        </a>
    </div>

    <div class="report-filter">
        <div class="row">

            <div class="col-md-4">
                <label class="form-label fw-bold">
                    Form Belanja
                </label>
                <select
                    class="form-control"
                    id="purchase_form_id"
                    style="width: 100%;">
                    <option value="">Pilih Form Belanja</option>
                </select>
            </div>

            <div class="col-md-2 d-flex align-items-end">
                <input type="checkbox" id="purchase_detail" class="detail-toggle-input" onchange="toggleReportDetail('purchase')">
                <label class="detail-toggle" for="purchase_detail" title="Tampilkan rincian pembelian per produk.">
                    <span class="detail-toggle-icon"><i class="fas fa-list-ul"></i></span>
                    <span class="detail-toggle-text">Detail</span>
                    <span class="detail-toggle-switch"></span>
                </label>
            </div>

            <div class="col-md-6 d-flex align-items-end">
                <button id="purchaseExcelBtn" class="btn btn-success me-2 w-100" type="button" onclick="printExcel('purchase')">
                    <i class="fas fa-file-excel me-2"></i>
                    Export Excel
                    <span class="excel-label">Detail</span>
                </button>

                <button id="purchasePdfBtn" class="btn btn-danger w-100" type="button" onclick="printPDF('purchase')">
                    <i class="fas fa-file-pdf me-2"></i>
                    Print PDF
                </button>
            </div>

        </div>
    </div>

    <hr>

    <div class="table-responsive">
        <table class="table align-middle" id="reportTablePurchase">
            <thead>
                <tr>
                    <th class="text-center">Tgl Beli</th>
                    <th class="text-center">No Penerimaan Barang</th>
                    <th class="text-center">No Referensi</th>
                    <th class="text-center">No Invoice</th>
                    <th class="text-center">Nama Supplier</th>
                    <th class="text-center">Total Barang Masuk</th>
                    <th class="text-center">Total Pembayaran</th>
                </tr>
            </thead>

            <tbody id="reportPurchaseBody">
                <tr>
                    <td colspan="7">
                        <div class="loading-box">
                            <i class="fas fa-file-invoice"></i>
                            <h5>Belum Ada Data</h5>
                            <span>
                                Pilih form belanja untuk menampilkan rekap pembelian.
                            </span>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div id="reportPurchaseSummaryCard" class="mt-4" style="display:none;">
        <div class="d-flex align-items-center justify-content-between px-2 flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3">
                <div style="width:42px; height:42px; border-radius:12px; background:rgba(255,255,255,0.12); display:flex; align-items:center; justify-content:center; font-size:18px; color:#818cf8;">
                    <i class="fas fa-calculator"></i>
                </div>
                <div>
                    <div style="font-size:11px; text-transform:uppercase; letter-spacing:1px; color:#c7d2fe; font-weight:700;">Total Pembayaran</div>
                    <div style="font-size:12px; color:#94a3b8;">Akumulasi total pembayaran pada form ini</div>
                </div>
            </div>
            <div style="background: rgba(255,255,255,0.15); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.2); color: #fbbf24; font-size: 18px; font-weight: 800; padding: 8px 22px; border-radius: 14px; letter-spacing: 0.5px;" id="totalPurchaseAmountLabel">
                Rp 0
            </div>
        </div>
    </div>

</div>
