<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('laybys') && !has_permission('sales')) {
    require_permission('laybys');
}

$customers = $conn->query("SELECT id, name, phone FROM customers WHERE status = 'active' ORDER BY name ASC");
$accounts = $conn->query("SELECT id, name FROM financial_accounts ORDER BY id ASC");
$units_res = $conn->query("SELECT id, name, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$all_units = [];
while ($ur = $units_res->fetch_assoc()) $all_units[] = $ur;

$page_title = 'New Lay-by Booking';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-calendar2-plus me-1 text-primary"></i> New Lay-by / Booking Plan</h4>
        <small class="text-muted">Items remain in inventory (not deducted) until customer pays 100% of installments</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/laybys/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Lay-bys
    </a>
</div>

<div class="row g-3">
    <div class="col-lg-8 d-flex flex-column">
        <div class="card card-custom p-3 mb-3 position-relative">
            <div class="input-group">
                <span class="input-group-text bg-primary text-white"><i class="bi bi-upc-scan fs-5"></i></span>
                <input type="text" id="lbSearch" class="form-control form-control-lg" placeholder="Scan barcode or search product to reserve on Lay-by..." autofocus autocomplete="off">
                <button class="btn btn-outline-secondary" type="button" onclick="$('#lbSearch').val('').focus(); $('#lbSearchResults').addClass('d-none');"><i class="bi bi-x-lg"></i></button>
                <button class="btn btn-outline-primary px-3" type="button" id="btnLbScanner" title="Scan Barcode"><i class="bi bi-camera-fill fs-5"></i></button>
            </div>
            <div id="lbSearchResults" class="search-results-floating d-none"></div>
        </div>

        <div class="card card-custom flex-grow-1">
            <div class="card-header d-flex justify-content-between align-items-center py-2 px-3">
                <span class="fw-bold"><i class="bi bi-box-seam me-1 text-primary"></i> Reserved Items (<span id="lbItemCount">0</span>)</span>
                <span class="badge bg-info-subtle text-info-emphasis border">Stock stays in warehouse until balance = 0</span>
            </div>
            <div class="table-responsive" style="min-height: 300px;">
                <table class="table table-hover align-middle mb-0 no-datatable">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th style="width: 110px;" class="text-center">Qty</th>
                            <th style="width: 140px;">Unit</th>
                            <th style="width: 130px;" class="text-end">Price (<?= CURRENCY ?>)</th>
                            <th style="width: 120px;" class="text-end">Total</th>
                            <th style="width: 40px;"></th>
                        </tr>
                    </thead>
                    <tbody id="lbBody">
                        <tr><td colspan="6" class="text-center py-5 text-muted">Search or scan a product above to add to Lay-by booking</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card card-custom p-3">
            <h6 class="fw-bold border-bottom pb-2 mb-3"><i class="bi bi-person-check me-1 text-primary"></i> Customer & Installment Plan</h6>
            <div class="mb-3">
                <label class="form-label small fw-bold">Customer *</label>
                <select id="lbCustomerId" class="form-select">
                    <?php while ($c = $customers->fetch_assoc()): ?>
                        <option value="<?= $c['id'] ?>"><?= clean_input($c['name']) ?> (<?= clean_input($c['phone']) ?>)</option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Start Date</label>
                    <input type="date" id="lbStartDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Due / Target Date</label>
                    <input type="date" id="lbDueDate" class="form-control form-control-sm" value="<?= date('Y-m-d', strtotime('+90 days')) ?>">
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Price Tier</label>
                    <select id="lbPriceTier" class="form-select form-select-sm" onchange="repriceLbCart()">
                        <option value="retail">Retail</option>
                        <option value="wholesale">Wholesale</option>
                        <option value="contractor">Contractor</option>
                    </select>
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Installment Plan</label>
                    <select id="lbPlan" class="form-select form-select-sm">
                        <option value="monthly">Monthly</option>
                        <option value="biweekly">Bi-Weekly</option>
                        <option value="weekly">Weekly</option>
                        <option value="custom">Custom / Flexible</option>
                    </select>
                </div>
            </div>

            <div class="bg-light p-3 rounded mb-3">
                <div class="d-flex justify-content-between mb-1"><span>Subtotal:</span><strong id="lbSubtotal"><?= CURRENCY ?> 0.00</strong></div>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span>Discount:</span>
                    <input type="number" step="0.5" min="0" id="lbDiscount" class="form-control form-control-sm text-end" style="width: 100px;" value="0" oninput="calcLbTotals()">
                </div>
                <hr class="my-2">
                <div class="d-flex justify-content-between align-items-center">
                    <span class="fw-bold">Booking Total:</span>
                    <strong class="fs-5 text-primary" id="lbGrandTotal"><?= CURRENCY ?> 0.00</strong>
                </div>
            </div>

            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Method</label>
                    <select id="lbPayMethod" class="form-select form-select-sm">
                        <option value="cash">Cash</option>
                        <option value="bank">Bank Transfer</option>
                        <option value="jazzcash">JazzCash</option>
                        <option value="easypaisa">Easypaisa</option>
                    </select>
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Deposit Account</label>
                    <select id="lbAccountId" class="form-select form-select-sm">
                        <?php while ($a = $accounts->fetch_assoc()): ?>
                            <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold">Initial Deposit Paid (<?= CURRENCY ?>)</label>
                <input type="number" step="0.5" min="0" id="lbDeposit" class="form-control fw-bold text-success" value="0" oninput="calcLbTotals()">
                <small class="text-muted">Remaining Balance: <strong id="lbRemaining" class="text-danger"><?= CURRENCY ?> 0.00</strong></small>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold">Notes / Terms</label>
                <input type="text" id="lbNotes" class="form-control form-control-sm" placeholder="e.g. 3 monthly installments agreed">
            </div>

            <button type="button" class="btn btn-primary w-100 py-2 fw-bold" id="btnSaveLayby">
                <i class="bi bi-calendar2-check me-1"></i> Create Lay-by Booking
            </button>
        </div>
    </div>
</div>

<!-- Camera Scanner Modal -->
<div class="modal fade" id="modalLbScanner" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-camera-fill text-warning me-1"></i> Scan Product Barcode</h6>
                <button type="button" class="btn-close btn-close-white" onclick="stopLbScanner()"></button>
            </div>
            <div class="modal-body text-center p-3">
                <div id="lbBarcodeReader" style="width:100%; min-height:260px; background:#000; border-radius:8px;"></div>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/html5-qrcode.min.js"></script>
<script>
let lbCart = [];
const allUnits = <?= json_encode($all_units) ?>;
let lbSearchList = [];
let lbTmo = null;
let lbQr = null;

function getLbUnitStep(uid) {
    const u = allUnits.find(x => parseInt(x.id) === parseInt(uid));
    return u ? parseFloat(u.step_value || (parseInt(u.allow_decimal) === 1 ? 0.1 : 1)) : 1;
}

function resolveLbPrice(it, tier) {
    let base = parseFloat(it.base_retail || 0);
    if (tier === 'wholesale') base = parseFloat(it.base_wholesale || it.base_retail || 0);
    if (tier === 'contractor') base = parseFloat(it.base_contractor || it.base_retail || 0);
    if (parseInt(it.unit_id) === parseInt(it.base_unit_id)) return base;
    const au = (it.alt_units || []).find(u => parseInt(u.unit_id) === parseInt(it.unit_id));
    if (au) {
        const f = parseFloat(au.conversion_factor) || 1;
        if (tier === 'wholesale' && au.wholesale_price !== null && au.wholesale_price !== undefined) return parseFloat(au.wholesale_price);
        if (tier === 'contractor' && au.contractor_price !== null && au.contractor_price !== undefined) return parseFloat(au.contractor_price);
        if (tier === 'retail' && au.unit_price !== null && au.unit_price !== undefined) return parseFloat(au.unit_price);
        return parseFloat((base * f).toFixed(2));
    }
    return base;
}

function repriceLbCart() {
    const tier = $('#lbPriceTier').val();
    lbCart.forEach(it => it.price = resolveLbPrice(it, tier));
    renderLbCart();
}

$('#lbSearch').on('input', function() {
    clearTimeout(lbTmo);
    const term = $(this).val().trim();
    if (!term) { $('#lbSearchResults').addClass('d-none'); return; }
    lbTmo = setTimeout(() => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term), function(res) {
            if (res.success && res.data.length > 0) {
                lbSearchList = res.data;
                let h = '';
                res.data.forEach((p, idx) => {
                    h += `<div class="search-result-item" onclick="addLbItem(lbSearchList[${idx}])">
                            <div><strong>${p.name}</strong><br><small class="text-muted">${p.code} | Stock: ${parseFloat(p.stock_qty || 0)} ${p.unit_name}</small></div>
                            <span class="badge bg-primary">${APP_CURRENCY} ${parseFloat(p.retail_price).toFixed(2)}</span>
                          </div>`;
                });
                $('#lbSearchResults').html(h).removeClass('d-none');
            }
        });
    }, 200);
});

