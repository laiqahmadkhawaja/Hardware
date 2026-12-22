<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('customers');

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM customers WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$cust = $stmt->get_result()->fetch_assoc();

if (!$cust) {
    die("Customer not found.");
}

// Handle Edit / Delete standalone customer payment
if (isset($_GET['action']) && $_GET['action'] === 'delete_payment' && isset($_GET['ref'])) {
    if (!can_delete_records()) {
        set_flash('error', 'You do not have permission to delete payment entries.');
        header("Location: " . BASE_URL . "/modules/customers/ledger.php?id=$id");
        exit;
    }
    $ref = clean_input($_GET['ref']);
    $conn->begin_transaction();
    try {
        $sp = $conn->prepare("SELECT * FROM sale_payments WHERE customer_id = ? AND reference_no = ? AND sale_id IS NULL LIMIT 1 FOR UPDATE");
        $sp->bind_param("is", $id, $ref);
        $sp->execute();
        $pay = $sp->get_result()->fetch_assoc();
        if (!$pay) throw new Exception('Standalone payment receipt not found.');

        $acc_id = (int)$pay['account_id'];
        $amt = (float)$pay['amount'];
        $conn->query("UPDATE financial_accounts SET balance = balance - $amt WHERE id = $acc_id");
        $conn->query("DELETE FROM sale_payments WHERE id = " . (int)$pay['id']);

        $ref_esc = $conn->real_escape_string($ref);
        $conn->query("DELETE FROM customer_ledger WHERE customer_id = $id AND reference_no = '$ref_esc' AND transaction_type = 'payment'");
        recalc_customer_balance($conn, $id);

        $conn->commit();
        log_audit($conn, 'DELETE_CUSTOMER_PAYMENT', $ref, "Deleted customer payment $ref (" . CURRENCY . " $amt)");
        set_flash('success', 'Payment receipt deleted and balances updated.');
    } catch (Exception $e) {
        $conn->rollback();
        set_flash('error', $e->getMessage());
    }
    header("Location: " . BASE_URL . "/modules/customers/ledger.php?id=$id");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_payment') {
    if (!can_edit_records()) {
        set_flash('error', 'You do not have permission to edit payment entries.');
        header("Location: " . BASE_URL . "/modules/customers/ledger.php?id=$id");
        exit;
    }
    $ref = clean_input($_POST['reference_no'] ?? '');
    $new_amount = (float)($_POST['amount'] ?? 0);
    $new_date = clean_input($_POST['date'] ?? date('Y-m-d'));
    $new_acc = (int)($_POST['account_id'] ?? 1);
    $new_method = clean_input($_POST['payment_method'] ?? 'cash');
    $new_notes = clean_input($_POST['notes'] ?? '');

    if ($new_amount <= 0) {
        set_flash('error', 'Amount must be greater than 0.');
    } else {
        $conn->begin_transaction();
        try {
            $sp = $conn->prepare("SELECT * FROM sale_payments WHERE customer_id = ? AND reference_no = ? AND sale_id IS NULL LIMIT 1 FOR UPDATE");
            $sp->bind_param("is", $id, $ref);
            $sp->execute();
            $pay = $sp->get_result()->fetch_assoc();
            if (!$pay) throw new Exception('Standalone payment receipt not found.');

            $old_acc = (int)$pay['account_id'];
            $old_amt = (float)$pay['amount'];
            $conn->query("UPDATE financial_accounts SET balance = balance - $old_amt WHERE id = $old_acc");
            $conn->query("UPDATE financial_accounts SET balance = balance + $new_amount WHERE id = $new_acc");

            $up_sp = $conn->prepare("UPDATE sale_payments SET account_id=?, payment_method=?, amount=?, date=?, notes=? WHERE id=?");
            $up_sp->bind_param("isdssi", $new_acc, $new_method, $new_amount, $new_date, $new_notes, $pay['id']);
            $up_sp->execute();

            $desc = "Cash Collection Receipt: $new_notes";
            $up_cl = $conn->prepare("UPDATE customer_ledger SET date=?, description=?, credit=? WHERE customer_id=? AND reference_no=? AND transaction_type='payment'");
            $up_cl->bind_param("ssdis", $new_date, $desc, $new_amount, $id, $ref);
            $up_cl->execute();

            recalc_customer_balance($conn, $id);
            $conn->commit();
            log_audit($conn, 'UPDATE_CUSTOMER_PAYMENT', $ref, "Updated customer payment $ref to " . CURRENCY . " $new_amount");
            set_flash('success', 'Payment receipt updated successfully.');
        } catch (Exception $e) {
            $conn->rollback();
            set_flash('error', $e->getMessage());
        }
    }
    header("Location: " . BASE_URL . "/modules/customers/ledger.php?id=$id");
    exit;
}

$accounts = $conn->query("SELECT * FROM financial_accounts ORDER BY id ASC");
$pay_map = [];
$pm_res = $conn->query("SELECT * FROM sale_payments WHERE customer_id = $id AND sale_id IS NULL");
if ($pm_res) {
    while ($pr = $pm_res->fetch_assoc()) $pay_map[$pr['reference_no']] = $pr;
}

$ledger = $conn->query("SELECT * FROM customer_ledger WHERE customer_id = $id ORDER BY date ASC, id ASC");

