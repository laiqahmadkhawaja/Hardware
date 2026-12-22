<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('purchases');

$suppliers = $conn->query("SELECT id, name, company FROM suppliers WHERE status = 'active' ORDER BY name ASC");
$accounts = $conn->query("SELECT id, name FROM financial_accounts ORDER BY id ASC");
$units_res = $conn->query("SELECT id, name, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$all_units = [];
if ($units_res) {
    while ($ur = $units_res->fetch_assoc()) $all_units[] = $ur;
}

$page_title = 'New Purchase / Stock Receiving';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-bag-plus me-1 text-primary"></i> New Purchase Bill (خریداری)</h4>
        <small class="text-muted">Search or scan items, select units, update stock & weighted average cost</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/purchases/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Purchases
    </a>
</div>

<div class="row g-3">
    <!-- Left Column: Item Search & Purchase Table -->
    <div class="col-lg-8 d-flex flex-column">
        <div class="card card-custom p-3 mb-3 position-relative">
            <div class="input-group">
                <span class="input-group-text bg-primary text-white"><i class="bi bi-upc-scan fs-5"></i></span>
                <input type="text" id="purSearch" class="form-control form-control-lg" placeholder="Scan barcode or search product (name, code, category, brand)..." autofocus autocomplete="off">
                <button class="btn btn-outline-secondary" type="button" id="btnClearPurSearch"><i class="bi bi-x-lg"></i></button>
                <button class="btn btn-outline-primary px-3" type="button" id="btnPurScanner" title="Scan Barcode with Camera">
                    <i class="bi bi-camera-fill fs-5"></i>
                </button>
            </div>
            <div id="purSearchResults" class="search-results-floating d-none"></div>
        </div>

        <div class="card card-custom flex-grow-1">
            <div class="card-header d-flex justify-content-between align-items-center py-2 px-3">
                <span class="fw-bold"><i class="bi bi-list-check me-1 text-primary"></i> Purchase Items (<span id="purItemCount">0</span>)</span>
                <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="purCart=[]; renderPurCart();"><i class="bi bi-trash me-1"></i> Clear</button>
            </div>
            <div class="table-responsive" style="min-height: 320px;">
                <table class="table table-hover align-middle mb-0 no-datatable">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th style="width: 110px;" class="text-center">Qty</th>
                            <th style="width: 140px;">Unit</th>
                            <th style="width: 130px;" class="text-end">Unit Cost (<?= CURRENCY ?>)</th>
                            <th style="width: 120px;" class="text-end">Total</th>
                            <th style="width: 40px;"></th>
                        </tr>
                    </thead>
                    <tbody id="purCartBody">
                        <tr><td colspan="6" class="text-center py-5 text-muted">Search or scan a product above to add to purchase bill</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Right Column: Supplier & Payment Details -->
    <div class="col-lg-4">
        <div class="card card-custom p-3">
            <h6 class="fw-bold border-bottom pb-2 mb-3"><i class="bi bi-truck me-1 text-primary"></i> Supplier & Settlement</h6>
            <div class="mb-3">
                <label class="form-label small fw-bold">Supplier *</label>
                <select id="purSupplierId" class="form-select" required>
                    <option value="">-- Select Supplier --</option>
                    <?php while ($s = $suppliers->fetch_assoc()): ?>
                        <option value="<?= $s['id'] ?>"><?= clean_input($s['name']) ?> (<?= clean_input($s['company']) ?>)</option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Supplier Bill #</label>
                    <input type="text" id="purSupInv" class="form-control form-control-sm" placeholder="e.g. INV-883">
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Date *</label>
                    <input type="date" id="purDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="bg-light p-3 rounded mb-3">
                <div class="d-flex justify-content-between align-items-center">
                    <span class="fw-bold fs-6">Grand Total:</span>
                    <span class="fw-bold fs-4 text-primary" id="purGrandTotal"><?= CURRENCY ?> 0.00</span>
                </div>
            </div>

            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Payment Method</label>
                    <select id="purPayMethod" class="form-select form-select-sm">
                        <option value="cash">Cash</option>
                        <option value="bank">Bank Transfer</option>
                        <option value="jazzcash">JazzCash</option>
                        <option value="easypaisa">Easypaisa</option>
                    </select>
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Paid From Account</label>
                    <select id="purAccountId" class="form-select form-select-sm">
                        <?php while ($a = $accounts->fetch_assoc()): ?>
                            <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold">Paid Amount (<?= CURRENCY ?>)</label>
                <div class="input-group">
                    <input type="number" step="0.5" min="0" id="purPaidAmount" class="form-control fw-bold text-success" value="0">
                    <button type="button" class="btn btn-outline-secondary" onclick="setFullPurchasePaid()">Full</button>
                </div>
                <small class="text-muted">Balance Payable: <strong id="purDueAmount" class="text-danger"><?= CURRENCY ?> 0.00</strong></small>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold">Notes</label>
                <input type="text" id="purNotes" class="form-control form-control-sm" placeholder="Optional notes">
            </div>

            <button type="button" class="btn btn-primary w-100 py-2 fw-bold fs-6" id="btnSavePurchase">
                <i class="bi bi-check-circle me-1"></i> Save Purchase & Update Stock
            </button>
        </div>
    </div>
</div>

<!-- Camera Scanner Modal -->
<div class="modal fade" id="modalPurScanner" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-camera-fill text-warning me-1"></i> Scan Product Barcode</h6>
                <button type="button" class="btn-close btn-close-white" onclick="stopPurScanner()"></button>
            </div>
            <div class="modal-body text-center p-3">
                <div id="purBarcodeReader" style="width:100%; min-height:260px; background:#000; border-radius:8px;"></div>
                <div id="purScanStatus" class="small text-muted mt-2">Point camera at product barcode...</div>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/html5-qrcode.min.js"></script>
<script>
let purCart = [];
const allUnits = <?= json_encode($all_units) ?>;
let purSearchList = [];
let purTimeout = null;
let purQr = null;

function getUnitMeta(unitId) {
    return allUnits.find(u => parseInt(u.id) === parseInt(unitId)) || { allow_decimal: 1, step_value: 0.5 };
}

$('#purSearch').on('input', function() {
    clearTimeout(purTimeout);
    const term = $(this).val().trim();
    if (!term) { $('#purSearchResults').addClass('d-none').html(''); return; }
    purTimeout = setTimeout(() => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term), function(res) {
            if (res.success && res.data.length > 0) {
                purSearchList = res.data;
                let h = '';
                res.data.forEach((p, idx) => {
                    h += `<div class="search-result-item" onclick="addPurItem(purSearchList[${idx}])">
                            <div>
                                <div class="fw-bold">${p.name}</div>
                                <small class="text-muted font-monospace">${p.code} | Stock: ${parseFloat(p.stock_qty || 0)} ${p.unit_name}</small>
                            </div>
                            <span class="badge bg-secondary">${APP_CURRENCY} ${parseFloat(p.cost_price).toFixed(2)}</span>
                          </div>`;
                });
                $('#purSearchResults').html(h).removeClass('d-none');
            } else {
                purSearchList = [];
                $('#purSearchResults').html('<div class="p-3 text-muted text-center">No matching products found</div>').removeClass('d-none');
            }
        });
    }, 200);
});

