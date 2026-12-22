<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('sales_return') && !has_permission('sales')) {
    require_permission('sales_return');
}

$customers = $conn->query("SELECT id, name, phone, current_balance FROM customers WHERE status = 'active' ORDER BY name ASC");
$accounts = $conn->query("SELECT id, name FROM financial_accounts ORDER BY id ASC");
$units_res = $conn->query("SELECT id, name, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$all_units = [];
while ($ur = $units_res->fetch_assoc()) $all_units[] = $ur;

$page_title = 'Loose Sales Return (Without Bill)';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-arrow-return-left me-1 text-warning"></i> Loose Sales Return (بغیر بل واپسی)</h4>
        <small class="text-muted">Accept returned items without an invoice, restore stock & adjust customer Khata or refund cash</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/sales/returns.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Returns
    </a>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card card-custom p-3 mb-3 position-relative">
            <div class="input-group">
                <span class="input-group-text bg-warning text-dark"><i class="bi bi-upc-scan fs-5"></i></span>
                <input type="text" id="lrSearch" class="form-control form-control-lg" placeholder="Scan product barcode or search item name/code..." autofocus autocomplete="off">
                <button class="btn btn-outline-primary px-3" type="button" id="btnLrScanner" title="Scan Product Barcode">
                    <i class="bi bi-camera-fill fs-5"></i>
                </button>
            </div>
            <div id="lrSearchResults" class="search-results-floating d-none"></div>
        </div>

        <div class="card card-custom">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 no-datatable">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th style="width: 110px;" class="text-center">Return Qty</th>
                            <th style="width: 140px;">Unit</th>
                            <th style="width: 130px;" class="text-end">Price (<?= CURRENCY ?>)</th>
                            <th style="width: 120px;" class="text-end">Total</th>
                            <th style="width: 40px;"></th>
                        </tr>
                    </thead>
                    <tbody id="lrBody">
                        <tr><td colspan="6" class="text-center py-4 text-muted">Search or scan a product to return</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card card-custom p-3">
            <h6 class="fw-bold border-bottom pb-2 mb-3">Customer & Refund</h6>
            <div class="mb-3">
                <label class="form-label small fw-bold">Customer *</label>
                <select id="lrCustomerId" class="form-select">
                    <?php while ($c = $customers->fetch_assoc()): ?>
                        <option value="<?= $c['id'] ?>"><?= clean_input($c['name']) ?> (<?= clean_input($c['phone']) ?>)</option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="bg-light p-3 rounded mb-3 d-flex justify-content-between">
                <span class="fw-bold">Return Value:</span>
                <strong class="fs-5 text-danger" id="lrTotal"><?= CURRENCY ?> 0.00</strong>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">Refund Method</label>
                <select id="lrRefundMethod" class="form-select">
                    <option value="credit_adjustment">Adjust Customer Khata / Credit</option>
                    <option value="cash">Cash Refund</option>
                    <option value="bank">Bank Refund</option>
                    <option value="jazzcash">JazzCash</option>
                    <option value="easypaisa">Easypaisa</option>
                </select>
            </div>
            <div class="mb-3" id="lrAccWrap" style="display:none;">
                <label class="form-label small fw-bold">Refund From Account</label>
                <select id="lrAccountId" class="form-select">
                    <?php while ($a = $accounts->fetch_assoc()): ?>
                        <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="mb-3" id="lrAmtWrap" style="display:none;">
                <label class="form-label small fw-bold">Cash Refund Amount (<?= CURRENCY ?>)</label>
                <input type="number" step="0.5" min="0" id="lrRefundAmount" class="form-control fw-bold text-danger" value="0">
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">Notes / Reason</label>
                <input type="text" id="lrNotes" class="form-control form-control-sm" placeholder="e.g. Loose return without receipt">
            </div>
            <button type="button" class="btn btn-warning w-100 fw-bold py-2" id="btnSubmitLr">
                <i class="bi bi-check-circle me-1"></i> Confirm Loose Return
            </button>
        </div>
    </div>
</div>

<!-- Camera Scanner Modal -->
<div class="modal fade" id="modalLrScanner" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-camera-fill text-warning me-1"></i> Scan Product Barcode</h6>
                <button type="button" class="btn-close btn-close-white" onclick="stopLrScanner()"></button>
            </div>
            <div class="modal-body text-center p-3">
                <div id="lrBarcodeReader" style="width:100%; min-height:260px; background:#000; border-radius:8px;"></div>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/html5-qrcode.min.js"></script>
<script>
let lrCart = [];
const lrUnits = <?= json_encode($all_units) ?>;
let lrList = [];
let lrTmo = null;
let lrQr = null;

function getLrUnitMeta(uid) {
    return lrUnits.find(u => parseInt(u.id) === parseInt(uid)) || { step_value: 0.5 };
}

$('#lrSearch').on('input', function() {
    clearTimeout(lrTmo);
    const term = $(this).val().trim();
    if (!term) { $('#lrSearchResults').addClass('d-none'); return; }
    lrTmo = setTimeout(() => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term), function(res) {
            if (res.success && res.data.length > 0) {
                lrList = res.data;
                let h = '';
                res.data.forEach((p, i) => {
                    h += `<div class="search-result-item" onclick="addLrItem(lrList[${i}])"><div><strong>${p.name}</strong><br><small class="text-muted">${p.code}</small></div><span class="badge bg-primary">${APP_CURRENCY} ${parseFloat(p.retail_price).toFixed(2)}</span></div>`;
                });
                $('#lrSearchResults').html(h).removeClass('d-none');
            }
        });
    }, 200);
});

