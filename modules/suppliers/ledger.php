<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('suppliers');

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM suppliers WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$sup = $stmt->get_result()->fetch_assoc();

if (!$sup) {
    die("Supplier not found.");
}

// Handle Edit / Delete standalone supplier payment
if (isset($_GET['action']) && $_GET['action'] === 'delete_payment' && isset($_GET['ref'])) {
    if (!can_delete_records()) {
        set_flash('error', 'You do not have permission to delete payment entries.');
        header("Location: " . BASE_URL . "/modules/suppliers/ledger.php?id=$id");
        exit;
    }
    $ref = clean_input($_GET['ref']);
    $conn->begin_transaction();
    try {
        $sp = $conn->prepare("SELECT * FROM purchase_payments WHERE supplier_id = ? AND reference_no = ? AND purchase_id IS NULL LIMIT 1 FOR UPDATE");
        $sp->bind_param("is", $id, $ref);
        $sp->execute();
        $pay = $sp->get_result()->fetch_assoc();
        if (!$pay) throw new Exception('Standalone supplier payment not found.');

        $acc_id = (int)$pay['account_id'];
        $amt = (float)$pay['amount'];
        $conn->query("UPDATE financial_accounts SET balance = balance + $amt WHERE id = $acc_id");
        $conn->query("DELETE FROM purchase_payments WHERE id = " . (int)$pay['id']);

        $ref_esc = $conn->real_escape_string($ref);
        $conn->query("DELETE FROM supplier_ledger WHERE supplier_id = $id AND reference_no = '$ref_esc' AND transaction_type = 'payment'");
        recalc_supplier_balance($conn, $id);

        $conn->commit();
        log_audit($conn, 'DELETE_SUPPLIER_PAYMENT', $ref, "Deleted supplier payment $ref (" . CURRENCY . " $amt)");
        set_flash('success', 'Supplier payment deleted and balances updated.');
    } catch (Exception $e) {
        $conn->rollback();
        set_flash('error', $e->getMessage());
    }
    header("Location: " . BASE_URL . "/modules/suppliers/ledger.php?id=$id");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_payment') {
    if (!can_edit_records()) {
        set_flash('error', 'You do not have permission to edit payment entries.');
        header("Location: " . BASE_URL . "/modules/suppliers/ledger.php?id=$id");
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
            $sp = $conn->prepare("SELECT * FROM purchase_payments WHERE supplier_id = ? AND reference_no = ? AND purchase_id IS NULL LIMIT 1 FOR UPDATE");
            $sp->bind_param("is", $id, $ref);
            $sp->execute();
            $pay = $sp->get_result()->fetch_assoc();
            if (!$pay) throw new Exception('Standalone supplier payment not found.');

            $old_acc = (int)$pay['account_id'];
            $old_amt = (float)$pay['amount'];
            $conn->query("UPDATE financial_accounts SET balance = balance + $old_amt WHERE id = $old_acc");
            $conn->query("UPDATE financial_accounts SET balance = balance - $new_amount WHERE id = $new_acc");

            $up_sp = $conn->prepare("UPDATE purchase_payments SET account_id=?, payment_method=?, amount=?, date=?, notes=? WHERE id=?");
            $up_sp->bind_param("isdssi", $new_acc, $new_method, $new_amount, $new_date, $new_notes, $pay['id']);
            $up_sp->execute();

            $desc = "Supplier Payment Voucher: $new_notes";
            $up_sl = $conn->prepare("UPDATE supplier_ledger SET date=?, description=?, debit=? WHERE supplier_id=? AND reference_no=? AND transaction_type='payment'");
            $up_sl->bind_param("ssdis", $new_date, $desc, $new_amount, $id, $ref);
            $up_sl->execute();

            recalc_supplier_balance($conn, $id);
            $conn->commit();
            log_audit($conn, 'UPDATE_SUPPLIER_PAYMENT', $ref, "Updated supplier payment $ref to " . CURRENCY . " $new_amount");
            set_flash('success', 'Supplier payment updated successfully.');
        } catch (Exception $e) {
            $conn->rollback();
            set_flash('error', $e->getMessage());
        }
    }
    header("Location: " . BASE_URL . "/modules/suppliers/ledger.php?id=$id");
    exit;
}

$accounts = $conn->query("SELECT * FROM financial_accounts ORDER BY id ASC");
$pay_map = [];
$pm_res = $conn->query("SELECT * FROM purchase_payments WHERE supplier_id = $id AND purchase_id IS NULL");
if ($pm_res) {
    while ($pr = $pm_res->fetch_assoc()) $pay_map[$pr['reference_no']] = $pr;
}

$ledger = $conn->query("SELECT * FROM supplier_ledger WHERE supplier_id = $id ORDER BY date ASC, id ASC");