$('#purSearch').on('keydown', function(e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        if (purSearchList.length > 0) addPurItem(purSearchList[0]);
    }
});

$('#btnClearPurSearch').click(function() {
    $('#purSearch').val('').focus();
    $('#purSearchResults').addClass('d-none').html('');
});

$(document).on('click', function(e) {
    if (!$(e.target).closest('#purSearch, #purSearchResults').length) {
        $('#purSearchResults').addClass('d-none');
    }
});

function addPurItem(p) {
    let idx = purCart.findIndex(i => i.product_id === parseInt(p.id) && parseInt(i.unit_id) === parseInt(p.unit_id));
    if (idx !== -1) {
        purCart[idx].qty += 1;
    } else {
        purCart.push({
            product_id: parseInt(p.id),
            name: p.name,
            code: p.code,
            base_unit_id: parseInt(p.unit_id),
            base_unit_name: p.unit_name,
            unit_id: parseInt(p.unit_id),
            conversion_factor: 1,
            base_cost: parseFloat(p.cost_price) || 0,
            cost: parseFloat(p.cost_price) || 0,
            qty: 1,
            alt_units: p.alt_units || []
        });
        idx = purCart.length - 1;
    }
    $('#purSearch').val('');
    $('#purSearchResults').addClass('d-none');
    renderPurCart(idx, 'qty');
}

