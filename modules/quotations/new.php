<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('quotations');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_quotation') {
    $customer_id = (int)($_POST['customer_id'] ?? 1);
    $date = clean_input($_POST['date'] ?? date('Y-m-d'));
    $expiry_date = clean_input($_POST['expiry_date'] ?? date('Y-m-d', strtotime('+15 days')));
    $discount_amount = (float)($_POST['discount_amount'] ?? 0);
    $notes = clean_input($_POST['notes'] ?? '');
    $items_json = $_POST['items_json'] ?? '[]';
    $items = json_decode($items_json, true);

    if ($customer_id <= 0 || empty($items) || !is_array($items)) {
        $error = 'Customer and at least one product item are required.';
    } else {
        $conn->begin_transaction();
        try {
            $subtotal = 0.00;
            $valid_items = [];

            foreach ($items as $it) {
                $pid = (int)($it['product_id'] ?? 0);
                $uid = (int)($it['unit_id'] ?? 0);
                $qty = (float)($it['qty'] ?? 0);
                $price = (float)($it['price'] ?? 0);
                if ($pid <= 0 || $qty <= 0) continue;

                if ($uid <= 0) {
                    $p_row = $conn->query("SELECT base_unit_id FROM products WHERE id = $pid LIMIT 1")->fetch_assoc();
                    $uid = (int)($p_row['base_unit_id'] ?? 1);
                }

                $line_total = $qty * $price;
                $subtotal += $line_total;
                $valid_items[] = [
                    'product_id' => $pid,
                    'unit_id' => $uid,
                    'qty' => $qty,
                    'price' => $price,
                    'total' => $line_total
                ];
            }

            if (empty($valid_items)) {
                throw new Exception("Please add valid product quantities.");
            }

            $grand_total = max(0, $subtotal - $discount_amount);
            $quo_no = generate_reference_no($conn, 'quotations', 'QUO', 'quotation_no');

            $stmt_q = $conn->prepare("INSERT INTO quotations (quotation_no, customer_id, date, expiry_date, subtotal, discount_amount, grand_total, status, notes)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?)");
            $stmt_q->bind_param("sissddds", $quo_no, $customer_id, $date, $expiry_date, $subtotal, $discount_amount, $grand_total, $notes);
            $stmt_q->execute();
            $quo_id = $conn->insert_id;

            $stmt_qi = $conn->prepare("INSERT INTO quotation_items (quotation_id, product_id, unit_id, quantity, unit_price, total) VALUES (?, ?, ?, ?, ?, ?)");
            foreach ($valid_items as $vi) {
                $stmt_qi->bind_param("iiiddd", $quo_id, $vi['product_id'], $vi['unit_id'], $vi['qty'], $vi['price'], $vi['total']);
                $stmt_qi->execute();
            }

            $conn->commit();
            log_audit($conn, 'CREATE_QUOTATION', $quo_no, "Created quotation $quo_no (" . CURRENCY . " $grand_total)");
            set_flash('success', "Quotation $quo_no created successfully.");
            header("Location: " . BASE_URL . "/modules/quotations/view.php?id=$quo_id");
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            $error = $e->getMessage();
        }
    }
}