$('#lbSearch').on('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); if (lbSearchList.length > 0) addLbItem(lbSearchList[0]); }
});

function addLbItem(p) {
    const tier = $('#lbPriceTier').val();
    let idx = lbCart.findIndex(i => i.product_id === parseInt(p.id) && parseInt(i.unit_id) === parseInt(p.unit_id));
    if (idx !== -1) {
        lbCart[idx].qty += 1;
    } else {
        const it = {
            product_id: parseInt(p.id),
            name: p.name,
            code: p.code,
            base_unit_id: parseInt(p.unit_id),
            base_unit_name: p.unit_name,
            unit_id: parseInt(p.unit_id),
            conversion_factor: 1,
            base_retail: parseFloat(p.retail_price) || 0,
            base_wholesale: parseFloat(p.wholesale_price || p.retail_price) || 0,
            base_contractor: parseFloat(p.contractor_price || p.retail_price) || 0,
            price: parseFloat(p.retail_price) || 0,
            qty: 1,
            alt_units: p.alt_units || []
        };
        it.price = resolveLbPrice(it, tier);
        lbCart.push(it);
        idx = lbCart.length - 1;
    }
    $('#lbSearch').val('');
    $('#lbSearchResults').addClass('d-none');
    renderLbCart(idx, 'qty');
}