$page_title = 'Khata: ' . $cust['name'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-print-none d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0">Customer Khata: <?= clean_input($cust['name']) ?></h4>
        <small class="text-muted">Contact: <?= clean_input($cust['phone']) ?> | <?= clean_input($cust['address']) ?></small>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>/modules/customers/index.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i> Back to Customers
        </a>
        <a href="<?= BASE_URL ?>/modules/customers/payment.php?id=<?= $cust['id'] ?>" class="btn btn-success btn-sm">
            <i class="bi bi-wallet2 me-1"></i> Receive Payment
        </a>
        <button class="btn btn-dark btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i> Print Statement
        </button>
    </div>
</div>

<div class="card card-custom p-4 bg-white printable-invoice">
    <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
        <div>
            <h4 class="fw-bold text-primary mb-1"><?= __('app_name') ?></h4>
            <div class="small text-muted">Customer Account Ledger & Statement</div>
        </div>
        <div class="text-end">
            <div class="small text-muted">Statement Date: <?= date('d M Y') ?></div>
            <div class="fw-bold fs-5 text-danger">Outstanding Balance: <?= format_currency($cust['current_balance']) ?></div>
        </div>
    </div>

    <!-- Customer Profile Info for Print/Statement -->
    <div class="bg-light p-3 rounded mb-3 border">
        <div class="row align-items-center">
            <div class="col-8">
                <small class="text-muted text-uppercase fw-semibold d-block">Account / Khata Holder (کھاتہ دار):</small>
                <div class="fw-bold fs-5 text-dark">
                    <?= clean_input($cust['name']) ?>
                    <?php if (!empty($cust['name_ur'])): ?>
                        <span class="text-secondary fs-6">(<?= clean_input($cust['name_ur']) ?>)</span>
                    <?php endif; ?>
                </div>
                <div class="small text-muted">
                    <i class="bi bi-telephone me-1"></i><?= clean_input($cust['phone'] ?: 'N/A') ?> 
                    <?php if (!empty($cust['address'])): ?>
                        | <i class="bi bi-geo-alt me-1"></i><?= clean_input($cust['address']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-4 text-end">
                <span class="badge bg-secondary text-uppercase mb-1"><?= clean_input($cust['customer_type']) ?></span>
                <div class="small text-muted">Credit Limit: <?= format_currency($cust['credit_limit']) ?></div>
            </div>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Reference #</th>
                    <th>Description</th>
                    <th class="text-end text-danger">Debit (+)</th>
                    <th class="text-end text-success">Credit (-)</th>
                    <th class="text-end">Balance (<?= CURRENCY ?>)</th>
                    <th class="text-end d-print-none">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($ledger->num_rows > 0): ?>
                    <?php while ($row = $ledger->fetch_assoc()): ?>
                        <tr>
                            <td class="small text-muted"><?= date('d-m-Y', strtotime($row['date'])) ?></td>
                            <td><span class="badge bg-secondary text-uppercase"><?= clean_input($row['transaction_type']) ?></span></td>
                            <td class="font-monospace fw-semibold"><?= clean_input($row['reference_no']) ?></td>
                            <td><?= clean_input($row['description']) ?></td>
                            <td class="text-end text-danger fw-semibold">
                                <?= $row['debit'] > 0 ? number_format($row['debit'], 2) : '-' ?>
                            </td>
                            <td class="text-end text-success fw-semibold">
                                <?= $row['credit'] > 0 ? number_format($row['credit'], 2) : '-' ?>
                            </td>
                            <td class="text-end fw-bold"><?= number_format($row['running_balance'], 2) ?></td>
                            <td class="text-end text-nowrap d-print-none">
                                <?php if ($row['transaction_type'] === 'payment' && isset($pay_map[$row['reference_no']])):
                                    $pm = $pay_map[$row['reference_no']];
                                ?>
                                    <?php if (can_edit_records()): ?>
                                        <button type="button" class="btn btn-sm btn-light border" onclick='editCustPay(<?= json_encode($pm) ?>)' title="Edit Payment"><i class="bi bi-pencil"></i></button>
                                    <?php endif; ?>
                                    <?php if (can_delete_records()): ?>
                                        <a href="?id=<?= $id ?>&action=delete_payment&ref=<?= urlencode($row['reference_no']) ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this payment receipt?')" title="Delete Payment"><i class="bi bi-trash"></i></a>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">No transactions in ledger.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Edit Customer Payment Modal -->
<div class="modal fade" id="modalEditCustPay" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_payment">
                <input type="hidden" name="reference_no" id="ecpRef">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Edit Payment Receipt</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Amount (<?= CURRENCY ?>) *</label>
                        <input type="number" step="0.5" min="0.5" name="amount" id="ecpAmount" class="form-control fw-bold" required>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Date</label>
                            <input type="date" name="date" id="ecpDate" class="form-control" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Method</label>
                            <select name="payment_method" id="ecpMethod" class="form-select">
                                <option value="cash">Cash</option>
                                <option value="bank">Bank</option>
                                <option value="jazzcash">JazzCash</option>
                                <option value="easypaisa">Easypaisa</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Deposit Account</label>
                        <select name="account_id" id="ecpAccount" class="form-select">
                            <?php while ($a = $accounts->fetch_assoc()): ?>
                                <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Notes</label>
                        <input type="text" name="notes" id="ecpNotes" class="form-control">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm px-4">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
function editCustPay(p) {
    document.getElementById('ecpRef').value = p.reference_no;
    document.getElementById('ecpAmount').value = parseFloat(p.amount);
    document.getElementById('ecpDate').value = p.date;
    document.getElementById('ecpMethod').value = p.payment_method || 'cash';
    document.getElementById('ecpAccount').value = p.account_id;
    document.getElementById('ecpNotes').value = p.notes || '';
    new bootstrap.Modal(document.getElementById('modalEditCustPay')).show();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