$customers = $conn->query("SELECT id, name, phone, customer_type FROM customers WHERE status = 'active' ORDER BY (id = 1 OR name LIKE '%Walk%') DESC, name ASC");
$units_res = $conn->query("SELECT id, name, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$all_units = [];
if ($units_res) {
    while ($ur = $units_res->fetch_assoc()) $all_units[] = $ur;
}

$page_title = 'Create Quotation';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-file-earmark-plus me-1 text-primary"></i> Create Material Quotation (نرخ نامہ)</h4>
        <small class="text-muted">Search or scan items, select product units & price tiers — stock is not affected</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/quotations/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Quotations
    </a>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger py-2 small"><?= clean_input($error) ?></div>
<?php endif; ?>

<form method="POST" action="" id="quoForm">
    <input type="hidden" name="action" value="create_quotation">
    <input type="hidden" name="items_json" id="quoItemsJson">

    <div class="row g-3">
        <!-- Left Column: Product Search & Quotation Lines -->
        <div class="col-lg-8 d-flex flex-column">
            <div class="card card-custom p-3 mb-3 position-relative">
                <div class="input-group">
                    <span class="input-group-text bg-primary text-white"><i class="bi bi-upc-scan fs-5"></i></span>
                    <input type="text" id="quoSearch" class="form-control form-control-lg" placeholder="Scan barcode or search product (name, code, category, brand)..." autofocus autocomplete="off">
                    <button class="btn btn-outline-secondary" type="button" onclick="$('#quoSearch').val('').focus(); $('#quoSearchResults').addClass('d-none');"><i class="bi bi-x-lg"></i></button>
                    <button class="btn btn-outline-primary px-3" type="button" id="btnQuoScanner" title="Scan Barcode"><i class="bi bi-camera-fill fs-5"></i></button>
                </div>
                <div id="quoSearchResults" class="search-results-floating d-none"></div>
            </div>

            <div class="card card-custom flex-grow-1">
                <div class="card-header d-flex justify-content-between align-items-center py-2 px-3">
                    <span class="fw-bold"><i class="bi bi-list-ul me-1 text-primary"></i> Estimated Items (<span id="quoItemCount">0</span>)</span>
                    <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="quoCart=[]; renderQuoCart();"><i class="bi bi-trash me-1"></i> Clear</button>
                </div>
                <div class="table-responsive" style="min-height: 320px;">
                    <table class="table table-hover align-middle mb-0 no-datatable">
                        <thead class="table-light">
                            <tr>
                                <th>Product</th>
                                <th style="width: 110px;" class="text-center">Qty</th>
                                <th style="width: 140px;">Unit</th>
                                <th style="width: 130px;" class="text-end">Unit Price (<?= CURRENCY ?>)</th>
                                <th style="width: 120px;" class="text-end">Total</th>
                                <th style="width: 40px;"></th>
                            </tr>
                        </thead>
                        <tbody id="quoBody">
                            <tr><td colspan="6" class="text-center py-5 text-muted">Search or scan a product above to add to quotation</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Right Column: Customer, Dates, Tier & Totals -->
        <div class="col-lg-4">
            <div class="card card-custom p-3">
                <h6 class="fw-bold border-bottom pb-2 mb-3"><i class="bi bi-person-badge me-1 text-primary"></i> Customer & Estimate Details</h6>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold mb-0">Customer / Contractor *</label>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold" data-bs-toggle="modal" data-bs-target="#modalQuoQuickCustomer">
                            <i class="bi bi-person-plus-fill me-1"></i>New Customer
                        </button>
                    </div>
                    <select name="customer_id" id="quoCustomerId" class="form-select" required>
                        <?php while ($c = $customers->fetch_assoc()):
                            $is_walkin = ($c['id'] == 1 || stripos($c['name'], 'walk') !== false);
                        ?>
                            <option value="<?= $c['id'] ?>" data-tier="<?= clean_input($c['customer_type']) ?>" <?= $is_walkin ? 'selected' : '' ?>>
                                <?= clean_input($c['name']) ?> (<?= clean_input($c['phone']) ?>)
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Quotation Date *</label>
                        <input type="date" name="date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Valid Until</label>
                        <input type="date" name="expiry_date" class="form-control form-control-sm" value="<?= date('Y-m-d', strtotime('+15 days')) ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">Price Tier</label>
                    <select id="quoPriceTier" class="form-select form-select-sm" onchange="repriceQuoCart()">
                        <option value="retail">Retail Rate</option>
                        <option value="wholesale">Wholesale Rate</option>
                        <option value="contractor">Contractor Rate</option>
                    </select>
                </div>

                <div class="bg-light p-3 rounded mb-3">
                    <div class="d-flex justify-content-between mb-1">
                        <span>Subtotal:</span>
                        <strong id="quoSubtotal"><?= CURRENCY ?> 0.00</strong>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span>Discount (<?= CURRENCY ?>):</span>
                        <input type="number" step="0.5" min="0" name="discount_amount" id="quoDiscount" class="form-control form-control-sm text-end" style="width: 105px;" value="0" oninput="calcQuoTotals()">
                    </div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold fs-6">Estimated Total:</span>
                        <strong class="fs-4 text-primary" id="quoGrandTotal"><?= CURRENCY ?> 0.00</strong>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">Terms / Delivery Notes</label>
                    <textarea name="notes" class="form-control form-control-sm" rows="2" placeholder="e.g. Rates valid for 15 days. Cartage excluded."></textarea>
                </div>

                <button type="submit" class="btn btn-primary w-100 py-2 fw-bold fs-6">
                    <i class="bi bi-check-circle me-1"></i> Save & Generate Quotation
                </button>
            </div>
        </div>
    </div>
</form>

<!-- Quick Add Customer Modal -->
<div class="modal fade" id="modalQuoQuickCustomer" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold"><i class="bi bi-person-plus-fill me-1 text-primary"></i> Add New Customer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Customer Name *</label>
                    <input type="text" id="quoNewCustName" class="form-control" placeholder="e.g. Al-Noor Builders">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Phone</label>
                        <input type="text" id="quoNewCustPhone" class="form-control">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Type</label>
                        <select id="quoNewCustType" class="form-select">
                            <option value="retail">Retail</option>
                            <option value="wholesale">Wholesale</option>
                            <option value="contractor">Contractor</option>
                        </select>
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">Address</label>
                    <input type="text" id="quoNewCustAddr" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm px-4" id="btnQuoSaveCustomer">Save & Select</button>
            </div>
        </div>
    </div>
</div>

<!-- Camera Scanner Modal -->
<div class="modal fade" id="modalQuoScanner" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-camera-fill text-warning me-1"></i> Scan Product Barcode</h6>
                <button type="button" class="btn-close btn-close-white" onclick="stopQuoScanner()"></button>
            </div>
            <div class="modal-body text-center p-3">
                <div id="quoBarcodeReader" style="width:100%; min-height:260px; background:#000; border-radius:8px;"></div>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/html5-qrcode.min.js"></script>
<script>
let quoCart = [];
const allUnits = <?= json_encode($all_units) ?>;
let quoSearchList = [];
let quoTmo = null;
let quoQr = null;

function getQuoUnitStep(uid) {
    const u = allUnits.find(x => parseInt(x.id) === parseInt(uid));
    return u ? parseFloat(u.step_value || (parseInt(u.allow_decimal) === 1 ? 0.1 : 1)) : 1;
}

function resolveQuoPrice(it, tier) {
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

function repriceQuoCart() {
    const tier = $('#quoPriceTier').val();
    quoCart.forEach(it => it.price = resolveQuoPrice(it, tier));
    renderQuoCart();
}

$('#quoCustomerId').on('change', function() {
    const t = $(this).find('option:selected').data('tier');
    if (t) {
        $('#quoPriceTier').val(t);
        repriceQuoCart();
    }
});

$('#quoSearch').on('input', function() {
    clearTimeout(quoTmo);
    const term = $(this).val().trim();
    if (!term) { $('#quoSearchResults').addClass('d-none'); return; }
    quoTmo = setTimeout(() => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term), function(res) {
            if (res.success && res.data.length > 0) {
                quoSearchList = res.data;
                let h = '';
                res.data.forEach((p, idx) => {
                    h += `<div class="search-result-item" onclick="addQuoItem(quoSearchList[${idx}])">
                            <div><strong>${p.name}</strong><br><small class="text-muted font-monospace">${p.code} | Stock: ${parseFloat(p.stock_qty || 0)} ${p.unit_name}</small></div>
                            <span class="badge bg-primary">${APP_CURRENCY} ${parseFloat(p.retail_price).toFixed(2)}</span>
                          </div>`;
                });
                $('#quoSearchResults').html(h).removeClass('d-none');
            } else {
                quoSearchList = [];
                $('#quoSearchResults').html('<div class="p-3 text-muted text-center">No matching products found</div>').removeClass('d-none');
            }
        });
    }, 200);
});