function buildPurUnitOpts(item) {
    let opts = `<option value="${item.base_unit_id}" data-factor="1" ${parseInt(item.unit_id) === parseInt(item.base_unit_id) ? 'selected' : ''}>${item.base_unit_name} (Base)</option>`;
    const seen = new Set([parseInt(item.base_unit_id)]);
    if (Array.isArray(item.alt_units)) {
        item.alt_units.forEach(au => {
            const uid = parseInt(au.unit_id);
            seen.add(uid);
            opts += `<option value="${uid}" data-factor="${au.conversion_factor}" ${parseInt(item.unit_id) === uid ? 'selected' : ''}>${au.unit_name} (×${parseFloat(au.conversion_factor)})</option>`;
        });
    }
    allUnits.forEach(u => {
        const uid = parseInt(u.id);
        if (!seen.has(uid)) {
            opts += `<option value="${uid}" data-factor="1" ${parseInt(item.unit_id) === uid ? 'selected' : ''}>${u.name} (${u.code})</option>`;
        }
    });
    return opts;
}

function renderPurCart(focusIdx = null, focusField = null) {
    $('#purItemCount').text(purCart.length);
    if (purCart.length === 0) {
        $('#purCartBody').html('<tr><td colspan="6" class="text-center py-5 text-muted">Search or scan a product above to add to purchase bill</td></tr>');
        calcPurTotals();
        return;
    }

    let html = '';
    purCart.forEach((it, idx) => {
        const meta = getUnitMeta(it.unit_id);
        const step = parseFloat(meta.step_value || 1);
        const line = it.qty * it.cost;
        html += `
            <tr>
                <td>
                    <div class="fw-semibold">${it.name}</div>
                    <small class="text-muted font-monospace">${it.code}</small>
                </td>
                <td>
                    <input type="number" id="purQty_${idx}" step="${step}" min="${step}" class="form-control form-control-sm text-center fw-bold" value="${it.qty}" onchange="purCart[${idx}].qty = Math.max(0.01, parseFloat(this.value)||1); renderPurCart();" onkeydown="handlePurKey(event, ${idx}, 'qty')">
                </td>
                <td>
                    <select id="purUnit_${idx}" class="form-select form-select-sm" onchange="updatePurUnit(${idx}, this)" onkeydown="handlePurKey(event, ${idx}, 'unit')">
                        ${buildPurUnitOpts(it)}
                    </select>
                </td>
                <td>
                    <input type="number" id="purCost_${idx}" step="0.5" min="0" class="form-control form-control-sm text-end" value="${it.cost}" onchange="purCart[${idx}].cost = Math.max(0, parseFloat(this.value)||0); renderPurCart();" onkeydown="handlePurKey(event, ${idx}, 'cost')">
                </td>
                <td class="text-end fw-bold">${APP_CURRENCY} ${line.toFixed(2)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="purCart.splice(${idx}, 1); renderPurCart();"><i class="bi bi-x-circle fs-5"></i></button>
                </td>
            </tr>`;
    });
    $('#purCartBody').html(html);
    calcPurTotals();

    if (focusIdx !== null && focusField) {
        setTimeout(() => {
            const prefix = focusField === 'qty' ? '#purQty_' : (focusField === 'unit' ? '#purUnit_' : '#purCost_');
            const el = document.querySelector(prefix + focusIdx);
            if (el) { el.focus(); if (typeof el.select === 'function') el.select(); }
        }, 20);
    }
}

