<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('expenses');
if (!can_edit_records()) {
    header("HTTP/1.1 403 Forbidden");
    die("<h3>403 Access Denied: You do not have permission to edit expenses.</h3>");
}

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM expenses WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$exp = $stmt->get_result()->fetch_assoc();
if (!$exp) die("Expense not found.");

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $category_id = (int)$_POST['category_id'];
    $account_id = (int)$_POST['account_id'];
    $amount = (float)$_POST['amount'];
    $date = clean_input($_POST['date']);
    $payee = clean_input($_POST['payee']);
    $description = clean_input($_POST['description']);

    if ($category_id <= 0 || $account_id <= 0 || $amount <= 0) {
        $error = 'Valid category, payment account and expense amount are required.';
    } else {
        $conn->begin_transaction();
        try {
            // Reverse old account deduction
            $old_acc = (int)$exp['account_id'];
            $old_amt = (float)$exp['amount'];
            $conn->query("UPDATE financial_accounts SET balance = balance + $old_amt WHERE id = $old_acc");

            // Update expense
            $up = $conn->prepare("UPDATE expenses SET category_id=?, account_id=?, amount=?, date=?, payee=?, description=? WHERE id=?");
            $up->bind_param("iidsssi", $category_id, $account_id, $amount, $date, $payee, $description, $id);
            $up->execute();

            // Apply new account deduction
            $conn->query("UPDATE financial_accounts SET balance = balance - $amount WHERE id = $account_id");

            $conn->commit();
            log_audit($conn, 'UPDATE_EXPENSE', $exp['expense_no'], "Edited expense #$id: " . CURRENCY . " $amount");
            set_flash('success', 'Expense updated successfully.');
            header("Location: " . BASE_URL . "/modules/expenses/index.php");
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            $error = $e->getMessage();
        }
    }
}

$categories = $conn->query("SELECT * FROM expense_categories ORDER BY name ASC");
$accounts = $conn->query("SELECT * FROM financial_accounts ORDER BY id ASC");

$page_title = 'Edit Expense ' . $exp['expense_no'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0">Edit Expense: <?= clean_input($exp['expense_no']) ?></h4>
        <small class="text-muted">Update expense details and automatically adjust account balance</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/expenses/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Expenses
    </a>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger py-2 small"><?= clean_input($error) ?></div>
<?php endif; ?>

<div class="card card-custom" style="max-width: 600px;">
    <div class="card-body p-4">
        <form method="POST" action="">
            <div class="mb-3">
                <label class="form-label small fw-bold">Expense Amount (<?= CURRENCY ?>) *</label>
                <input type="number" step="0.5" name="amount" class="form-control form-control-lg fw-bold text-danger" value="<?= (float)$exp['amount'] ?>" required>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Category *</label>
                    <select name="category_id" class="form-select" required>
                        <?php while ($c = $categories->fetch_assoc()): ?>
                            <option value="<?= $c['id'] ?>" <?= $exp['category_id'] == $c['id'] ? 'selected' : '' ?>><?= clean_input($c['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Paid From Account *</label>
                    <select name="account_id" class="form-select" required>
                        <?php while ($a = $accounts->fetch_assoc()): ?>
                            <option value="<?= $a['id'] ?>" <?= $exp['account_id'] == $a['id'] ? 'selected' : '' ?>><?= clean_input($a['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Date *</label>
                    <input type="date" name="date" class="form-control" value="<?= clean_input($exp['date']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Payee</label>
                    <input type="text" name="payee" class="form-control" value="<?= clean_input($exp['payee']) ?>">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">Description</label>
                <textarea name="description" class="form-control" rows="2"><?= clean_input($exp['description']) ?></textarea>
            </div>
            <div class="text-end">
                <button type="submit" class="btn btn-primary px-4 fw-bold"><i class="bi bi-save me-1"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
