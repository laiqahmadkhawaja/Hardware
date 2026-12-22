<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('sales_return') && !has_permission('sales')) {
    require_permission('sales_return');
}

$sale_id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT s.*, c.name as customer_name, c.phone as customer_phone, c.current_balance
                        FROM sales s
                        JOIN customers c ON s.customer_id = c.id
                        WHERE s.id = ? LIMIT 1");
$stmt->bind_param("i", $sale_id);
$stmt->execute();
$sale = $stmt->get_result()->fetch_assoc();

if (!$sale) {
    die("Sale invoice not found.");
}

$items_res = $conn->query("SELECT si.*, p.name as product_name, p.code as product_code, u.name as unit_name, u.step_value, u.allow_decimal,
                                  IFNULL((SELECT SUM(sri.quantity) FROM sale_return_items sri WHERE sri.sale_item_id = si.id), 0) as already_returned
                           FROM sale_items si
                           JOIN products p ON si.product_id = p.id
                           JOIN units u ON si.unit_id = u.id
                           WHERE si.sale_id = $sale_id");

$accounts = $conn->query("SELECT * FROM financial_accounts ORDER BY id ASC");

$page_title = 'Return Invoice ' . $sale['invoice_no'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-arrow-return-left me-1 text-danger"></i> Sales Return: <?= clean_input($sale['invoice_no']) ?></h4>
        <small class="text-muted">Customer: <?= clean_input($sale['customer_name']) ?> | Date: <?= date('d M Y', strtotime($sale['date'])) ?></small>
    </div>
    <a href="<?= BASE_URL ?>/modules/sales/returns.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Returns
    </a>
</div>

<div class="card card-custom p-4">
    <div class="table-responsive mb-3">
        <table class="table table-bordered align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Item</th>
                    <th class="text-center">Sold Qty</th>
                    <th class="text-center">Already Returned</th>
                    <th class="text-center">Remaining</th>
                    <th class="text-end">Unit Price (<?= CURRENCY ?>)</th>
                    <th style="width: 160px;" class="text-center">Return Qty</th>
                    <th class="text-end">Return Total</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($it = $items_res->fetch_assoc()):
                    $rem = max(0, (float)$it['quantity'] - (float)$it['already_returned']);
                ?>
                    <tr class="return-item-row" data-sale-item-id="<?= $it['id'] ?>" data-price="<?= $it['unit_price'] ?>" data-max="<?= $rem ?>">
                        <td>
                            <div class="fw-bold"><?= clean_input($it['product_name']) ?></div>
                            <small class="text-muted font-monospace"><?= clean_input($it['product_code']) ?> (<?= clean_input($it['unit_name']) ?>)</small>
                        </td>
                        <td class="text-center fw-semibold"><?= format_qty($it['quantity'], true) ?></td>
                        <td class="text-center text-muted"><?= format_qty($it['already_returned'], true) ?></td>
                        <td class="text-center fw-bold text-primary"><?= format_qty($rem, true) ?></td>
                        <td class="text-end"><?= number_format($it['unit_price'], 2) ?></td>
                        <td>
                            <input type="number" step="<?= (float)($it['step_value'] ?? 1) ?>" min="0" max="<?= $rem ?>" class="form-control form-control-sm text-center ret-qty-input" value="0" <?= $rem <= 0 ? 'disabled' : '' ?>>
                        </td>
                        <td class="text-end fw-bold ret-line-total"><?= CURRENCY ?> 0.00</td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>

    <div class="row g-3 align-items-end">
        <div class="col-md-3">
            <label class="form-label small fw-bold">Refund Handling</label>
            <select id="refundMethod" class="form-select">
                <option value="credit_adjustment">Adjust Customer Khata / Credit</option>
                <option value="cash">Cash Refund</option>
                <option value="bank">Bank Refund</option>
                <option value="jazzcash">JazzCash</option>
                <option value="easypaisa">Easypaisa</option>
            </select>
        </div>
        <div class="col-md-3" id="refundAccountWrap" style="display:none;">
            <label class="form-label small fw-bold">Refund From Account</label>
            <select id="refundAccountId" class="form-select">
                <?php while ($a = $accounts->fetch_assoc()): ?>
                    <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                <?php endwhile; ?>
            </select>
        </div>
        <div class="col-md-3" id="refundAmountWrap" style="display:none;">
            <label class="form-label small fw-bold">Cash Refund Amount (<?= CURRENCY ?>)</label>
            <input type="number" step="0.5" min="0" id="refundAmount" class="form-control fw-bold text-danger" value="0">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-bold">Notes / Reason</label>
            <input type="text" id="returnNotes" class="form-control" placeholder="e.g. Damaged / excess returned">
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
        <div class="fs-5 fw-bold">
            Total Return Value: <span id="lblReturnTotal" class="text-danger"><?= CURRENCY ?> 0.00</span>
        </div>
        <button type="button" class="btn btn-danger px-4 fw-bold" id="btnSubmitReturn">
            <i class="bi bi-check-circle me-1"></i> Confirm Sales Return & Restore Stock
        </button>
    </div>
</div>

<script>
function calcReturnTotals() {
    let total = 0;
    $('.return-item-row').each(function() {
        const max = parseFloat($(this).data('max')) || 0;
        const price = parseFloat($(this).data('price')) || 0;
        let qty = parseFloat($(this).find('.ret-qty-input').val()) || 0;
        if (qty < 0) qty = 0;
        if (qty > max) {
            qty = max;
            $(this).find('.ret-qty-input').val(max);
        }
        const line = qty * price;
        total += line;
        $(this).find('.ret-line-total').text(APP_CURRENCY + ' ' + line.toFixed(2));
    });
    $('#lblReturnTotal').text(APP_CURRENCY + ' ' + total.toFixed(2));
    if ($('#refundMethod').val() !== 'credit_adjustment') {
        $('#refundAmount').val(total.toFixed(2));
    }
}

$('.ret-qty-input').on('input change', calcReturnTotals);

$('#refundMethod').on('change', function() {
    if ($(this).val() === 'credit_adjustment') {
        $('#refundAccountWrap, #refundAmountWrap').hide();
        $('#refundAmount').val(0);
    } else {
        $('#refundAccountWrap, #refundAmountWrap').show();
        calcReturnTotals();
    }
});

$('#btnSubmitReturn').click(function() {
    const items = [];
    $('.return-item-row').each(function() {
        const qty = parseFloat($(this).find('.ret-qty-input').val()) || 0;
        if (qty > 0) {
            items.push({
                sale_item_id: $(this).data('sale-item-id'),
                qty: qty
            });
        }
    });

    if (items.length === 0) {
        alert('Please enter at least one return quantity.');
        return;
    }

    const payload = {
        action: 'create_return',
        sale_id: <?= $sale_id ?>,
        items: items,
        refund_method: $('#refundMethod').val(),
        account_id: $('#refundAccountId').val(),
        refund_amount: parseFloat($('#refundAmount').val()) || 0,
        notes: $('#returnNotes').val()
    };

    $(this).prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Processing...');

    $.ajax({
        url: '<?= BASE_URL ?>/ajax/sales.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify(payload),
        success: function(res) {
            if (res.success) {
                alert(res.message);
                window.location.href = '<?= BASE_URL ?>/modules/sales/returns.php';
            } else {
                alert('Error: ' + res.message);
                $('#btnSubmitReturn').prop('disabled', false).html('<i class="bi bi-check-circle me-1"></i> Confirm Sales Return & Restore Stock');
            }
        },
        error: function() {
            alert('Server error processing return.');
            $('#btnSubmitReturn').prop('disabled', false).html('<i class="bi bi-check-circle me-1"></i> Confirm Sales Return & Restore Stock');
        }
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