function buildLbUnitOpts(it) {
    let opts = `<option value="${it.base_unit_id}" data-factor="1" ${parseInt(it.unit_id) === parseInt(it.base_unit_id) ? 'selected' : ''}>${it.base_unit_name}</option>`;
    if (Array.isArray(it.alt_units)) {
        it.alt_units.forEach(au => {
            const uid = parseInt(au.unit_id);
            opts += `<option value="${uid}" data-factor="${au.conversion_factor}" ${parseInt(it.unit_id) === uid ? 'selected' : ''}>${au.unit_name} (×${parseFloat(au.conversion_factor)})</option>`;
        });
    }
    return opts;
}

function renderLbCart(focusIdx = null, focusField = null) {
    $('#lbItemCount').text(lbCart.length);
    if (lbCart.length === 0) {
        $('#lbBody').html('<tr><td colspan="6" class="text-center py-5 text-muted">Search or scan a product above to add to Lay-by booking</td></tr>');
        calcLbTotals();
        return;
    }
    let h = '';
    lbCart.forEach((it, idx) => {
        const step = getLbUnitStep(it.unit_id);
        const line = it.qty * it.price;
        h += `<tr>
            <td><strong>${it.name}</strong><br><small class="text-muted font-monospace">${it.code}</small></td>
            <td><input type="number" id="lbQty_${idx}" step="${step}" min="${step}" class="form-control form-control-sm text-center fw-bold" value="${it.qty}" onchange="lbCart[${idx}].qty=Math.max(0.01,parseFloat(this.value)||1);renderLbCart();" onkeydown="handleLbKey(event,${idx},'qty')"></td>
            <td><select id="lbUnit_${idx}" class="form-select form-select-sm" onchange="updateLbUnit(${idx},this)" onkeydown="handleLbKey(event,${idx},'unit')">${buildLbUnitOpts(it)}</select></td>
            <td><input type="number" id="lbPrice_${idx}" step="0.5" min="0" class="form-control form-control-sm text-end" value="${it.price}" onchange="lbCart[${idx}].price=Math.max(0,parseFloat(this.value)||0);renderLbCart();" onkeydown="handleLbKey(event,${idx},'price')"></td>
            <td class="text-end fw-bold">${APP_CURRENCY} ${line.toFixed(2)}</td>
            <td><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="lbCart.splice(${idx},1);renderLbCart();"><i class="bi bi-trash"></i></button></td>
        </tr>`;
    });
    $('#lbBody').html(h);
    calcLbTotals();

    if (focusIdx !== null && focusField) {
        setTimeout(() => {
            const p = focusField === 'qty' ? '#lbQty_' : (focusField === 'unit' ? '#lbUnit_' : '#lbPrice_');
            const el = document.querySelector(p + focusIdx);
            if (el) { el.focus(); if (typeof el.select === 'function') el.select(); }
        }, 20);
    }
}