$page_title = 'Supplier Khata: ' . $sup['name'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-print-none d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0">Supplier Khata: <?= clean_input($sup['name']) ?></h4>
        <small class="text-muted">Company: <?= clean_input($sup['company']) ?> | Phone: <?= clean_input($sup['phone']) ?></small>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>/modules/suppliers/index.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i> Back to Suppliers
        </a>
        <a href="<?= BASE_URL ?>/modules/suppliers/payment.php?id=<?= $sup['id'] ?>" class="btn btn-danger btn-sm">
            <i class="bi bi-wallet2 me-1"></i> Pay Supplier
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
            <div class="small text-muted">Supplier Accounts Payable Ledger</div>
        </div>
        <div class="text-end">
            <div class="small text-muted">Statement Date: <?= date('d M Y') ?></div>
            <div class="fw-bold fs-5 text-danger">Total Payable: <?= format_currency($sup['current_balance']) ?></div>
        </div>
    </div>

    <!-- Supplier Profile Info for Print/Statement -->
    <div class="bg-light p-3 rounded mb-3 border">
        <div class="row align-items-center">
            <div class="col-8">
                <small class="text-muted text-uppercase fw-semibold d-block">Supplier / Distributor (ڈسٹری بیوٹر):</small>
                <div class="fw-bold fs-5 text-dark">
                    <?= clean_input($sup['name']) ?>
                    <?php if (!empty($sup['name_ur'])): ?>
                        <span class="text-secondary fs-6">(<?= clean_input($sup['name_ur']) ?>)</span>
                    <?php endif; ?>
                </div>
                <div class="small text-muted">
                    <?= clean_input($sup['company']) ?> | <i class="bi bi-telephone me-1"></i><?= clean_input($sup['phone'] ?: 'N/A') ?>
                    <?php if (!empty($sup['address'])): ?>
                        | <i class="bi bi-geo-alt me-1"></i><?= clean_input($sup['address']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-4 text-end">
                <span class="badge bg-danger text-uppercase mb-1">Accounts Payable</span>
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
                    <th class="text-end text-success">Debit (-) Paid</th>
                    <th class="text-end text-danger">Credit (+) Bill</th>
                    <th class="text-end">Payable Balance (<?= CURRENCY ?>)</th>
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
                            <td class="text-end text-success fw-semibold">
                                <?= $row['debit'] > 0 ? number_format($row['debit'], 2) : '-' ?>
                            </td>
                            <td class="text-end text-danger fw-semibold">
                                <?= $row['credit'] > 0 ? number_format($row['credit'], 2) : '-' ?>
                            </td>
                            <td class="text-end fw-bold"><?= number_format($row['running_balance'], 2) ?></td>
                            <td class="text-end text-nowrap d-print-none">
                                <?php if ($row['transaction_type'] === 'payment' && isset($pay_map[$row['reference_no']])):
                                    $pm = $pay_map[$row['reference_no']];
                                ?>
                                    <?php if (can_edit_records()): ?>
                                        <button type="button" class="btn btn-sm btn-light border" onclick='editSupPay(<?= json_encode($pm) ?>)' title="Edit Payment"><i class="bi bi-pencil"></i></button>
                                    <?php endif; ?>
                                    <?php if (can_delete_records()): ?>
                                        <a href="?id=<?= $id ?>&action=delete_payment&ref=<?= urlencode($row['reference_no']) ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this supplier payment?')" title="Delete Payment"><i class="bi bi-trash"></i></a>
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

<!-- Edit Supplier Payment Modal -->
<div class="modal fade" id="modalEditSupPay" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_payment">
                <input type="hidden" name="reference_no" id="espRef">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Edit Supplier Payment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Amount (<?= CURRENCY ?>) *</label>
                        <input type="number" step="0.5" min="0.5" name="amount" id="espAmount" class="form-control fw-bold" required>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Date</label>
                            <input type="date" name="date" id="espDate" class="form-control" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Method</label>
                            <select name="payment_method" id="espMethod" class="form-select">
                                <option value="cash">Cash</option>
                                <option value="bank">Bank</option>
                                <option value="jazzcash">JazzCash</option>
                                <option value="easypaisa">Easypaisa</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Paid From Account</label>
                        <select name="account_id" id="espAccount" class="form-select">
                            <?php while ($a = $accounts->fetch_assoc()): ?>
                                <option value="<?= $a['id'] ?>"><?= clean_input($a['name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Notes</label>
                        <input type="text" name="notes" id="espNotes" class="form-control">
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
function editSupPay(p) {
    document.getElementById('espRef').value = p.reference_no;
    document.getElementById('espAmount').value = parseFloat(p.amount);
    document.getElementById('espDate').value = p.date;
    document.getElementById('espMethod').value = p.payment_method || 'cash';
    document.getElementById('espAccount').value = p.account_id;
    document.getElementById('espNotes').value = p.notes || '';
    new bootstrap.Modal(document.getElementById('modalEditSupPay')).show();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