$('#quoSearch').on('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); if (quoSearchList.length > 0) addQuoItem(quoSearchList[0]); }
});

$(document).on('click', function(e) {
    if (!$(e.target).closest('#quoSearch, #quoSearchResults').length) $('#quoSearchResults').addClass('d-none');
});

function addQuoItem(p) {
    const tier = $('#quoPriceTier').val();
    let idx = quoCart.findIndex(i => i.product_id === parseInt(p.id) && parseInt(i.unit_id) === parseInt(p.unit_id));
    if (idx !== -1) {
        quoCart[idx].qty += 1;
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
        it.price = resolveQuoPrice(it, tier);
        quoCart.push(it);
        idx = quoCart.length - 1;
    }
    $('#quoSearch').val('');
    $('#quoSearchResults').addClass('d-none');
    renderQuoCart(idx, 'qty');
}

function buildQuoUnitOpts(it) {
    let opts = `<option value="${it.base_unit_id}" data-factor="1" ${parseInt(it.unit_id) === parseInt(it.base_unit_id) ? 'selected' : ''}>${it.base_unit_name}</option>`;
    if (Array.isArray(it.alt_units)) {
        it.alt_units.forEach(au => {
            const uid = parseInt(au.unit_id);
            opts += `<option value="${uid}" data-factor="${au.conversion_factor}" ${parseInt(it.unit_id) === uid ? 'selected' : ''}>${au.unit_name} (×${parseFloat(au.conversion_factor)})</option>`;
        });
    }
    return opts;
}