function handlePurKey(e, idx, field) {
    if (e.key === 'Enter') {
        e.preventDefault();
        if (field === 'qty') {
            purCart[idx].qty = Math.max(0.01, parseFloat(e.target.value) || 1);
            renderPurCart(idx, 'unit');
        } else if (field === 'unit') {
            const cEl = document.getElementById('purCost_' + idx);
            if (cEl) { cEl.focus(); cEl.select(); }
        } else if (field === 'cost') {
            purCart[idx].cost = Math.max(0, parseFloat(e.target.value) || 0);
            renderPurCart();
            $('#purSearch').focus();
        }
    }
}

function updatePurUnit(idx, sel) {
    const opt = sel.options[sel.selectedIndex];
    const factor = parseFloat(opt.getAttribute('data-factor')) || 1;
    purCart[idx].unit_id = parseInt(sel.value);
    purCart[idx].conversion_factor = factor;
    purCart[idx].cost = parseFloat((purCart[idx].base_cost * factor).toFixed(2));
    renderPurCart(idx, 'cost');
}

function calcPurTotals() {
    let sub = 0;
    purCart.forEach(i => sub += i.qty * i.cost);
    const paid = parseFloat($('#purPaidAmount').val()) || 0;
    const due = Math.max(0, sub - paid);
    $('#purGrandTotal').text(APP_CURRENCY + ' ' + sub.toFixed(2));
    $('#purDueAmount').text(APP_CURRENCY + ' ' + due.toFixed(2));
}

function setFullPurchasePaid() {
    let sub = 0;
    purCart.forEach(i => sub += i.qty * i.cost);
    $('#purPaidAmount').val(sub.toFixed(2));
    calcPurTotals();
}

$('#purPaidAmount').on('input', calcPurTotals);

$('#btnSavePurchase').click(function() {
    const supId = $('#purSupplierId').val();
    if (!supId) { alert('Please select a supplier.'); return; }
    if (purCart.length === 0) { alert('Please add at least one product.'); return; }

    $(this).prop('disabled', true).text('Saving...');
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/purchases.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'create_purchase',
            supplier_id: supId,
            supplier_invoice_no: $('#purSupInv').val(),
            date: $('#purDate').val(),
            paid_amount: parseFloat($('#purPaidAmount').val()) || 0,
            payment_method: $('#purPayMethod').val(),
            account_id: $('#purAccountId').val(),
            notes: $('#purNotes').val(),
            items: purCart
        }),
        success: function(res) {
            if (res.success) {
                alert(res.message);
                window.location.href = '<?= BASE_URL ?>/modules/purchases/view.php?id=' + res.data.purchase_id;
            } else {
                alert('Error: ' + res.message);
                $('#btnSavePurchase').prop('disabled', false).html('<i class="bi bi-check-circle me-1"></i> Save Purchase & Update Stock');
            }
        }
    });
});

$('#btnPurScanner').click(function() {
    new bootstrap.Modal(document.getElementById('modalPurScanner')).show();
    if (!purQr) purQr = new Html5Qrcode('purBarcodeReader');
    purQr.start({ facingMode: 'environment' }, { fps: 12, qrbox: { width: 250, height: 150 } }, (txt) => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(txt), function(res) {
            if (res.success && res.data.length > 0) {
                addPurItem(res.data[0]);
                stopPurScanner();
            } else {
                $('#purScanStatus').text('Product not found for barcode: ' + txt);
            }
        });
    }, () => {});
});

function stopPurScanner() {
    const m = bootstrap.Modal.getInstance(document.getElementById('modalPurScanner'));
    if (purQr && purQr.isScanning) {
        purQr.stop().then(() => m && m.hide()).catch(() => m && m.hide());
    } else if (m) {
        m.hide();
    }
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
