<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!can_edit_records()) {
    header("HTTP/1.1 403 Forbidden");
    die("<h3>403 Access Denied: You do not have permission to edit sales invoices.</h3>");
}

$sale_id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM sales WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $sale_id);
$stmt->execute();
$sale = $stmt->get_result()->fetch_assoc();
if (!$sale) {
    die("Sale invoice not found.");
}

$items_res = $conn->query("SELECT si.*, p.name as product_name, p.code as product_code, u.name as unit_name
                           FROM sale_items si
                           JOIN products p ON si.product_id = p.id
                           JOIN units u ON si.unit_id = u.id
                           WHERE si.sale_id = $sale_id");
$sale_items = [];
while ($r = $items_res->fetch_assoc()) {
    $sale_items[] = [
        'product_id' => (int)$r['product_id'],
        'name' => $r['product_name'],
        'code' => $r['product_code'],
        'unit_id' => (int)$r['unit_id'],
        'unit_name' => $r['unit_name'],
        'conversion_factor' => (float)($r['conversion_factor'] ?: 1),
        'qty' => (float)$r['quantity'],
        'price' => (float)$r['unit_price']
    ];
}

$customers = $conn->query("SELECT id, name, phone FROM customers WHERE status = 'active' ORDER BY name ASC");
$accounts = $conn->query("SELECT id, name FROM financial_accounts ORDER BY id ASC");
$units_res = $conn->query("SELECT id, name, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$units_arr = [];
while ($u = $units_res->fetch_assoc()) $units_arr[] = $u;

$page_title = 'Edit Invoice ' . $sale['invoice_no'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-pencil-square me-1 text-primary"></i> Edit Invoice: <?= clean_input($sale['invoice_no']) ?></h4>
        <small class="text-muted">Changes will automatically adjust inventory stock, customer Khata ledger & account balance</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/sales/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Sales
    </a>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="card card-custom p-3 mb-3 position-relative">
            <label class="form-label small fw-bold">Add Another Product</label>
            <input type="text" id="editProdSearch" class="form-control" placeholder="Search product by name, code, or barcode..." autocomplete="off">
            <div id="editSearchResults" class="search-results-floating d-none"></div>
        </div>

        <div class="card card-custom">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Item</th>
                            <th style="width: 140px;">Unit</th>
                            <th style="width: 120px;">Qty</th>
                            <th style="width: 130px;">Price (<?= CURRENCY ?>)</th>
                            <th class="text-end" style="width: 120px;">Total</th>
                            <th style="width: 45px;"></th>
                        </tr>
                    </thead>
                    <tbody id="editCartBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card card-custom p-3">
            <h6 class="fw-bold border-bottom pb-2 mb-3">Invoice Summary & Payment</h6>
            <div class="mb-3">
                <label class="form-label small fw-bold">Customer</label>
                <select id="editCustomerId" class="form-select">
                    <?php while ($c = $customers->fetch_assoc()): ?>
                        <option value="<?= $c['id'] ?>" <?= $sale['customer_id'] == $c['id'] ? 'selected' : '' ?>>
                            <?= clean_input($c['name']) ?> (<?= clean_input($c['phone']) ?>)
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="bg-light p-3 rounded mb-3">
                <div class="d-flex justify-content-between mb-2">
                    <span>Subtotal:</span>
                    <strong id="editSubtotal"><?= CURRENCY ?> 0.00</strong>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span>Discount:</span>
                    <input type="number" step="0.5" min="0" id="editDiscount" class="form-control form-control-sm text-end" style="width: 110px;" value="<?= (float)$sale['discount_amount'] ?>">
                </div>
                <hr class="my-2">
                <div class="d-flex justify-content-between">
                    <span class="fw-bold">Grand Total:</span>
                    <strong class="fs-5 text-primary" id="editGrandTotal"><?= CURRENCY ?> 0.00</strong>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">Payment Method</label>
                    <select id="editPayMethod" class="form-select form-select-sm">
                        <?php foreach (['cash', 'bank', 'jazzcash', 'easypaisa'] as $pm): ?>
                            <option value="<?= $pm ?>" <?= ($sale['payment_method'] ?? 'cash') === $pm ? 'selected' : '' ?>><?= ucfirst($pm) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">Deposit Account</label>
                    <select id="editAccountId" class="form-select form-select-sm">
                        <?php while ($a = $accounts->fetch_assoc()): ?>
                            <option value="<?= $a['id'] ?>" <?= ($sale['account_id'] ?? 1) == $a['id'] ? 'selected' : '' ?>><?= clean_input($a['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">Paid Amount (<?= CURRENCY ?>)</label>
                <input type="number" step="0.5" min="0" id="editPaid" class="form-control fw-bold text-success" value="<?= (float)$sale['paid_amount'] ?>">
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">Notes</label>
                <textarea id="editNotes" class="form-control form-control-sm" rows="2"><?= clean_input($sale['notes'] ?? '') ?></textarea>
            </div>
            <button type="button" class="btn btn-primary w-100 fw-bold py-2" id="btnSaveSaleEdit">
                <i class="bi bi-save me-1"></i> Save Invoice Changes
            </button>
        </div>
    </div>
</div>

<script>
let editCart = <?= json_encode($sale_items) ?>;
const allUnits = <?= json_encode($units_arr) ?>;
let searchRes = [];

function renderEditCart() {
    let html = '';
    editCart.forEach((it, idx) => {
        const uMeta = allUnits.find(u => parseInt(u.id) === parseInt(it.unit_id)) || { step_value: 1 };
        const qStep = parseFloat(uMeta.step_value || 1);
        const line = it.qty * it.price;
        let unitOpts = '';
        allUnits.forEach(u => {
            unitOpts += `<option value="${u.id}" ${parseInt(u.id) === parseInt(it.unit_id) ? 'selected' : ''}>${u.name} (${u.code})</option>`;
        });
        html += `
            <tr>
                <td>
                    <div class="fw-semibold">${it.name}</div>
                    <small class="text-muted font-monospace">${it.code}</small>
                </td>
                <td>
                    <select class="form-select form-select-sm" onchange="editCart[${idx}].unit_id = parseInt(this.value); renderEditCart();">${unitOpts}</select>
                </td>
                <td>
                    <input type="number" step="${qStep}" min="${qStep}" class="form-control form-control-sm text-center" value="${it.qty}" onchange="editCart[${idx}].qty = Math.max(0.01, parseFloat(this.value)||1); renderEditCart();">
                </td>
                <td>
                    <input type="number" step="0.5" min="0" class="form-control form-control-sm text-end" value="${it.price}" onchange="editCart[${idx}].price = Math.max(0, parseFloat(this.value)||0); renderEditCart();">
                </td>
                <td class="text-end fw-bold">${APP_CURRENCY} ${line.toFixed(2)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="editCart.splice(${idx}, 1); renderEditCart();"><i class="bi bi-trash"></i></button>
                </td>
            </tr>`;
    });
    $('#editCartBody').html(html || '<tr><td colspan="6" class="text-center py-4 text-muted">No items</td></tr>');
    calcEditTotals();
}

function calcEditTotals() {
    let sub = 0;
    editCart.forEach(i => sub += i.qty * i.price);
    const disc = parseFloat($('#editDiscount').val()) || 0;
    const grand = Math.max(0, sub - disc);
    $('#editSubtotal').text(APP_CURRENCY + ' ' + sub.toFixed(2));
    $('#editGrandTotal').text(APP_CURRENCY + ' ' + grand.toFixed(2));
}

$('#editDiscount').on('input', calcEditTotals);

let tmo = null;
$('#editProdSearch').on('input', function() {
    clearTimeout(tmo);
    const term = $(this).val().trim();
    if (!term) { $('#editSearchResults').addClass('d-none'); return; }
    tmo = setTimeout(() => {
        $.getJSON('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term), function(res) {
            if (res.success && res.data.length > 0) {
                searchRes = res.data;
                let h = '';
                res.data.forEach((p, i) => {
                    h += `<div class="search-result-item" onclick="addEditItem(${i})"><div><strong>${p.name}</strong><br><small class="text-muted">${p.code}</small></div><span class="badge bg-primary">${APP_CURRENCY} ${parseFloat(p.retail_price).toFixed(2)}</span></div>`;
                });
                $('#editSearchResults').html(h).removeClass('d-none');
            }
        });
    }, 200);
});

function addEditItem(i) {
    const p = searchRes[i];
    editCart.push({
        product_id: parseInt(p.id),
        name: p.name,
        code: p.code,
        unit_id: parseInt(p.unit_id),
        unit_name: p.unit_name,
        conversion_factor: 1,
        qty: 1,
        price: parseFloat(p.retail_price)
    });
    $('#editProdSearch').val('');
    $('#editSearchResults').addClass('d-none');
    renderEditCart();
}

$('#btnSaveSaleEdit').click(function() {
    if (editCart.length === 0) { alert('Add at least one item.'); return; }
    $(this).prop('disabled', true).text('Saving...');
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/sales.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'update_sale',
            sale_id: <?= $sale_id ?>,
            customer_id: $('#editCustomerId').val(),
            discount_amount: parseFloat($('#editDiscount').val()) || 0,
            paid_amount: parseFloat($('#editPaid').val()) || 0,
            payment_method: $('#editPayMethod').val(),
            account_id: $('#editAccountId').val(),
            notes: $('#editNotes').val(),
            items: editCart
        }),
        success: function(res) {
            if (res.success) {
                alert(res.message);
                window.location.href = '<?= BASE_URL ?>/modules/sales/view.php?id=<?= $sale_id ?>';
            } else {
                alert('Error: ' + res.message);
                $('#btnSaveSaleEdit').prop('disabled', false).html('<i class="bi bi-save me-1"></i> Save Invoice Changes');
            }
        }
    });
});

renderEditCart();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