function handleLbKey(e, idx, field) {
    if (e.key === 'Enter') {
        e.preventDefault();
        if (field === 'qty') {
            lbCart[idx].qty = Math.max(0.01, parseFloat(e.target.value) || 1);
            renderLbCart(idx, 'unit');
        } else if (field === 'unit') {
            const el = document.getElementById('lbPrice_' + idx);
            if (el) { el.focus(); el.select(); }
        } else if (field === 'price') {
            lbCart[idx].price = Math.max(0, parseFloat(e.target.value) || 0);
            renderLbCart();
            $('#lbSearch').focus();
        }
    }
}

function updateLbUnit(idx, sel) {
    const opt = sel.options[sel.selectedIndex];
    lbCart[idx].unit_id = parseInt(sel.value);
    lbCart[idx].conversion_factor = parseFloat(opt.getAttribute('data-factor')) || 1;
    lbCart[idx].price = resolveLbPrice(lbCart[idx], $('#lbPriceTier').val());
    renderLbCart(idx, 'price');
}

function calcLbTotals() {
    let sub = 0;
    lbCart.forEach(i => sub += i.qty * i.price);
    const disc = parseFloat($('#lbDiscount').val()) || 0;
    const grand = Math.max(0, sub - disc);
    const dep = parseFloat($('#lbDeposit').val()) || 0;
    const rem = Math.max(0, grand - dep);
    $('#lbSubtotal').text(APP_CURRENCY + ' ' + sub.toFixed(2));
    $('#lbGrandTotal').text(APP_CURRENCY + ' ' + grand.toFixed(2));
    $('#lbRemaining').text(APP_CURRENCY + ' ' + rem.toFixed(2));
}

$('#btnSaveLayby').click(function() {
    if (lbCart.length === 0) { alert('Add at least one item.'); return; }
    $(this).prop('disabled', true).text('Creating...');
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/laybys.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'create_layby',
            customer_id: $('#lbCustomerId').val(),
            start_date: $('#lbStartDate').val(),
            due_date: $('#lbDueDate').val(),
            installment_plan: $('#lbPlan').val(),
            discount_amount: parseFloat($('#lbDiscount').val()) || 0,
            deposit_amount: parseFloat($('#lbDeposit').val()) || 0,
            payment_method: $('#lbPayMethod').val(),
            account_id: $('#lbAccountId').val(),
            notes: $('#lbNotes').val(),
            items: lbCart
        }),
        success: function(res) {
            if (res.success) {
                alert(res.message);
                window.location.href = '<?= BASE_URL ?>/modules/laybys/view.php?id=' + res.data.layby_id;
            } else {
                alert('Error: ' + res.message);
                $('#btnSaveLayby').prop('disabled', false).html('<i class="bi bi-calendar2-check me-1"></i> Create Lay-by Booking');
            }
        }
    });
});

$('#btnLbScanner').click(function() {
    new bootstrap.Modal(document.getElementById('modalLbScanner')).show();
    if (!lbQr) lbQr = new Html5Qrcode('lbBarcodeReader');
    lbQr.start({ facingMode: 'environment' }, { fps: 12, qrbox: { width: 250, height: 150 } }, (txt) => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(txt), function(res) {
            if (res.success && res.data.length > 0) { addLbItem(res.data[0]); stopLbScanner(); }
        });
    }, () => {});
});
function stopLbScanner() {
    const m = bootstrap.Modal.getInstance(document.getElementById('modalLbScanner'));
    if (lbQr && lbQr.isScanning) lbQr.stop().then(() => m && m.hide()).catch(() => m && m.hide());
    else if (m) m.hide();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
