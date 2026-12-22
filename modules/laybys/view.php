<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('laybys') && !has_permission('sales')) {
    require_permission('laybys');
}

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT l.*, c.name as customer_name, c.phone as customer_phone, c.address as customer_address, s.invoice_no
                        FROM laybys l
                        JOIN customers c ON l.customer_id = c.id
                        LEFT JOIN sales s ON l.sale_id = s.id
                        WHERE l.id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$lb = $stmt->get_result()->fetch_assoc();
if (!$lb) die("Lay-by booking not found.");

$items = $conn->query("SELECT li.*, p.name as product_name, p.code as product_code, u.name as unit_name
                       FROM layby_items li
                       JOIN products p ON li.product_id = p.id
                       JOIN units u ON li.unit_id = u.id
                       WHERE li.layby_id = $id");

$payments = $conn->query("SELECT lp.*, fa.name as account_name
                          FROM layby_payments lp
                          JOIN financial_accounts fa ON lp.account_id = fa.id
                          WHERE lp.layby_id = $id
                          ORDER BY lp.date ASC, lp.id ASC");

$accounts = $conn->query("SELECT id, name FROM financial_accounts ORDER BY id ASC");
$pct = $lb['grand_total'] > 0 ? min(100, round(($lb['paid_amount'] / $lb['grand_total']) * 100, 1)) : 100;

$page_title = 'Lay-by ' . $lb['layby_no'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-print-none d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0">Lay-by Ledger: <?= clean_input($lb['layby_no']) ?></h4>
        <small class="text-muted">Customer: <?= clean_input($lb['customer_name']) ?> | Plan: <?= ucfirst($lb['installment_plan']) ?></small>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>/modules/laybys/index.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> Back</a>
        <?php if ($lb['status'] === 'active'): ?>
            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalAddInstallment">
                <i class="bi bi-cash-coin me-1"></i> Receive Installment
            </button>
        <?php endif; ?>
        <?php if ($lb['status'] === 'paid' && (float)$lb['balance_amount'] <= 0.001): ?>
            <button type="button" class="btn btn-success btn-sm fw-bold" id="btnHandoverStock" onclick="completeHandover()">
                <i class="bi bi-box-arrow-right me-1"></i> Complete & Handover Stock
            </button>
        <?php endif; ?>
        <?php if (!empty($lb['sale_id'])): ?>
            <a href="<?= BASE_URL ?>/modules/sales/view.php?id=<?= $lb['sale_id'] ?>" class="btn btn-dark btn-sm">
                <i class="bi bi-receipt me-1"></i> View Final Invoice (<?= clean_input($lb['invoice_no']) ?>)
            </a>
        <?php endif; ?>
        <?php if (in_array($lb['status'], ['active', 'paid']) && (can_edit_records() || can_delete_records())): ?>
            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#modalCancelLayby">Cancel Booking</button>
        <?php endif; ?>
        <button class="btn btn-outline-dark btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i> Print</button>
    </div>
</div>

<div class="card card-custom p-4 bg-white printable-invoice mb-3">
    <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3 flex-wrap gap-2">
        <div>
            <h4 class="fw-bold text-primary mb-1"><?= __('app_name') ?></h4>
            <div class="small text-muted">Lay-by Booking & Installment Statement</div>
            <div class="mt-2">
                <strong>Customer:</strong> <?= clean_input($lb['customer_name']) ?> (<?= clean_input($lb['customer_phone']) ?>)
            </div>
        </div>
        <div class="text-end">
            <div class="fw-bold fs-5 font-monospace"><?= clean_input($lb['layby_no']) ?></div>
            <div class="small text-muted">Start: <?= date('d M Y', strtotime($lb['start_date'])) ?> | Due: <?= $lb['due_date'] ? date('d M Y', strtotime($lb['due_date'])) : '-' ?></div>
            <div class="mt-1">
                <?php if ($lb['status'] === 'active'): ?>
                    <span class="badge bg-primary">Active - Stock Not Deducted</span>
                <?php elseif ($lb['status'] === 'paid'): ?>
                    <span class="badge bg-success">Balance Nil (0.00) - Ready for Handover</span>
                <?php elseif ($lb['status'] === 'completed'): ?>
                    <span class="badge bg-dark">Completed & Stock Deducted (<?= clean_input($lb['invoice_no']) ?>)</span>
                <?php else: ?>
                    <span class="badge bg-secondary">Cancelled</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Progress Bar -->
    <div class="mb-4">
        <div class="d-flex justify-content-between small fw-bold mb-1">
            <span>Payment Progress: <?= $pct ?>%</span>
            <span>Paid: <?= format_currency($lb['paid_amount']) ?> / <?= format_currency($lb['grand_total']) ?> | Remaining: <span class="text-danger"><?= format_currency($lb['balance_amount']) ?></span></span>
        </div>
        <div class="progress" style="height: 12px;">
            <div class="progress-bar <?= $pct >= 100 ? 'bg-success' : 'bg-primary' ?>" style="width: <?= $pct ?>%;"></div>
        </div>
    </div>

    <h6 class="fw-bold mb-2">Reserved Items</h6>
    <div class="table-responsive mb-4">
        <table class="table table-bordered align-middle mb-0 no-datatable">
            <thead class="table-light">
                <tr>
                    <th>Item</th>
                    <th class="text-center">Qty</th>
                    <th class="text-end">Unit Price</th>
                    <th class="text-end">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($it = $items->fetch_assoc()): ?>
                    <tr>
                        <td><strong><?= clean_input($it['product_name']) ?></strong> <small class="text-muted font-monospace">(<?= clean_input($it['product_code']) ?>)</small></td>
                        <td class="text-center"><?= format_qty($it['quantity'], true) ?> <?= clean_input($it['unit_name']) ?></td>
                        <td class="text-end"><?= format_currency($it['unit_price']) ?></td>
                        <td class="text-end fw-bold"><?= format_currency($it['total']) ?></td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>

    <h6 class="fw-bold mb-2">Installment Payment History</h6>
    <div class="table-responsive">
        <table class="table table-bordered align-middle mb-0 no-datatable">
            <thead class="table-light">
                <tr>
                    <th>Receipt #</th>
                    <th>Date</th>
                    <th>Method / Account</th>
                    <th>Notes</th>
                    <th class="text-end">Amount Paid</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($payments && $payments->num_rows > 0): ?>
                    <?php while ($p = $payments->fetch_assoc()): ?>
                        <tr>
                            <td class="font-monospace fw-semibold"><?= clean_input($p['payment_no']) ?></td>
                            <td><?= date('d M Y', strtotime($p['date'])) ?></td>
                            <td><?= ucfirst($p['payment_method']) ?> (<?= clean_input($p['account_name']) ?>)</td>
                            <td><?= clean_input($p['notes']) ?></td>
                            <td class="text-end fw-bold text-success"><?= format_currency($p['amount']) ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="5" class="text-center text-muted py-3">No installments recorded yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Installment Modal -->
<div class="modal fade" id="modalAddInstallment" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Receive Lay-by Installment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Installment Amount (<?= CURRENCY ?>) *</label>
                    <div class="input-group">
                        <input type="number" step="0.5" min="0.5" max="<?= (float)$lb['balance_amount'] ?>" id="instAmount" class="form-control fw-bold text-success" value="<?= (float)$lb['balance_amount'] ?>">
                        <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('instAmount').value = <?= (float)$lb['balance_amount'] ?>">Full Remaining</button>
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Date</label>
                        <input type="date" id="instDate" class="form-control" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Method</label>
                        <select id="instMethod" class="form-select">
                            <option value="cash">Cash</option>
                            <option value="bank">Bank Transfer</option>
                            <option value="jazzcash">JazzCash</option>
                            <option value="easypaisa">Easypaisa</option>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Deposit Account</label>
                    <select id="instAccount" class="form-select">
                        <?php $accounts->data_seek(0); while ($a = $accounts->fetch_assoc()): ?>
                            <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">Notes</label>
                    <input type="text" id="instNotes" class="form-control" value="Installment Payment">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm px-4" onclick="submitInstallment()">Save Payment</button>
            </div>
        </div>
    </div>
</div>

<!-- Cancel Lay-by Modal -->
<div class="modal fade" id="modalCancelLayby" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold text-danger">Cancel Lay-by Booking</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">Total deposits paid: <strong><?= format_currency($lb['paid_amount']) ?></strong>. Enter refund amount to pay back from account (0 if forfeited/kept).</p>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Refund Amount (<?= CURRENCY ?>)</label>
                    <input type="number" step="0.5" min="0" max="<?= (float)$lb['paid_amount'] ?>" id="cancelRefund" class="form-control" value="<?= (float)$lb['paid_amount'] ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">Refund From Account</label>
                    <select id="cancelAccount" class="form-select">
                        <?php $accounts->data_seek(0); while ($a = $accounts->fetch_assoc()): ?>
                            <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-danger btn-sm" onclick="submitCancelLayby()">Confirm Cancel</button>
            </div>
        </div>
    </div>
</div>

<script>
function submitInstallment() {
    const amt = parseFloat($('#instAmount').val()) || 0;
    if (amt <= 0) { alert('Enter valid amount.'); return; }
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/laybys.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'add_payment',
            layby_id: <?= $id ?>,
            amount: amt,
            date: $('#instDate').val(),
            payment_method: $('#instMethod').val(),
            account_id: $('#instAccount').val(),
            notes: $('#instNotes').val()
        }),
        success: function(res) {
            if (res.success) { alert(res.message); location.reload(); }
            else alert('Error: ' + res.message);
        }
    });
}

function completeHandover() {
    if (!confirm('Balance is 0.00. Deduct items from physical stock, generate final Sale Invoice, and hand over goods to customer?')) return;
    $('#btnHandoverStock').prop('disabled', true).text('Processing...');
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/laybys.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ action: 'complete_handover', layby_id: <?= $id ?> }),
        success: function(res) {
            if (res.success) { alert(res.message); location.reload(); }
            else { alert('Error: ' + res.message); $('#btnHandoverStock').prop('disabled', false).text('Complete & Handover Stock'); }
        }
    });
}

function submitCancelLayby() {
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/laybys.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({
            action: 'cancel_layby',
            layby_id: <?= $id ?>,
            refund_amount: parseFloat($('#cancelRefund').val()) || 0,
            account_id: $('#cancelAccount').val()
        }),
        success: function(res) {
            if (res.success) { alert(res.message); location.reload(); }
            else alert('Error: ' + res.message);
        }
    });
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
