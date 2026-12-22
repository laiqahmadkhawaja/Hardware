<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('purchases');
if (!can_edit_records()) {
    header("HTTP/1.1 403 Forbidden");
    die("<h3>403 Access Denied: You do not have permission to edit purchases.</h3>");
}

$pur_id = (int)($_GET['id'] ?? 0);
$pur = $conn->query("SELECT * FROM purchases WHERE id = $pur_id LIMIT 1")->fetch_assoc();
if (!$pur) die("Purchase bill not found.");

$items_res = $conn->query("SELECT pi.*, p.name as product_name, p.code as product_code
                           FROM purchase_items pi
                           JOIN products p ON pi.product_id = p.id
                           WHERE pi.purchase_id = $pur_id");
$pur_items = [];
while ($r = $items_res->fetch_assoc()) {
    $pur_items[] = [
        'product_id' => (int)$r['product_id'],
        'name' => $r['product_name'],
        'code' => $r['product_code'],
        'unit_id' => (int)$r['unit_id'],
        'conversion_factor' => (float)($r['conversion_factor'] ?: 1),
        'qty' => (float)$r['quantity'],
        'cost' => (float)$r['unit_cost']
    ];
}

$suppliers = $conn->query("SELECT id, name, company FROM suppliers WHERE status = 'active' ORDER BY name ASC");
$accounts = $conn->query("SELECT id, name FROM financial_accounts ORDER BY id ASC");
$units_res = $conn->query("SELECT id, name, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$all_units = [];
while ($ur = $units_res->fetch_assoc()) $all_units[] = $ur;

$page_title = 'Edit Purchase ' . $pur['purchase_no'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-pencil-square me-1 text-primary"></i> Edit Purchase: <?= clean_input($pur['purchase_no']) ?></h4>
        <small class="text-muted">Reverses old stock/ledger/account effects and posts updated purchase</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/purchases/index.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> Back</a>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card card-custom p-3 mb-3 position-relative">
            <input type="text" id="epSearch" class="form-control" placeholder="Search product to add..." autocomplete="off">
            <div id="epSearchResults" class="search-results-floating d-none"></div>
        </div>
        <div class="card card-custom">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 no-datatable">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th style="width: 110px;">Qty</th>
                            <th style="width: 140px;">Unit</th>
                            <th style="width: 130px;">Cost (<?= CURRENCY ?>)</th>
                            <th class="text-end" style="width: 120px;">Total</th>
                            <th style="width: 40px;"></th>
                        </tr>
                    </thead>
                    <tbody id="epBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card card-custom p-3">
            <div class="mb-3">
                <label class="form-label small fw-bold">Supplier</label>
                <select id="epSupplierId" class="form-select">
                    <?php while ($s = $suppliers->fetch_assoc()): ?>
                        <option value="<?= $s['id'] ?>" <?= $pur['supplier_id'] == $s['id'] ? 'selected' : '' ?>><?= clean_input($s['name']) ?></option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Supplier Bill #</label>
                    <input type="text" id="epSupInv" class="form-control form-control-sm" value="<?= clean_input($pur['supplier_invoice_no']) ?>">
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Date</label>
                    <input type="date" id="epDate" class="form-control form-control-sm" value="<?= clean_input($pur['date']) ?>">
                </div>
            </div>
            <div class="bg-light p-3 rounded mb-3 d-flex justify-content-between">
                <span class="fw-bold">Grand Total:</span>
                <strong class="fs-5 text-primary" id="epGrandTotal"><?= CURRENCY ?> 0.00</strong>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Payment Method</label>
                    <select id="epPayMethod" class="form-select form-select-sm" data-payment-filter-target="#epAccountId" data-payment-filter-container="#epAccountWrap">
                        <?= render_payment_method_options($conn, 'cash', true) ?>
                    </select>
                </div>
                <div class="col-6" id="epAccountWrap">
                    <label class="form-label small fw-bold">Paid From Account</label>
                    <select id="epAccountId" class="form-select form-select-sm">
                        <?= render_account_options($conn, $pur['account_id'] ?? 1) ?>
                    </select>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">Paid Amount (<?= CURRENCY ?>)</label>
                <input type="number" step="0.5" min="0" id="epPaid" class="form-control fw-bold text-success" value="<?= (float)$pur['paid_amount'] ?>">
            </div>
            <button type="button" class="btn btn-primary w-100 fw-bold" id="btnUpdatePur">Save Purchase Changes</button>
        </div>
    </div>
</div>

<script>
let epCart = <?= json_encode($pur_items) ?>;
const epUnits = <?= json_encode($all_units) ?>;
let epSearchRes = [];

function renderEpCart() {
    let h = '';
    let tot = 0;
    epCart.forEach((it, idx) => {
        const uMeta = epUnits.find(u => parseInt(u.id) === parseInt(it.unit_id)) || { step_value: 0.5 };
        const step = parseFloat(uMeta.step_value || 1);
        const line = it.qty * it.cost;
        tot += line;
        let uOpts = '';
        epUnits.forEach(u => {
            uOpts += `<option value="${u.id}" ${parseInt(u.id) === parseInt(it.unit_id) ? 'selected' : ''}>${u.name} (${u.code})</option>`;
        });
        h += `<tr>
            <td><strong>${it.name}</strong><br><small class="text-muted">${it.code}</small></td>
            <td><input type="number" step="${step}" min="${step}" class="form-control form-control-sm text-center" value="${it.qty}" onchange="epCart[${idx}].qty=Math.max(0.01,parseFloat(this.value)||1);renderEpCart();"></td>
            <td><select class="form-select form-select-sm" onchange="epCart[${idx}].unit_id=parseInt(this.value);renderEpCart();">${uOpts}</select></td>
            <td><input type="number" step="0.5" min="0" class="form-control form-control-sm text-end" value="${it.cost}" onchange="epCart[${idx}].cost=Math.max(0,parseFloat(this.value)||0);renderEpCart();"></td>
            <td class="text-end fw-bold">${APP_CURRENCY} ${line.toFixed(2)}</td>
            <td><button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="epCart.splice(${idx},1);renderEpCart();"><i class="bi bi-trash"></i></button></td>
        </tr>`;
    });
    $('#epBody').html(h || '<tr><td colspan="6" class="text-center py-4 text-muted">No items</td></tr>');
    $('#epGrandTotal').text(APP_CURRENCY + ' ' + tot.toFixed(2));
}

let epTmo = null;
$('#epSearch').on('input', function() {
    clearTimeout(epTmo);
    const term = $(this).val().trim();
    if (!term) { $('#epSearchResults').addClass('d-none'); return; }
    epTmo = setTimeout(() => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term), function(res) {
            if (res.success && res.data.length > 0) {
                epSearchRes = res.data;
                let h = '';
                res.data.forEach((p, i) => {
                    h += `<div class="search-result-item" onclick="epCart.push({product_id:parseInt(${p.id}),name:${JSON.stringify(p.name)},code:${JSON.stringify(p.code)},unit_id:parseInt(${p.unit_id}),conversion_factor:1,qty:1,cost:parseFloat(${p.cost_price})||0});$('#epSearch').val('');$('#epSearchResults').addClass('d-none');renderEpCart();"><div><strong>${p.name}</strong></div><span class="badge bg-secondary">${APP_CURRENCY} ${parseFloat(p.cost_price).toFixed(2)}</span></div>`;
                });
                $('#epSearchResults').html(h).removeClass('d-none');
            }
        });
    }, 200);
});

$('#btnUpdatePur').click(function() {
    if (epCart.length === 0) { alert('Add at least one item.'); return; }
    $(this).prop('disabled', true).text('Saving...');
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/purchases.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'update_purchase',
            purchase_id: <?= $pur_id ?>,
            supplier_id: $('#epSupplierId').val(),
            supplier_invoice_no: $('#epSupInv').val(),
            date: $('#epDate').val(),
            payment_method: $('#epPayMethod').val(),
            account_id: $('#epAccountId').val(),
            paid_amount: parseFloat($('#epPaid').val()) || 0,
            items: epCart
        }),
        success: function(res) {
            if (res.success) {
                alert(res.message);
                window.location.href = '<?= BASE_URL ?>/modules/purchases/view.php?id=<?= $pur_id ?>';
            } else {
                alert('Error: ' + res.message);
                $('#btnUpdatePur').prop('disabled', false).text('Save Purchase Changes');
            }
        }
    });
});

renderEpCart();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