function renderQuoCart(focusIdx = null, focusField = null) {
    $('#quoItemCount').text(quoCart.length);
    if (quoCart.length === 0) {
        $('#quoBody').html('<tr><td colspan="6" class="text-center py-5 text-muted">Search or scan a product above to add to quotation</td></tr>');
        calcQuoTotals();
        return;
    }
    let h = '';
    quoCart.forEach((it, idx) => {
        const step = getQuoUnitStep(it.unit_id);
        const line = it.qty * it.price;
        h += `<tr>
            <td><strong>${it.name}</strong><br><small class="text-muted font-monospace">${it.code}</small></td>
            <td><input type="number" id="quoQty_${idx}" step="${step}" min="${step}" class="form-control form-control-sm text-center fw-bold" value="${it.qty}" onchange="quoCart[${idx}].qty=Math.max(0.01,parseFloat(this.value)||1);renderQuoCart();" onkeydown="handleQuoKey(event,${idx},'qty')"></td>
            <td><select id="quoUnit_${idx}" class="form-select form-select-sm" onchange="updateQuoUnit(${idx},this)" onkeydown="handleQuoKey(event,${idx},'unit')">${buildQuoUnitOpts(it)}</select></td>
            <td><input type="number" id="quoPrice_${idx}" step="0.5" min="0" class="form-control form-control-sm text-end" value="${it.price}" onchange="quoCart[${idx}].price=Math.max(0,parseFloat(this.value)||0);renderQuoCart();" onkeydown="handleQuoKey(event,${idx},'price')"></td>
            <td class="text-end fw-bold">${APP_CURRENCY} ${line.toFixed(2)}</td>
            <td><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="quoCart.splice(${idx},1);renderQuoCart();"><i class="bi bi-trash"></i></button></td>
        </tr>`;
    });
    $('#quoBody').html(h);
    calcQuoTotals();

    if (focusIdx !== null && focusField) {
        setTimeout(() => {
            const p = focusField === 'qty' ? '#quoQty_' : (focusField === 'unit' ? '#quoUnit_' : '#quoPrice_');
            const el = document.querySelector(p + focusIdx);
            if (el) { el.focus(); if (typeof el.select === 'function') el.select(); }
        }, 20);
    }
}