function addLrItem(p) {
    lrCart.push({
        product_id: parseInt(p.id),
        name: p.name,
        code: p.code,
        unit_id: parseInt(p.unit_id),
        conversion_factor: 1,
        base_price: parseFloat(p.retail_price) || 0,
        price: parseFloat(p.retail_price) || 0,
        qty: 1
    });
    $('#lrSearch').val('');
    $('#lrSearchResults').addClass('d-none');
    renderLrCart();
}

function renderLrCart() {
    let h = '';
    let tot = 0;
    lrCart.forEach((it, idx) => {
        const meta = getLrUnitMeta(it.unit_id);
        const step = parseFloat(meta.step_value || 1);
        const line = it.qty * it.price;
        tot += line;
        let opts = '';
        lrUnits.forEach(u => {
            opts += `<option value="${u.id}" ${parseInt(u.id) === parseInt(it.unit_id) ? 'selected' : ''}>${u.name} (${u.code})</option>`;
        });
        h += `<tr>
            <td><strong>${it.name}</strong><br><small class="text-muted">${it.code}</small></td>
            <td><input type="number" step="${step}" min="${step}" class="form-control form-control-sm text-center" value="${it.qty}" onchange="lrCart[${idx}].qty=Math.max(0.01,parseFloat(this.value)||1);renderLrCart();"></td>
            <td><select class="form-select form-select-sm" onchange="lrCart[${idx}].unit_id=parseInt(this.value);renderLrCart();">${opts}</select></td>
            <td><input type="number" step="0.5" min="0" class="form-control form-control-sm text-end" value="${it.price}" onchange="lrCart[${idx}].price=Math.max(0,parseFloat(this.value)||0);renderLrCart();"></td>
            <td class="text-end fw-bold">${APP_CURRENCY} ${line.toFixed(2)}</td>
            <td><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="lrCart.splice(${idx},1);renderLrCart();"><i class="bi bi-trash"></i></button></td>
        </tr>`;
    });
    $('#lrBody').html(h || '<tr><td colspan="6" class="text-center py-4 text-muted">Search or scan a product to return</td></tr>');
    $('#lrTotal').text(APP_CURRENCY + ' ' + tot.toFixed(2));
    if ($('#lrRefundMethod').val() !== 'credit_adjustment') {
        $('#lrRefundAmount').val(tot.toFixed(2));
    }
}

$('#lrRefundMethod').on('change', function() {
    if ($(this).val() === 'credit_adjustment') {
        $('#lrAccWrap, #lrAmtWrap').hide();
        $('#lrRefundAmount').val(0);
    } else {
        $('#lrAccWrap, #lrAmtWrap').show();
        renderLrCart();
    }
});

$('#btnSubmitLr').click(function() {
    if (lrCart.length === 0) { alert('Add at least one item.'); return; }
    $(this).prop('disabled', true).text('Processing...');
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/sales.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'create_loose_return',
            customer_id: $('#lrCustomerId').val(),
            items: lrCart,
            refund_method: $('#lrRefundMethod').val(),
            account_id: $('#lrAccountId').val(),
            refund_amount: parseFloat($('#lrRefundAmount').val()) || 0,
            notes: $('#lrNotes').val()
        }),
        success: function(res) {
            if (res.success) {
                alert(res.message);
                window.location.href = '<?= BASE_URL ?>/modules/sales/returns.php';
            } else {
                alert('Error: ' + res.message);
                $('#btnSubmitLr').prop('disabled', false).text('Confirm Loose Return');
            }
        }
    });
});

$('#btnLrScanner').click(function() {
    new bootstrap.Modal(document.getElementById('modalLrScanner')).show();
    if (!lrQr) lrQr = new Html5Qrcode('lrBarcodeReader');
    lrQr.start({ facingMode: 'environment' }, { fps: 12, qrbox: { width: 250, height: 150 } }, (txt) => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(txt), function(res) {
            if (res.success && res.data.length > 0) {
                addLrItem(res.data[0]);
                stopLrScanner();
            }
        });
    }, () => {});
});

function stopLrScanner() {
    const m = bootstrap.Modal.getInstance(document.getElementById('modalLrScanner'));
    if (lrQr && lrQr.isScanning) {
        lrQr.stop().then(() => m && m.hide()).catch(() => m && m.hide());
    } else if (m) {
        m.hide();
    }
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