function handleQuoKey(e, idx, field) {
    if (e.key === 'Enter') {
        e.preventDefault();
        if (field === 'qty') {
            quoCart[idx].qty = Math.max(0.01, parseFloat(e.target.value) || 1);
            renderQuoCart(idx, 'unit');
        } else if (field === 'unit') {
            const el = document.getElementById('quoPrice_' + idx);
            if (el) { el.focus(); el.select(); }
        } else if (field === 'price') {
            quoCart[idx].price = Math.max(0, parseFloat(e.target.value) || 0);
            renderQuoCart();
            $('#quoSearch').focus();
        }
    }
}

function updateQuoUnit(idx, sel) {
    const opt = sel.options[sel.selectedIndex];
    quoCart[idx].unit_id = parseInt(sel.value);
    quoCart[idx].conversion_factor = parseFloat(opt.getAttribute('data-factor')) || 1;
    quoCart[idx].price = resolveQuoPrice(quoCart[idx], $('#quoPriceTier').val());
    renderQuoCart(idx, 'price');
}

function calcQuoTotals() {
    let sub = 0;
    quoCart.forEach(i => sub += i.qty * i.price);
    const disc = parseFloat($('#quoDiscount').val()) || 0;
    const grand = Math.max(0, sub - disc);
    $('#quoSubtotal').text(APP_CURRENCY + ' ' + sub.toFixed(2));
    $('#quoGrandTotal').text(APP_CURRENCY + ' ' + grand.toFixed(2));
}

$('#quoForm').on('submit', function(e) {
    if (quoCart.length === 0) {
        e.preventDefault();
        alert('Please add at least one product item to the quotation.');
        return;
    }
    $('#quoItemsJson').val(JSON.stringify(quoCart));
});

$('#btnQuoSaveCustomer').click(function() {
    const name = $('#quoNewCustName').val().trim();
    if (!name) { alert('Customer name is required.'); return; }
    $.post('<?= BASE_URL ?>/ajax/customers.php', {
        action: 'quick_add',
        name: name,
        phone: $('#quoNewCustPhone').val().trim(),
        customer_type: $('#quoNewCustType').val(),
        address: $('#quoNewCustAddr').val().trim()
    }, function(res) {
        if (res.success) {
            const c = res.data;
            const $opt = $(`<option value="${c.id}" data-tier="${c.customer_type}"></option>`).text(c.name + ' (' + (c.phone || '') + ')');
            $('#quoCustomerId').append($opt).val(c.id).trigger('change');
            bootstrap.Modal.getInstance(document.getElementById('modalQuoQuickCustomer')).hide();
            $('#quoNewCustName, #quoNewCustPhone, #quoNewCustAddr').val('');
        } else {
            alert('Error: ' + res.message);
        }
    }, 'json');
});

$('#btnQuoScanner').click(function() {
    new bootstrap.Modal(document.getElementById('modalQuoScanner')).show();
    if (!quoQr) quoQr = new Html5Qrcode('quoBarcodeReader');
    quoQr.start({ facingMode: 'environment' }, { fps: 12, qrbox: { width: 250, height: 150 } }, (txt) => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(txt), function(res) {
            if (res.success && res.data.length > 0) { addQuoItem(res.data[0]); stopQuoScanner(); }
        });
    }, () => {});
});
function stopQuoScanner() {
    const m = bootstrap.Modal.getInstance(document.getElementById('modalQuoScanner'));
    if (quoQr && quoQr.isScanning) quoQr.stop().then(() => m && m.hide()).catch(() => m && m.hide());
    else if (m) m.hide();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
